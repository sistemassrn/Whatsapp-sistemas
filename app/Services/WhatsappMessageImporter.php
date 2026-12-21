<?php

namespace App\Services;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class WhatsappMessageImporter
{
    private const MAX_MEDIA_BYTES = 26214400;

    private const OUTBOUND_RECONCILIATION_MINUTES = 10;

    private const SQL_SERVER_SAFE_DATETIME_FORMAT = 'Ymd H:i:s.v';

    private const ALLOWED_MEDIA_MIME_TYPES = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'image/bmp',
        'video/mp4',
        'audio/mpeg',
        'audio/mp4',
        'audio/ogg',
        'audio/webm',
        'audio/wav',
        'audio/x-wav',
        'application/pdf',
        'text/plain',
        'application/sql',
        'application/octet-stream',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function messagePayload(array $payload): array
    {
        foreach (['message', 'data', 'payload'] as $key) {
            $candidate = data_get($payload, $key);

            if (is_array($candidate)) {
                foreach (['event', 'eventType', 'action', 'kind'] as $eventKey) {
                    if (! array_key_exists($eventKey, $candidate) && array_key_exists($eventKey, $payload)) {
                        $candidate[$eventKey] = $payload[$eventKey];
                    }
                }

                return $candidate;
            }
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $messagePayload
     * @param  array<string, mixed>|null  $chatPayload
     * @return array{message: Message|null, created: bool, reason: string|null}
     */
    public function importMessage(array $messagePayload, ?array $chatPayload = null, WhatsappMessageImportSource $source = WhatsappMessageImportSource::Webhook): array
    {
        $fromMe = (bool) data_get($messagePayload, 'fromMe', false);
        $messageExternalId = $this->messageExternalId($messagePayload);

        if ($messageExternalId !== null) {
            $existing = Message::query()->where('external_id', $messageExternalId)->first();

            if ($existing !== null) {
                $this->applyRemoteMutation($existing, $messagePayload);

                return ['message' => $existing->refresh(), 'created' => false, 'reason' => 'duplicate'];
            }
        }

        if ($this->isMutationPayload($messagePayload)) {
            Log::info('WhatsApp orphan message mutation ignored.', [
                'source' => $source->value,
                'mutation' => $this->isDeletedPayload($messagePayload) ? 'delete' : 'edit',
            ]);

            return ['message' => null, 'created' => false, 'reason' => 'orphan_mutation'];
        }

        $chatExternalId = $this->chatExternalId($messagePayload, $fromMe)
            ?? $this->chatExternalIdFromChat($chatPayload ?? []);

        if ($chatExternalId === null) {
            return ['message' => null, 'created' => false, 'reason' => 'missing_chat_id'];
        }

        app(WhatsappConversationResolver::class)->verifyLid($chatExternalId);
        $messageType = $this->messageType($messagePayload);
        $media = $this->extractMedia($messagePayload, $messageType);

        $result = DB::transaction(function () use ($chatExternalId, $chatPayload, $fromMe, $media, $messageExternalId, $messagePayload, $messageType, $source): array {
            $contact = $this->upsertContact($messagePayload, $chatPayload, $chatExternalId, $fromMe);
            $conversation = app(WhatsappConversationResolver::class)->resolve($chatExternalId, $contact);

            if (! is_string($conversation->title) || trim($conversation->title) === '') {
                $conversation->title = $this->conversationTitle($messagePayload, $chatPayload, $chatExternalId, $fromMe);
            }

            $conversation->save();
            $timestamp = $this->remoteTimestamp($messagePayload);
            $hiddenAt = $conversation->hidden_at;
            $shouldReactivate = $this->shouldReactivateConversation($conversation, $timestamp, $source);

            $messageData = [
                'conversation_id' => $conversation->id,
                'external_id' => $messageExternalId,
                'direction' => $fromMe ? 'outbound' : 'inbound',
                'body' => $this->messageBody($messagePayload, $messageType),
                'type' => $messageType,
                'status' => $fromMe ? 'accepted' : 'received',
                'sent_at' => $fromMe ? $timestamp : null,
                'received_at' => $fromMe ? null : $timestamp,
            ];

            $messageData = array_merge($messageData, $this->mediaAttributes($messagePayload, $media, $messageType));
            $messageData = array_merge($messageData, $this->mutationAttributes($messagePayload));

            if ($conversation->external_id !== $chatExternalId) {
                $messageData['media_metadata'] = array_merge($messageData['media_metadata'] ?? [], ['source_chat_id' => $chatExternalId]);
            }

            $reconciledMessage = $this->reconcileLocalOutboundMessage($conversation, $messageData, $messagePayload, $messageExternalId, $messageType);

            if ($reconciledMessage !== null) {
                $this->reactivateConversation($conversation, $shouldReactivate);
                $this->refreshConversationLastMessage($conversation);

                return ['message' => $reconciledMessage, 'created' => false, 'reason' => 'reconciled'];
            }

            $message = Message::query()->create($messageData);
            $messageTimestamp = $message->sent_at ?? $message->received_at ?? $message->created_at;

            $this->reactivateConversation($conversation, $shouldReactivate);
            $this->refreshConversationLastMessage($conversation);

            if (! $fromMe && $this->shouldIncreaseUnreadCount($conversation, $timestamp, $messageTimestamp, $hiddenAt, $source)) {
                $conversation->increment('unread_count');
            }

            return ['message' => $message, 'created' => true, 'reason' => null];
        }, attempts: 3);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $messageData
     * @param  array<string, mixed>  $messagePayload
     */
    private function reconcileLocalOutboundMessage(Conversation $conversation, array $messageData, array $messagePayload, ?string $messageExternalId, string $messageType): ?Message
    {
        if (($messageData['direction'] ?? null) !== 'outbound' || $messageExternalId === null) {
            return null;
        }

        $body = $messageData['body'] ?? null;
        $dateFormat = Message::query()->getConnection()->getDriverName() === 'sqlsrv'
            ? self::SQL_SERVER_SAFE_DATETIME_FORMAT
            : Carbon::DEFAULT_TO_STRING_FORMAT;
        $reconciliationCutoff = now()
            ->subMinutes(self::OUTBOUND_RECONCILIATION_MINUTES)
            ->format($dateFormat);
        $candidates = Message::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->whereNull('external_id')
            ->where('type', $messageType)
            ->whereIn('status', ['pending', 'verifying', 'failed'])
            ->where(function ($query) use ($reconciliationCutoff): void {
                $query->where('created_at', '>=', $reconciliationCutoff)
                    ->orWhere('sent_at', '>=', $reconciliationCutoff);
            })
            ->latest('id')
            ->get();

        $matchingCandidates = $candidates->filter(function (Message $message) use ($body, $messageType): bool {
            if ($messageType === 'text') {
                return $body !== null && $message->body === $body;
            }

            if ($body !== null || $message->body !== null) {
                return $message->body === $body;
            }

            return true;
        })->values();

        if ($matchingCandidates->count() !== 1) {
            return null;
        }

        /** @var Message $message */
        $message = $matchingCandidates->first();
        $attributes = array_merge($messageData, $this->mutationAttributes($messagePayload));
        $attributes['error_message'] = null;

        if ($message->media_metadata !== null) {
            $attributes['media_metadata'] = array_merge($message->media_metadata, $attributes['media_metadata'] ?? []);
        }

        if ($message->body !== null && ($attributes['body'] ?? null) === null) {
            unset($attributes['body']);
        }

        if ($message->media_path !== null) {
            unset(
                $attributes['media_disk'],
                $attributes['media_path'],
                $attributes['media_size_bytes'],
                $attributes['media_download_status'],
                $attributes['media_error']
            );
        }

        $message->update($attributes);

        return $message->refresh();
    }

    /**
     * @param  array<string, mixed>  $messagePayload
     */
    public function messageExternalId(array $messagePayload): ?string
    {
        if ($this->isDeletedPayload($messagePayload)) {
            return $this->firstString($messagePayload, [
                'revokedId',
                'message.revokedId',
                'data.revokedId',
                'payload.revokedId',
                'revokedMessageId',
                'deletedMessageId',
                'originalMessageId',
                'protocolMessageKey.id',
                '_data.protocolMessageKey.id',
                'key.id',
                'id',
                'messageId',
                'message.id',
                'message.messageId',
                'msg.id',
                '_data.id.id',
                '_data.id._serialized',
            ]);
        }

        return $this->firstString($messagePayload, [
            'id',
            'messageId',
            'message.id',
            'message.messageId',
            'msg.id',
            'key.id',
            'protocolMessageKey.id',
            '_data.id.id',
            '_data.id._serialized',
            '_data.protocolMessageKey.id',
        ]);
    }

    /**
     * @param  array<string, mixed>  $messagePayload
     */
    private function applyRemoteMutation(Message $message, array $messagePayload): void
    {
        $attributes = $this->mutationAttributes($messagePayload);
        $reactionSnapshot = $this->reactionSnapshot($messagePayload);
        $body = $this->messageBody($messagePayload, $this->messageType($messagePayload));

        if (! array_key_exists('deleted_at', $attributes) && $body !== null && $body !== $message->body) {
            $attributes['body'] = $body;
            $attributes['edited_at'] = $attributes['edited_at'] ?? $this->mutationTimestamp($messagePayload) ?? now();
            $attributes['remote_edit_status'] = 'accepted';
            $attributes['edit_error'] = null;
        }

        if ($reactionSnapshot !== null) {
            $metadata = $message->media_metadata ?? [];
            $metadata['reactions'] = $reactionSnapshot;
            $attributes['media_metadata'] = $metadata;
            $attributes['accepted_reaction_emoji'] = null;
            $attributes['accepted_reaction_at'] = null;
        }

        if ($attributes !== []) {
            $message->update($attributes);
        }
    }

    /**
     * @param  array<string, mixed>  $messagePayload
     * @return array<string, mixed>
     */
    private function mutationAttributes(array $messagePayload): array
    {
        if ($this->isDeletedPayload($messagePayload)) {
            return [
                'deleted_at' => $this->mutationTimestamp($messagePayload) ?? now(),
                'remote_delete_status' => 'accepted',
                'delete_error' => null,
            ];
        }

        if ($this->isEditedPayload($messagePayload)) {
            return [
                'edited_at' => $this->mutationTimestamp($messagePayload) ?? now(),
                'remote_edit_status' => 'accepted',
                'edit_error' => null,
            ];
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $messagePayload
     */
    private function isEditedPayload(array $messagePayload): bool
    {
        foreach (['isEdited', 'edited', 'hasEdit', '_data.isEdited', '_data.edited'] as $key) {
            if (data_get($messagePayload, $key) === true) {
                return true;
            }
        }

        return $this->payloadEventContains($messagePayload, ['edit', 'edited']);
    }

    /**
     * @param  array<string, mixed>  $messagePayload
     */
    private function isDeletedPayload(array $messagePayload): bool
    {
        foreach (['isDeleted', 'deleted', 'isRevoked', 'revoked', '_data.isDeleted', '_data.isRevoked'] as $key) {
            if (data_get($messagePayload, $key) === true) {
                return true;
            }
        }

        return $this->payloadEventContains($messagePayload, ['delete', 'deleted', 'revoke', 'revoked']);
    }

    /**
     * @param  array<string, mixed>  $messagePayload
     */
    private function isMutationPayload(array $messagePayload): bool
    {
        return $this->isDeletedPayload($messagePayload) || $this->isEditedPayload($messagePayload) || $this->isReactionPayload($messagePayload);
    }

    /**
     * @param  array<string, mixed>  $messagePayload
     */
    private function isReactionPayload(array $messagePayload): bool
    {
        return $this->payloadEventContains($messagePayload, ['reaction']);
    }

    /**
     * @param  array<string, mixed>  $messagePayload
     * @return array<string, string>|null
     */
    private function reactionSnapshot(array $messagePayload): ?array
    {
        if (! array_key_exists('reactions', $messagePayload) || ! is_array($messagePayload['reactions'])) {
            return null;
        }

        $snapshot = [];

        foreach ($messagePayload['reactions'] as $senderId => $reaction) {
            if (is_array($reaction)) {
                $senderId = $this->firstString($reaction, ['senderId', 'sender', 'from', 'author']);
                $emoji = $this->firstString($reaction, ['emoji', 'reaction']);
            } else {
                $emoji = is_string($reaction) ? $reaction : null;
                $senderId = is_string($senderId) ? $senderId : null;
            }

            if (! is_string($senderId) || trim($senderId) === '' || ! is_string($emoji) || trim($emoji) === '') {
                continue;
            }

            $snapshot[$senderId] = $emoji;
        }

        return $snapshot;
    }

    /**
     * @param  array<string, mixed>  $messagePayload
     * @param  list<string>  $needles
     */
    private function payloadEventContains(array $messagePayload, array $needles): bool
    {
        $event = strtolower((string) ($this->firstString($messagePayload, [
            'event',
            'eventType',
            'type',
            'action',
            'kind',
            'notificationType',
            '_data.type',
        ]) ?? ''));

        foreach ($needles as $needle) {
            if (str_contains($event, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $messagePayload
     */
    private function mutationTimestamp(array $messagePayload): ?Carbon
    {
        foreach (['editedAt', 'editTimestamp', 'deletedAt', 'deleteTimestamp', 'revokedAt', 'updatedAt'] as $key) {
            $value = data_get($messagePayload, $key);

            if (is_numeric($value)) {
                $timestamp = (int) $value;

                return Carbon::createFromTimestamp(
                    $timestamp > 9999999999 ? (int) floor($timestamp / 1000) : $timestamp,
                    config('app.timezone'),
                );
            }

            if (is_string($value) && trim($value) !== '') {
                try {
                    return Carbon::parse($value)->setTimezone(config('app.timezone'));
                } catch (\Throwable) {
                    continue;
                }
            }
        }

        return null;
    }

    public function refreshConversationLastMessage(Conversation $conversation): void
    {
        $lastMessage = $conversation->messages()
            ->orderByRaw('COALESCE(sent_at, received_at, created_at) DESC')
            ->latest('id')
            ->first();

        if ($lastMessage === null) {
            return;
        }

        $conversation->forceFill([
            'last_message_id' => $lastMessage->id,
            'last_message_at' => $lastMessage->sent_at ?? $lastMessage->received_at ?? $lastMessage->created_at,
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $messagePayload
     */
    private function messageType(array $messagePayload): string
    {
        $type = strtolower((string) ($this->firstString($messagePayload, ['type', 'messageType', 'media.type', 'metadata.media.type', '_data.type']) ?? 'text'));

        return match ($type) {
            'image', 'video', 'audio', 'ptt', 'voice', 'document', 'file' => $type === 'file' ? 'document' : ($type === 'ptt' || $type === 'voice' ? 'audio' : $type),
            'contact', 'vcard', 'multi_vcard', 'multi-vcard' => 'contact',
            default => 'text',
        };
    }

    /**
     * @param  array<string, mixed>  $messagePayload
     * @return array<string, mixed>|null
     */
    private function extractMedia(array $messagePayload, string $messageType): ?array
    {
        foreach (['media', 'metadata.media', '_data.media'] as $key) {
            $candidate = data_get($messagePayload, $key);

            if (is_array($candidate)) {
                return $candidate;
            }
        }

        $directData = $this->firstString($messagePayload, ['base64', 'data', 'body']);

        if ($messageType !== 'text' && $directData !== null) {
            return ['data' => $directData];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $messagePayload
     * @param  array<string, mixed>|null  $media
     * @return array<string, mixed>
     */
    private function mediaAttributes(array $messagePayload, ?array $media, string $messageType): array
    {
        if ($messageType === 'contact') {
            return [
                'media_metadata' => $this->contactMediaMetadata($messagePayload),
            ];
        }

        if ($messageType === 'text') {
            return [];
        }

        $metadata = $this->safeMediaMetadata($messagePayload, $media);
        $encodedData = $this->firstString($media ?? [], ['base64', 'data', 'body', 'file', 'content']);
        $mimeType = $this->normalizeMimeType($this->firstString($media ?? [], ['mimeType', 'mimetype', 'mime', 'contentType'])
            ?? $this->firstString($messagePayload, ['mimeType', 'mimetype', 'mediaMimeType'])
            ?? $this->defaultMimeForType($messageType));
        $filename = $this->safeFilename(
            $this->firstString($media ?? [], ['filename', 'fileName', 'name'])
                ?? $this->firstString($messagePayload, ['filename', 'fileName'])
                ?? 'media',
            $mimeType,
        );
        $isOmitted = $this->isMediaOmitted($media ?? [], $messagePayload);

        if ($encodedData === null || $isOmitted) {
            return [
                'media_mime_type' => $mimeType,
                'media_filename' => $filename,
                'media_download_status' => $isOmitted ? 'omitted' : 'pending',
                'media_metadata' => $metadata,
            ];
        }

        $decoded = $this->decodeBase64Media($encodedData);

        if ($decoded === null) {
            return [
                'media_mime_type' => $mimeType,
                'media_filename' => $filename,
                'media_download_status' => 'failed',
                'media_error' => 'No se pudo decodificar el contenido multimedia.',
                'media_metadata' => $metadata,
            ];
        }

        if (! $this->isAllowedMime($mimeType)) {
            return [
                'media_mime_type' => $mimeType,
                'media_filename' => $filename,
                'media_size_bytes' => strlen($decoded),
                'media_download_status' => 'failed',
                'media_error' => 'Tipo de archivo no permitido.',
                'media_metadata' => $metadata,
            ];
        }

        if (strlen($decoded) > self::MAX_MEDIA_BYTES) {
            return [
                'media_mime_type' => $mimeType,
                'media_filename' => $filename,
                'media_size_bytes' => strlen($decoded),
                'media_download_status' => 'failed',
                'media_error' => 'El archivo supera el tamaño máximo permitido.',
                'media_metadata' => $metadata,
            ];
        }

        $path = 'inbound/'.now()->format('Y/m').'/'.Str::uuid()->toString().'.'.$this->extensionForMime($mimeType);

        try {
            if (! Storage::disk('whatsapp_media')->put($path, $decoded)) {
                throw new \RuntimeException('El disco no pudo guardar el archivo.');
            }
        } catch (\Throwable $exception) {
            Log::warning('WhatsApp media could not be stored.', [
                'message' => $exception->getMessage(),
                'mime_type' => $mimeType,
            ]);

            return [
                'media_mime_type' => $mimeType,
                'media_filename' => $filename,
                'media_size_bytes' => strlen($decoded),
                'media_download_status' => 'failed',
                'media_error' => 'No se pudo guardar el archivo multimedia.',
                'media_metadata' => $metadata,
            ];
        }

        return [
            'media_disk' => 'whatsapp_media',
            'media_path' => $path,
            'media_mime_type' => $mimeType,
            'media_filename' => $filename,
            'media_size_bytes' => strlen($decoded),
            'media_download_status' => 'stored',
            'media_metadata' => $metadata,
        ];
    }

    /**
     * @param  array<string, mixed>  $media
     * @param  array<string, mixed>  $messagePayload
     */
    private function isMediaOmitted(array $media, array $messagePayload): bool
    {
        return data_get($media, 'isDataUrl') === false
            || data_get($media, 'omitted') === true
            || data_get($messagePayload, 'mediaDataMissing') === true;
    }

    private function decodeBase64Media(string $encodedData): ?string
    {
        if (str_contains($encodedData, ',')) {
            [, $encodedData] = explode(',', $encodedData, 2);
        }

        $encodedData = preg_replace('/\s+/', '', trim($encodedData));

        if (! is_string($encodedData) || $encodedData === '' || ! preg_match('/^[A-Za-z0-9+\/]*={0,2}$/', $encodedData)) {
            return null;
        }

        $decoded = base64_decode($encodedData, true);

        return is_string($decoded) ? $decoded : null;
    }

    /**
     * @param  array<string, mixed>  $messagePayload
     * @param  array<string, mixed>|null  $media
     * @return array<string, mixed>
     */
    private function safeMediaMetadata(array $messagePayload, ?array $media): array
    {
        $metadata = [
            'type' => $this->messageType($messagePayload),
            'has_media_payload' => $media !== null,
        ];

        foreach (['caption', 'duration', 'width', 'height', 'pageCount'] as $key) {
            $value = data_get($media ?? [], $key, data_get($messagePayload, $key));

            if (is_scalar($value)) {
                $metadata[$key] = $value;
            }
        }

        return $metadata;
    }

    /**
     * @param  array<string, mixed>  $messagePayload
     */
    private function messageBody(array $messagePayload, string $messageType): ?string
    {
        if ($messageType === 'contact') {
            return $this->contactMessageBody($messagePayload);
        }

        if ($messageType === 'text') {
            return $this->firstString($messagePayload, ['body', 'text', 'message', 'content', 'caption']);
        }

        return $this->firstString($messagePayload, ['caption', 'body', 'text', 'message']);
    }

    /**
     * @param  array<string, mixed>  $messagePayload
     * @return array<string, mixed>
     */
    private function contactMediaMetadata(array $messagePayload): array
    {
        $contacts = $this->contactPayloads($messagePayload);
        $metadata = [
            'type' => 'contact',
            'has_media_payload' => false,
        ];

        if ($contacts !== []) {
            $metadata['contact'] = $contacts[0];
            $metadata['contacts'] = $contacts;
        }

        return $metadata;
    }

    /**
     * @param  array<string, mixed>  $messagePayload
     */
    private function contactMessageBody(array $messagePayload): string
    {
        $contact = $this->contactPayloads($messagePayload)[0] ?? null;

        if ($contact !== null) {
            foreach (['name', 'phone'] as $key) {
                $value = $contact[$key] ?? null;

                if (is_string($value) && trim($value) !== '') {
                    return $value;
                }
            }
        }

        $rawBody = $this->firstString($messagePayload, ['body', 'text', 'message', 'content', 'caption']);

        if ($rawBody !== null && ! str_contains(strtoupper($rawBody), 'BEGIN:VCARD')) {
            return $rawBody;
        }

        return 'Contacto';
    }

    /**
     * @param  array<string, mixed>  $messagePayload
     * @return list<array{name: string|null, phone: string|null, organization: string|null}>
     */
    private function contactPayloads(array $messagePayload): array
    {
        $contacts = [];

        foreach ($this->vcardStrings($messagePayload) as $vcard) {
            foreach ($this->parseVCardContacts($vcard) as $contact) {
                $contacts[] = $contact;
            }
        }

        foreach ($this->structuredContactPayloads($messagePayload) as $contactPayload) {
            $contact = $this->contactPayloadFromArray($contactPayload);

            if ($contact !== null) {
                $contacts[] = $contact;
            }
        }

        return $this->deduplicateContacts($contacts);
    }

    /**
     * @param  array<string, mixed>  $messagePayload
     * @return list<string>
     */
    private function vcardStrings(array $messagePayload): array
    {
        $vcards = [];

        foreach (['vcard', 'vCard', 'contact.vcard', 'contact.vCard', '_data.vcard', '_data.vCard'] as $key) {
            $value = data_get($messagePayload, $key);

            if (is_string($value) && trim($value) !== '') {
                $vcards[] = $value;
            }
        }

        foreach (['vcards', 'vCards', 'contacts', '_data.vcards', '_data.vCards'] as $key) {
            $value = data_get($messagePayload, $key);

            if (! is_array($value)) {
                continue;
            }

            foreach ($value as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $vcards[] = $item;
                } elseif (is_array($item)) {
                    $vcard = $this->firstString($item, ['vcard', 'vCard']);

                    if ($vcard !== null) {
                        $vcards[] = $vcard;
                    }
                }
            }
        }

        $body = $this->firstString($messagePayload, ['body', 'text', 'message', 'content', 'caption']);

        if ($body !== null && str_contains(strtoupper($body), 'BEGIN:VCARD')) {
            $vcards[] = $body;
        }

        return array_values(array_unique($vcards));
    }

    /**
     * @param  array<string, mixed>  $messagePayload
     * @return list<array<string, mixed>>
     */
    private function structuredContactPayloads(array $messagePayload): array
    {
        $contacts = [];

        foreach (['contact', '_data.contact'] as $key) {
            $value = data_get($messagePayload, $key);

            if (is_array($value)) {
                $contacts[] = $value;
            }
        }

        foreach (['contacts', '_data.contacts'] as $key) {
            $value = data_get($messagePayload, $key);

            if (! is_array($value)) {
                continue;
            }

            foreach ($value as $item) {
                if (is_array($item)) {
                    $contacts[] = $item;
                }
            }
        }

        return $contacts;
    }

    /**
     * @return list<array{name: string|null, phone: string|null, organization: string|null}>
     */
    private function parseVCardContacts(string $vcard): array
    {
        if (preg_match_all('/BEGIN:VCARD(.*?)END:VCARD/is', $vcard, $matches) < 1) {
            return [];
        }

        return array_values(array_filter(array_map(function (string $card): ?array {
            $properties = $this->vcardProperties($card);
            $name = $properties['FN'][0] ?? $this->nameFromVCardN($properties['N'][0] ?? null);
            $phone = $this->cleanVCardPhone($properties['TEL'][0] ?? null);
            $organization = $properties['ORG'][0] ?? null;

            if ($name === null && $phone === null) {
                return null;
            }

            return [
                'name' => $name,
                'phone' => $phone,
                'organization' => $organization,
            ];
        }, $matches[1])));
    }

    /**
     * @return array<string, list<string>>
     */
    private function vcardProperties(string $card): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $card) ?: [];
        $unfoldedLines = [];

        foreach ($lines as $line) {
            if (($line[0] ?? '') === ' ' || ($line[0] ?? '') === "\t") {
                $lastIndex = count($unfoldedLines) - 1;

                if ($lastIndex >= 0) {
                    $unfoldedLines[$lastIndex] .= substr($line, 1);
                }

                continue;
            }

            $unfoldedLines[] = $line;
        }

        $properties = [];

        foreach ($unfoldedLines as $line) {
            if (! str_contains($line, ':')) {
                continue;
            }

            [$key, $value] = explode(':', $line, 2);
            $name = strtoupper(strtok($key, ';') ?: $key);
            $value = $this->decodeVCardValue($value);

            if ($value !== '') {
                $properties[$name][] = $value;
            }
        }

        return $properties;
    }

    private function decodeVCardValue(string $value): string
    {
        return trim(str_replace(['\\n', '\\N', '\\,', '\\;', '\\\\'], ["\n", "\n", ',', ';', '\\'], $value));
    }

    private function nameFromVCardN(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $parts = array_values(array_filter(array_map('trim', explode(';', $value)), fn (string $part): bool => $part !== ''));

        if ($parts === []) {
            return null;
        }

        return implode(' ', array_slice($parts, 0, 2));
    }

    private function cleanVCardPhone(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $phone = preg_replace('/[^0-9+]+/', '', $value);

        return is_string($phone) && $phone !== '' ? $phone : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{name: string|null, phone: string|null, organization: string|null}|null
     */
    private function contactPayloadFromArray(array $payload): ?array
    {
        $name = $this->firstString($payload, ['name', 'displayName', 'formattedName', 'pushName']);
        $phone = $this->cleanVCardPhone($this->firstString($payload, ['phone', 'number', 'contactNumber', 'id', '_serialized']));
        $organization = $this->firstString($payload, ['organization', 'org', 'company']);

        if ($name === null && $phone === null) {
            return null;
        }

        return [
            'name' => $name,
            'phone' => $phone,
            'organization' => $organization,
        ];
    }

    /**
     * @param  list<array{name: string|null, phone: string|null, organization: string|null}>  $contacts
     * @return list<array{name: string|null, phone: string|null, organization: string|null}>
     */
    private function deduplicateContacts(array $contacts): array
    {
        $deduplicated = [];
        $seen = [];

        foreach ($contacts as $contact) {
            $key = strtolower(($contact['name'] ?? '').'|'.($contact['phone'] ?? ''));

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $deduplicated[] = $contact;
        }

        return $deduplicated;
    }

    private function defaultMimeForType(string $messageType): string
    {
        return match ($messageType) {
            'image' => 'image/jpeg',
            'video' => 'video/mp4',
            'audio' => 'audio/ogg',
            default => 'application/octet-stream',
        };
    }

    private function isAllowedMime(string $mimeType): bool
    {
        return in_array($this->baseMimeType($mimeType), self::ALLOWED_MEDIA_MIME_TYPES, true);
    }

    private function shouldIncreaseUnreadCount(Conversation $conversation, ?CarbonInterface $remoteTimestamp, ?CarbonInterface $messageTimestamp, ?CarbonInterface $hiddenAt, WhatsappMessageImportSource $source): bool
    {
        if ($hiddenAt !== null && ($source !== WhatsappMessageImportSource::Webhook || $remoteTimestamp === null || ! $remoteTimestamp->greaterThan($hiddenAt))) {
            return false;
        }

        if ($messageTimestamp === null) {
            return true;
        }

        return $conversation->last_read_at === null || $messageTimestamp->greaterThan($conversation->last_read_at);
    }

    private function safeFilename(string $filename, string $mimeType): string
    {
        $basename = pathinfo($filename, PATHINFO_FILENAME);
        $extension = pathinfo($filename, PATHINFO_EXTENSION) ?: $this->extensionForMime($mimeType);
        $safeBasename = Str::of($basename)->ascii()->replaceMatches('/[^A-Za-z0-9._-]+/', '-')->trim('-._')->limit(80, '')->toString();

        return ($safeBasename !== '' ? $safeBasename : 'media').'.'.$extension;
    }

    private function extensionForMime(string $mimeType): string
    {
        return match ($this->baseMimeType($mimeType)) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            'image/bmp' => 'bmp',
            'video/mp4' => 'mp4',
            'audio/mpeg' => 'mp3',
            'audio/mp4' => 'm4a',
            'audio/ogg' => 'ogg',
            'audio/webm' => 'webm',
            'audio/wav', 'audio/x-wav' => 'wav',
            'application/pdf' => 'pdf',
            'application/sql' => 'sql',
            'text/plain' => 'txt',
            'application/msword' => 'doc',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
            'application/vnd.ms-excel' => 'xls',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
            default => 'bin',
        };
    }

    private function normalizeMimeType(string $mimeType): string
    {
        $baseMimeType = $this->baseMimeType($mimeType);

        return str_starts_with($baseMimeType, 'audio/ogg') && str_contains($mimeType, 'codecs=')
            ? $mimeType
            : $baseMimeType;
    }

    private function baseMimeType(string $mimeType): string
    {
        return strtolower(trim(Str::before($mimeType, ';')));
    }

    /**
     * @param  array<string, mixed>  $messagePayload
     */
    private function chatExternalId(array $messagePayload, bool $fromMe): ?string
    {
        $explicitChatId = $this->firstString($messagePayload, [
            'chatId',
            'conversationId',
            '_data.id.remote',
            'message.chatId',
        ]);

        if ($explicitChatId !== null) {
            return $explicitChatId;
        }

        return $this->firstString($messagePayload, $fromMe ? ['to', 'from'] : ['from', 'to']);
    }

    /**
     * @param  array<string, mixed>  $chatPayload
     */
    private function chatExternalIdFromChat(array $chatPayload): ?string
    {
        return $this->firstString($chatPayload, ['id', 'chatId', 'externalId', '_data.id._serialized', '_data.id']);
    }

    /**
     * @param  array<string, mixed>  $messagePayload
     * @param  array<string, mixed>|null  $chatPayload
     */
    private function upsertContact(array $messagePayload, ?array $chatPayload, string $chatExternalId, bool $fromMe): ?Contact
    {
        if ($this->isGroupChat($messagePayload, $chatExternalId) || $this->isGroupChat($chatPayload ?? [], $chatExternalId)) {
            return null;
        }

        $chatContactPayload = $this->nestedArray($chatPayload ?? [], ['contact', '_contact', 'sender']);
        $messageContactPayload = $fromMe ? null : $this->nestedArray($messagePayload, ['sender', 'contact', '_contact']);
        $contactPayload = $chatContactPayload
            ?? $messageContactPayload
            ?? $chatPayload
            ?? $messagePayload;
        $contactPayloadExternalId = $contactPayload === $messagePayload
            ? null
            : $this->firstString($contactPayload, ['id', 'contactId', 'externalId', '_serialized']);
        $contactExternalId = $contactPayloadExternalId
            ?? $this->firstString($messagePayload, $fromMe ? ['to', 'from'] : ['from', 'to'])
            ?? $chatExternalId;
        $namePayload = $fromMe ? ($chatContactPayload ?? $chatPayload ?? []) : $contactPayload;
        $contact = Contact::query()->firstOrNew(['external_id' => $contactExternalId]);
        $attributes = [];
        $phone = $this->firstString($contactPayload, ['phone', 'number']);

        if ($phone !== null) {
            $attributes['phone'] = $phone;
        }
        $name = $this->firstString($namePayload, ['name', 'shortName', 'formattedName'])
            ?? ($fromMe ? null : $this->firstString($messagePayload, ['notifyName', 'pushName']))
            ?? $this->firstString($chatPayload ?? [], ['name', 'title']);
        $pushName = $this->firstString($namePayload, ['pushName', 'notifyName'])
            ?? ($fromMe ? null : $this->firstString($messagePayload, ['pushName', 'notifyName', 'sender.pushName', 'contact.pushName']))
            ?? $this->firstString($chatPayload ?? [], ['pushName']);

        if ($name !== null || ! $contact->exists) {
            $attributes['name'] = $name;
        }

        if ($pushName !== null || ! $contact->exists) {
            $attributes['push_name'] = $pushName;
        }

        $contact->forceFill($attributes)->save();

        return $contact;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $keys
     */
    private function firstString(array $payload, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = data_get($payload, $key);

            if (is_string($value) && trim($value) !== '') {
                return $value;
            }

            if (is_int($value) || is_float($value)) {
                return (string) $value;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $keys
     * @return array<string, mixed>|null
     */
    private function nestedArray(array $payload, array $keys): ?array
    {
        foreach ($keys as $key) {
            $value = data_get($payload, $key);

            if (is_array($value)) {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $messagePayload
     * @param  array<string, mixed>|null  $chatPayload
     */
    private function conversationTitle(array $messagePayload, ?array $chatPayload, string $fallback, bool $fromMe): string
    {
        if ($this->isGroupChat($messagePayload, $fallback) || $this->isGroupChat($chatPayload ?? [], $fallback)) {
            return $this->firstString($chatPayload ?? [], ['name', 'title', 'formattedTitle'])
                ?? $this->firstString($messagePayload, ['chat.name', 'chat.title', 'chat.formattedTitle', 'groupName', 'group.name', 'group.title'])
                ?? $fallback;
        }

        return $this->firstString($chatPayload ?? [], ['name', 'title', 'pushName', 'formattedTitle'])
            ?? $this->firstString($messagePayload, $fromMe
                ? ['chat.name', 'chat.title', 'chat.formattedTitle']
                : ['chat.name', 'chat.title', 'chat.formattedTitle', 'contact.name', 'notifyName', 'pushName', 'contact.pushName'])
            ?? $fallback;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function isGroupChat(array $payload, string $chatExternalId): bool
    {
        return data_get($payload, 'isGroup') === true || str_contains($chatExternalId, '@g.us');
    }

    /**
     * @param  array<string, mixed>  $messagePayload
     */
    private function remoteTimestamp(array $messagePayload): ?Carbon
    {
        foreach (['timestamp', 't', 'time', 'createdAt', 'date'] as $key) {
            $value = data_get($messagePayload, $key);

            if (is_numeric($value)) {
                $timestamp = (int) $value;

                return Carbon::createFromTimestamp(
                    $timestamp > 9999999999 ? (int) floor($timestamp / 1000) : $timestamp,
                    config('app.timezone'),
                );
            }

            if (is_string($value) && trim($value) !== '') {
                try {
                    return Carbon::parse($value)->setTimezone(config('app.timezone'));
                } catch (\Throwable) {
                    continue;
                }
            }
        }

        return null;
    }

    private function shouldReactivateConversation(Conversation $conversation, ?CarbonInterface $timestamp, WhatsappMessageImportSource $source): bool
    {
        if ($conversation->hidden_at === null) {
            return false;
        }

        $reason = match (true) {
            $source !== WhatsappMessageImportSource::Webhook => 'historical_import',
            $timestamp === null => 'missing_remote_timestamp',
            ! $timestamp->greaterThan($conversation->hidden_at) => 'message_not_newer_than_hidden_at',
            default => null,
        };

        if ($reason === null) {
            return true;
        }

        Log::info('WhatsApp conversation reactivation suppressed.', [
            'conversation_id' => $conversation->id,
            'source' => $source->value,
            'reason' => $reason,
        ]);

        return false;
    }

    private function reactivateConversation(Conversation $conversation, bool $shouldReactivate): void
    {
        if (! $shouldReactivate) {
            return;
        }

        $conversation->forceFill([
            'hidden_at' => null,
            'hidden_reason' => null,
        ])->save();
    }
}
