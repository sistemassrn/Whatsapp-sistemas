<?php

namespace App\Console\Commands;

use App\Models\Contact;
use App\Models\Message;
use App\Models\WhatsappAccount;
use App\Services\OpenWaClient;
use App\Services\WhatsappConversationResolver;
use App\Services\WhatsappHistoricalImportFilter;
use App\Services\WhatsappMessageImporter;
use App\Services\WhatsappMessageImportSource;
use Carbon\CarbonInterface;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;

#[Signature('whatsapp:sync-recent {--limit-chats=50} {--limit-messages=30} {--run-id=}')]
#[Description('Synchronize recent WhatsApp messages into local persistence')]
class SyncRecentWhatsapp extends Command
{
    private int $chatsScanned = 0;

    private int $messagesCreated = 0;

    private int $messagesSkipped = 0;

    private int $failures = 0;

    /**
     * Execute the console command.
     */
    public function handle(OpenWaClient $client, WhatsappMessageImporter $importer, WhatsappHistoricalImportFilter $filter): int
    {
        $this->chatsScanned = 0;
        $this->messagesCreated = 0;
        $this->messagesSkipped = 0;
        $this->failures = 0;

        $sessionName = (string) config('openwa.session_name');
        $limitChats = max(1, (int) $this->option('limit-chats'));
        $limitMessages = max(1, (int) $this->option('limit-messages'));
        $runId = $this->option('run-id');
        $runId = is_string($runId) && $runId !== '' ? $runId : null;
        $syncCutoff = $filter->recentSyncCutoff();

        if ($sessionName === '') {
            $this->error('No hay sesión configurada.');

            return self::FAILURE;
        }

        try {
            $session = $client->findSessionByName($sessionName);
        } catch (ConnectionException|RequestException $exception) {
            $this->logRequestFailure('session', $exception);
            $this->error($this->readableSyncError($exception));

            return self::FAILURE;
        }

        if ($session === null) {
            $this->error('No se encontró la sesión configurada.');

            return self::FAILURE;
        }

        $sessionId = $this->sessionId($session);

        if ($sessionId === null) {
            $this->error('La sesión no informó un identificador válido.');

            return self::FAILURE;
        }

        $status = $this->sessionStatus($session);
        $this->updateAccount($sessionName, $session, $status);

        if ($status !== 'ready') {
            $this->error("La sesión no está lista. Estado actual: {$status}.");

            return self::FAILURE;
        }

        try {
            $chats = $this->items($client->chats($sessionId, $limitChats), ['data', 'chats', 'items']);
        } catch (ConnectionException|RequestException $exception) {
            $this->logRequestFailure('chats', $exception);
            WhatsappAccount::query()
                ->where('name', $sessionName)
                ->update(['last_error' => $this->readableSyncError($exception)]);
            $this->error($this->readableSyncError($exception));

            return self::FAILURE;
        }

        foreach ($chats as $index => $chat) {
            $this->checkpoint($runId, 'Consultando chat '.($index + 1).' de '.count($chats));

            if (! is_array($chat)) {
                $this->failures++;

                continue;
            }

            $this->syncChat($client, $importer, $filter, $sessionId, $chat, $limitMessages, $syncCutoff, $runId);
            $this->checkpoint($runId, 'Chat '.($index + 1).' procesado');
        }

        $this->info("Chats escaneados: {$this->chatsScanned}");
        $this->info("Mensajes creados: {$this->messagesCreated}");
        $this->info("Mensajes omitidos: {$this->messagesSkipped}");
        $this->info('Multimedia omitida: se recupera con whatsapp:retry-media.');
        $this->info("Fallos: {$this->failures}");

        return $this->failures === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  array<string, mixed>  $session
     */
    private function updateAccount(string $sessionName, array $session, string $status): WhatsappAccount
    {
        $account = WhatsappAccount::query()->firstOrNew(['name' => $sessionName]);

        $account->fill([
            'status' => $status === 'ready' ? 'connected' : $this->mapAccountStatus($status),
            'phone_number' => $this->firstString($session, ['phone', 'phoneNumber', 'me.id', 'me.phone', 'data.phone', 'session.phone']),
            'last_seen_at' => $status === 'ready' ? now() : $account->last_seen_at,
            'last_error' => $status === 'ready' ? null : $account->last_error,
        ])->save();

        return $account;
    }

    /**
     * @param  array<string, mixed>  $chat
     */
    private function syncChat(OpenWaClient $client, WhatsappMessageImporter $importer, WhatsappHistoricalImportFilter $filter, string $sessionId, array $chat, int $limitMessages, CarbonInterface $syncCutoff, ?string $runId): void
    {
        $chatExternalId = $this->firstString($chat, ['id', 'chatId', 'externalId', '_data.id._serialized', '_data.id']);

        if ($chatExternalId === null) {
            $this->failures++;

            return;
        }

        $this->chatsScanned++;

        try {
            $messages = $this->items($client->chatMessages($sessionId, $chatExternalId, $limitMessages), ['data', 'messages', 'items']);
        } catch (ConnectionException|RequestException $exception) {
            $this->failures++;
            $this->logRequestFailure('history', $exception, $chatExternalId);
            $this->warn("No se pudo consultar el historial de {$chatExternalId}: {$this->readableSyncError($exception)}");

            return;
        }

        $recentMessages = array_values(array_filter($messages, fn (mixed $message): bool => is_array($message) && $filter->isRecentPayload($message, $syncCutoff)));

        if (! $filter->shouldSyncChat($chat, $recentMessages, $syncCutoff)) {
            return;
        }

        app(WhatsappConversationResolver::class)->verifyLid($chatExternalId, $sessionId);

        if ($recentMessages === [] && $filter->isSavedOrScheduledChat($chat)) {
            $this->upsertConversationFromChat($chat, $chatExternalId);

            return;
        }

        $conversation = null;

        foreach ($recentMessages as $messagePayload) {
            $this->checkpoint($runId, 'Importando mensajes de '.$chatExternalId);

            if (! is_array($messagePayload)) {
                $this->failures++;

                continue;
            }

            $result = $importer->importMessage($messagePayload, $chat, WhatsappMessageImportSource::HistoricalSync);

            if ($result['created']) {
                $this->messagesCreated++;
            } else {
                $this->messagesSkipped++;
            }

            $message = $result['message'];

            if ($message instanceof Message) {
                $conversation = $message->conversation;
            }
        }

        if ($conversation !== null) {
            $importer->refreshConversationLastMessage($conversation);
        }
    }

    /**
     * @param  array<string, mixed>|array<int, mixed>  $payload
     * @param  list<string>  $containerKeys
     * @return list<mixed>
     */
    private function items(array $payload, array $containerKeys): array
    {
        if (array_is_list($payload)) {
            return $payload;
        }

        foreach ($containerKeys as $key) {
            $value = data_get($payload, $key);

            if (is_array($value)) {
                return array_is_list($value) ? $value : [$value];
            }
        }

        return [$payload];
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
     * @param  array<string, mixed>  $session
     */
    private function sessionId(array $session): ?string
    {
        $sessionId = $this->firstString($session, ['id', '_id', 'sessionId']);

        if ($sessionId !== null) {
            return $sessionId;
        }

        foreach (['data', 'session'] as $key) {
            if (isset($session[$key]) && is_array($session[$key])) {
                /** @var array<string, mixed> $nestedSession */
                $nestedSession = $session[$key];

                return $this->sessionId($nestedSession);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $session
     */
    private function sessionStatus(array $session): string
    {
        $status = $this->firstString($session, ['status', 'state']);

        if ($status !== null) {
            return strtolower($status);
        }

        foreach (['data', 'session'] as $key) {
            if (isset($session[$key]) && is_array($session[$key])) {
                /** @var array<string, mixed> $nestedSession */
                $nestedSession = $session[$key];

                return $this->sessionStatus($nestedSession);
            }
        }

        return 'unknown';
    }

    private function mapAccountStatus(string $status): string
    {
        return match ($status) {
            'ready', 'connected' => 'connected',
            'starting', 'qr', 'qr_ready', 'pairing', 'connecting' => 'connecting',
            default => 'disconnected',
        };
    }

    /**
     * @param  array<string, mixed>  $chat
     */
    private function upsertConversationFromChat(array $chat, string $chatExternalId): void
    {
        app(WhatsappConversationResolver::class)->resolve(
            $chatExternalId,
            $this->upsertContact($chat, $chatExternalId),
            $this->conversationTitle($chat, $chatExternalId),
        );
    }

    /**
     * @param  array<string, mixed>  $chat
     */
    private function upsertContact(array $chat, string $chatExternalId): ?Contact
    {
        if ($this->isGroupChat($chat, $chatExternalId)) {
            return null;
        }

        $contact = $this->nestedArray($chat, ['contact', '_contact', 'sender']) ?? $chat;
        $contactExternalId = $this->firstString($contact, ['id', 'contactId', 'externalId', '_serialized']) ?? $chatExternalId;

        return Contact::query()->updateOrCreate(
            ['external_id' => $contactExternalId],
            array_filter([
                'name' => $this->firstString($contact, ['name', 'shortName', 'formattedName']) ?? $this->firstString($chat, ['name', 'title']),
                'push_name' => $this->firstString($contact, ['pushName', 'notifyName']) ?? $this->firstString($chat, ['pushName']),
                'phone' => $this->firstString($contact, ['phone', 'number']),
            ], fn (?string $value): bool => $value !== null),
        );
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
     * @param  array<string, mixed>  $chat
     */
    private function conversationTitle(array $chat, string $fallback): string
    {
        return $this->firstString($chat, ['name', 'title', 'pushName', 'formattedTitle']) ?? $fallback;
    }

    /**
     * @param  array<string, mixed>  $chat
     */
    private function isGroupChat(array $chat, string $chatExternalId): bool
    {
        return data_get($chat, 'isGroup') === true || str_contains($chatExternalId, '@g.us');
    }

    private function readableSyncError(ConnectionException|RequestException $exception): string
    {
        if ($exception instanceof ConnectionException) {
            return 'No se pudo conectar con el servicio de mensajes.';
        }

        return 'El servicio de mensajes respondió con error.';
    }

    private function checkpoint(?string $runId, string $phase): void
    {
        if ($runId !== null) {
            WhatsappAccount::checkpoint($runId, $phase);
        }
    }

    private function logRequestFailure(string $stage, ConnectionException|RequestException $exception, ?string $chatId = null): void
    {
        Log::warning('WhatsApp recent sync request failed.', [
            'stage' => $stage,
            'chat_id' => $chatId,
            'status' => $exception instanceof RequestException ? $exception->response->status() : null,
            'error' => $exception->getMessage(),
        ]);
    }
}
