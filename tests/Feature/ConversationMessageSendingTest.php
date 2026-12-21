<?php

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

it('stores an outbound message and sends it to OpenWA', function () {
    $this->withoutMiddleware(Authenticate::class);

    config()->set('openwa.base_url', 'http://openwa.test/api');
    config()->set('openwa.session_name', 'whatsapp-sistemas');

    Http::fake([
        'openwa.test/api/sessions/session-1/messages/send-text' => Http::response([
            'messageId' => 'openwa-message-1',
        ]),
        'openwa.test/api/sessions*' => Http::response([
            'data' => [
                'id' => 'session-1',
                'name' => 'whatsapp-sistemas',
                'status' => 'ready',
            ],
        ]),
    ]);

    $conversation = Conversation::query()->create([
        'external_id' => '5491100000000@c.us',
        'title' => 'Cliente Demo',
    ]);

    $response = $this
        ->post(route('whatsapp.conversations.messages.store', $conversation), [
            'body' => 'Hola desde Laravel',
            'idempotency_key' => 'send-key-1',
        ]);

    $response->assertRedirect(route('whatsapp.conversations', ['chat' => $conversation->external_id]));

    $message = Message::query()->firstOrFail();

    expect($message->direction)->toBe('outbound')
        ->and($message->body)->toBe('Hola desde Laravel')
        ->and($message->status)->toBe('accepted')
        ->and($message->external_id)->toBe('openwa-message-1')
        ->and($message->sent_at)->not->toBeNull();

    $conversation->refresh();

    expect($conversation->last_message_id)->toBe($message->id)
        ->and($conversation->last_message_at)->not->toBeNull();

    Http::assertSent(fn ($request): bool => $request->url() === 'http://openwa.test/api/sessions/session-1/messages/send-text'
        && $request['chatId'] === '5491100000000@c.us'
        && $request['text'] === 'Hola desde Laravel');
});

it('forwards the replied message external id when sending text', function () {
    $this->withoutMiddleware(Authenticate::class);

    config()->set('openwa.base_url', 'http://openwa.test/api');
    config()->set('openwa.session_name', 'whatsapp-sistemas');

    Http::fake([
        'openwa.test/api/sessions/session-1/messages/send-text' => Http::response([
            'messageId' => 'openwa-reply-1',
        ]),
        'openwa.test/api/sessions*' => Http::response([
            'data' => [
                'id' => 'session-1',
                'name' => 'whatsapp-sistemas',
                'status' => 'ready',
            ],
        ]),
    ]);

    $conversation = Conversation::query()->create([
        'external_id' => '5491100000000@c.us',
        'title' => 'Cliente Demo',
    ]);
    $replyTarget = Message::query()->create([
        'conversation_id' => $conversation->id,
        'external_id' => 'incoming-message-1',
        'direction' => 'inbound',
        'body' => 'Mensaje recibido',
        'type' => 'text',
        'status' => 'received',
        'received_at' => now(),
    ]);

    $this->post(route('whatsapp.conversations.messages.store', $conversation), [
        'body' => 'Respuesta desde Laravel',
        'reply_to_message_id' => $replyTarget->id,
        'idempotency_key' => 'send-reply-key-1',
    ])->assertRedirect(route('whatsapp.conversations', ['chat' => $conversation->external_id]));

    $reply = Message::query()->where('idempotency_key', 'send-reply-key-1')->firstOrFail();

    expect($reply->reply_to_message_id)->toBe($replyTarget->id)
        ->and($reply->quoted_message_external_id)->toBe('incoming-message-1')
        ->and($reply->quoted_message_snapshot)->toBe([
            'direction' => 'inbound',
            'type' => 'text',
            'body' => 'Mensaje recibido',
            'label' => 'Mensaje',
        ]);

    Http::assertSent(fn ($request): bool => $request->url() === 'http://openwa.test/api/sessions/session-1/messages/send-text'
        && $request['chatId'] === '5491100000000@c.us'
        && $request['text'] === 'Respuesta desde Laravel'
        && $request['quotedMessageId'] === 'incoming-message-1');
});

it('rejects a reply target from another conversation', function () {
    $this->withoutMiddleware(Authenticate::class);

    $conversation = Conversation::query()->create([
        'external_id' => '5491100000000@c.us',
        'title' => 'Cliente Demo',
    ]);
    $otherConversation = Conversation::query()->create([
        'external_id' => '5491200000000@c.us',
        'title' => 'Otro cliente',
    ]);
    $replyTarget = Message::query()->create([
        'conversation_id' => $otherConversation->id,
        'external_id' => 'foreign-message-1',
        'direction' => 'inbound',
        'body' => 'Mensaje ajeno',
        'type' => 'text',
        'status' => 'received',
        'received_at' => now(),
    ]);

    $this
        ->from(route('whatsapp.conversations', ['chat' => $conversation->external_id]))
        ->post(route('whatsapp.conversations.messages.store', $conversation), [
            'body' => 'No se debe enviar',
            'reply_to_message_id' => $replyTarget->id,
            'idempotency_key' => 'send-foreign-reply-key-1',
        ])
        ->assertRedirect(route('whatsapp.conversations', ['chat' => $conversation->external_id]))
        ->assertSessionHasErrors([
            'reply_to_message_id' => 'El mensaje seleccionado para responder ya no está disponible.',
        ]);

    expect(Message::query()->count())->toBe(1);
});

it('rejects a reply target without an external id', function () {
    $this->withoutMiddleware(Authenticate::class);

    $conversation = Conversation::query()->create([
        'external_id' => '5491100000000@c.us',
        'title' => 'Cliente Demo',
    ]);
    $replyTarget = Message::query()->create([
        'conversation_id' => $conversation->id,
        'direction' => 'outbound',
        'body' => 'Mensaje pendiente',
        'type' => 'text',
        'status' => 'pending',
        'sent_at' => now(),
    ]);

    $this
        ->from(route('whatsapp.conversations', ['chat' => $conversation->external_id]))
        ->post(route('whatsapp.conversations.messages.store', $conversation), [
            'body' => 'No se debe enviar',
            'reply_to_message_id' => $replyTarget->id,
            'idempotency_key' => 'send-missing-external-reply-key-1',
        ])
        ->assertRedirect(route('whatsapp.conversations', ['chat' => $conversation->external_id]))
        ->assertSessionHasErrors([
            'reply_to_message_id' => 'El mensaje seleccionado para responder ya no está disponible.',
        ]);

    expect(Message::query()->count())->toBe(1);
});

it('rejects a reply target with a blank external id', function () {
    $this->withoutMiddleware(Authenticate::class);

    $conversation = Conversation::query()->create([
        'external_id' => '5491100000000@c.us',
        'title' => 'Cliente Demo',
    ]);
    $replyTarget = Message::query()->create([
        'conversation_id' => $conversation->id,
        'external_id' => '   ',
        'direction' => 'outbound',
        'body' => 'Mensaje inválido',
        'type' => 'text',
        'status' => 'accepted',
        'sent_at' => now(),
    ]);

    $this
        ->from(route('whatsapp.conversations', ['chat' => $conversation->external_id]))
        ->post(route('whatsapp.conversations.messages.store', $conversation), [
            'body' => 'No se debe enviar',
            'reply_to_message_id' => $replyTarget->id,
            'idempotency_key' => 'send-blank-external-reply-key-1',
        ])
        ->assertRedirect(route('whatsapp.conversations', ['chat' => $conversation->external_id]))
        ->assertSessionHasErrors([
            'reply_to_message_id' => 'El mensaje seleccionado para responder ya no está disponible.',
        ]);

    expect(Message::query()->count())->toBe(1);
});

it('stores an outbound media message and sends base64 to OpenWA', function () {
    $this->withoutMiddleware(Authenticate::class);

    Storage::fake('whatsapp_media');
    config()->set('openwa.base_url', 'http://openwa.test/api');
    config()->set('openwa.session_name', 'whatsapp-sistemas');

    Http::fake([
        'openwa.test/api/sessions/session-1/messages/send-image' => Http::response([
            'messageId' => 'openwa-media-1',
        ]),
        'openwa.test/api/sessions*' => Http::response([
            'data' => [
                'id' => 'session-1',
                'name' => 'whatsapp-sistemas',
                'status' => 'ready',
            ],
        ]),
    ]);

    $conversation = Conversation::query()->create([
        'external_id' => '5491100000000@c.us',
        'title' => 'Cliente Demo',
    ]);

    $file = UploadedFile::fake()->image('foto.jpg', 20, 20);

    $response = $this
        ->post(route('whatsapp.conversations.messages.store', $conversation), [
            'body' => 'Mirá esta foto',
            'media' => [$file],
            'idempotency_key' => 'send-media-key-1',
        ]);

    $response->assertRedirect(route('whatsapp.conversations', ['chat' => $conversation->external_id]));

    $message = Message::query()->firstOrFail();

    expect($message->type)->toBe('image')
        ->and($message->body)->toBe('Mirá esta foto')
        ->and($message->status)->toBe('accepted')
        ->and($message->external_id)->toBe('openwa-media-1')
        ->and($message->media_disk)->toBe('whatsapp_media')
        ->and($message->media_download_status)->toBe('stored');

    Storage::disk('whatsapp_media')->assertExists($message->media_path);

    Http::assertSent(fn ($request): bool => $request->url() === 'http://openwa.test/api/sessions/session-1/messages/send-image'
        && $request['chatId'] === '5491100000000@c.us'
        && $request['mimetype'] === 'image/jpeg'
        && $request['caption'] === 'Mirá esta foto'
        && is_string($request['base64'])
        && $request['base64'] !== '');
});

it('sends MP4 videos to OpenWA without conversion', function () {
    $this->withoutMiddleware(Authenticate::class);

    Storage::fake('whatsapp_media');
    config()->set('openwa.base_url', 'http://openwa.test/api');
    config()->set('openwa.session_name', 'whatsapp-sistemas');

    Http::fake([
        'openwa.test/api/sessions/session-1/messages/send-video' => Http::response(['messageId' => 'video-1']),
        'openwa.test/api/sessions*' => Http::response([
            'data' => ['id' => 'session-1', 'name' => 'whatsapp-sistemas', 'status' => 'ready'],
        ]),
    ]);

    $conversation = Conversation::query()->create([
        'external_id' => '5491100000000@c.us',
        'title' => 'Cliente Demo',
    ]);

    $content = "\x00\x00\x00\x18ftypisom\x00\x00\x00\x00isomiso2";

    $this->post(route('whatsapp.conversations.messages.store', $conversation), [
        'media' => [UploadedFile::fake()->createWithContent('clip.mp4', $content)->mimeType('video/mp4')],
        'idempotency_key' => 'send-video-mp4',
    ])->assertRedirect(route('whatsapp.conversations', ['chat' => $conversation->external_id]))
        ->assertSessionMissing('errors');

    $message = Message::query()->firstOrFail();

    expect($message->type)->toBe('video')
        ->and($message->media_mime_type)->toBe('video/mp4')
        ->and($message->status)->toBe('accepted');

    Http::assertSent(fn ($request): bool => $request->url() === 'http://openwa.test/api/sessions/session-1/messages/send-video'
        && $request['mimetype'] === 'video/mp4'
        && $request['base64'] === base64_encode($content));
    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/media/convert/video'));
});

it('rejects a video larger than the OpenWA JSON body can carry', function () {
    $this->withoutMiddleware(Authenticate::class);

    $conversation = Conversation::query()->create([
        'external_id' => '5491100000000@c.us',
        'title' => 'Cliente Demo',
    ]);

    $this->from(route('whatsapp.conversations', ['chat' => $conversation->external_id]))
        ->post(route('whatsapp.conversations.messages.store', $conversation), [
            'media' => [UploadedFile::fake()->create('large.mp4', 18433, 'video/mp4')],
            'idempotency_key' => 'send-large-video',
        ])->assertSessionHasErrors(['media.0' => 'Cada video puede pesar hasta 18 MB.']);

    expect(Message::query()->count())->toBe(0);
});

it('converts a WebM to MP4 before sending and stores the converted video', function () {
    $this->withoutMiddleware(Authenticate::class);

    Storage::fake('whatsapp_media');
    config()->set('openwa.base_url', 'http://openwa.test/api');
    config()->set('openwa.session_name', 'whatsapp-sistemas');

    $original = "\x1A\x45\xDF\xA3\x9F\x42\x86\x81\x01\x42\x82\x84webm";
    $converted = "\x00\x00\x00\x18ftypisom\x00\x00\x00\x00isomiso2";

    Http::fake([
        'openwa.test/api/sessions/session-1/media/convert/video' => Http::response([
            'base64' => base64_encode($converted),
            'mimetype' => 'video/mp4',
            'bytes' => strlen($converted),
        ]),
        'openwa.test/api/sessions/session-1/messages/send-video' => Http::response(['messageId' => 'converted-video-1']),
        'openwa.test/api/sessions*' => Http::response([
            'data' => ['id' => 'session-1', 'name' => 'whatsapp-sistemas', 'status' => 'ready'],
        ]),
    ]);

    $conversation = Conversation::query()->create([
        'external_id' => '5491100000000@c.us',
        'title' => 'Cliente Demo',
    ]);

    $this->post(route('whatsapp.conversations.messages.store', $conversation), [
        'media' => [UploadedFile::fake()->createWithContent('captura.webm', $original)->mimeType('video/webm')],
        'idempotency_key' => 'send-converted-webm',
    ])->assertRedirect(route('whatsapp.conversations', ['chat' => $conversation->external_id]));

    $message = Message::query()->firstOrFail();

    expect($message->status)->toBe('accepted')
        ->and($message->media_mime_type)->toBe('video/mp4')
        ->and($message->media_filename)->toBe('captura.mp4')
        ->and($message->media_size_bytes)->toBe(strlen($converted))
        ->and($message->media_metadata['converted_from'])->toBe('video/webm');

    Storage::disk('whatsapp_media')->assertExists($message->media_path);
    expect(Storage::disk('whatsapp_media')->get($message->media_path))->toBe($converted);

    $this->get(route('whatsapp.messages.media.show', $message))
        ->assertOk()
        ->assertHeader('Content-Type', 'video/mp4');

    Http::assertSent(fn ($request): bool => $request->url() === 'http://openwa.test/api/sessions/session-1/media/convert/video'
        && $request['base64'] === base64_encode($original));
    Http::assertSent(fn ($request): bool => $request->url() === 'http://openwa.test/api/sessions/session-1/messages/send-video'
        && $request['base64'] === base64_encode($converted)
        && $request['mimetype'] === 'video/mp4'
        && $request['filename'] === 'captura.mp4');
});

it('marks a WebM failed when video conversion is unavailable instead of sending it raw', function () {
    $this->withoutMiddleware(Authenticate::class);

    Storage::fake('whatsapp_media');
    config()->set('openwa.base_url', 'http://openwa.test/api');
    config()->set('openwa.session_name', 'whatsapp-sistemas');

    Http::fake([
        'openwa.test/api/sessions/session-1/media/convert/video' => Http::response(['message' => 'Media conversion is disabled'], 503),
        'openwa.test/api/sessions*' => Http::response([
            'data' => ['id' => 'session-1', 'name' => 'whatsapp-sistemas', 'status' => 'ready'],
        ]),
    ]);

    $conversation = Conversation::query()->create([
        'external_id' => '5491100000000@c.us',
        'title' => 'Cliente Demo',
    ]);

    $this->post(route('whatsapp.conversations.messages.store', $conversation), [
        'media' => [UploadedFile::fake()->createWithContent('captura.webm', 'webm-data')->mimeType('video/webm')],
        'idempotency_key' => 'send-disabled-conversion',
    ])->assertSessionHas('error', 'No se pudo convertir el video: la conversión no está disponible en OpenWA.');

    expect(Message::query()->firstOrFail()->status)->toBe('failed');

    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/messages/send-video'));
});

it('marks a WebM failed when conversion times out before sending it', function () {
    $this->withoutMiddleware(Authenticate::class);

    Storage::fake('whatsapp_media');
    config()->set('openwa.base_url', 'http://openwa.test/api');
    config()->set('openwa.session_name', 'whatsapp-sistemas');

    Http::fake(function ($request) {
        if (str_contains($request->url(), '/media/convert/video')) {
            throw new ConnectionException('Connection timed out');
        }

        return Http::response([
            'data' => ['id' => 'session-1', 'name' => 'whatsapp-sistemas', 'status' => 'ready'],
        ]);
    });

    $conversation = Conversation::query()->create([
        'external_id' => '5491100000000@c.us',
        'title' => 'Cliente Demo',
    ]);

    $this->post(route('whatsapp.conversations.messages.store', $conversation), [
        'media' => [UploadedFile::fake()->createWithContent('captura.webm', 'webm-data')->mimeType('video/webm')],
        'idempotency_key' => 'send-conversion-timeout',
    ])->assertSessionHas('error', 'No se pudo convertir el video: OpenWA tardó demasiado. Intentá de nuevo.');

    expect(Message::query()->firstOrFail()->status)->toBe('failed');
    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/messages/send-video'));
});

it('rejects an oversized converted MP4 before sending it', function () {
    $this->withoutMiddleware(Authenticate::class);

    Storage::fake('whatsapp_media');
    config()->set('openwa.base_url', 'http://openwa.test/api');
    config()->set('openwa.session_name', 'whatsapp-sistemas');

    Http::fake([
        'openwa.test/api/sessions/session-1/media/convert/video' => Http::response([
            'base64' => base64_encode('mp4-data'),
            'mimetype' => 'video/mp4',
            'bytes' => 18 * 1024 * 1024 + 1,
        ]),
        'openwa.test/api/sessions*' => Http::response([
            'data' => ['id' => 'session-1', 'name' => 'whatsapp-sistemas', 'status' => 'ready'],
        ]),
    ]);

    $conversation = Conversation::query()->create([
        'external_id' => '5491100000000@c.us',
        'title' => 'Cliente Demo',
    ]);

    $this->post(route('whatsapp.conversations.messages.store', $conversation), [
        'media' => [UploadedFile::fake()->createWithContent('captura.webm', 'webm-data')->mimeType('video/webm')],
        'idempotency_key' => 'send-oversized-conversion',
    ])->assertSessionHas('error', 'No se pudo convertir el video: el MP4 resultante supera los 18 MB.');

    expect(Message::query()->firstOrFail()->status)->toBe('failed');
    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/messages/send-video'));
});

it('marks a definitive video engine rejection as failed instead of verifying', function (int $status, string $errorMessage) {
    $this->withoutMiddleware(Authenticate::class);

    Storage::fake('whatsapp_media');
    config()->set('openwa.base_url', 'http://openwa.test/api');
    config()->set('openwa.session_name', 'whatsapp-sistemas');

    Http::fake([
        'openwa.test/api/sessions/session-1/messages/send-video' => Http::response([
            'message' => $errorMessage,
        ], $status),
        'openwa.test/api/sessions*' => Http::response([
            'data' => ['id' => 'session-1', 'name' => 'whatsapp-sistemas', 'status' => 'ready'],
        ]),
    ]);

    $conversation = Conversation::query()->create([
        'external_id' => '5491100000000@c.us',
        'title' => 'Cliente Demo',
    ]);

    $this->post(route('whatsapp.conversations.messages.store', $conversation), [
        'media' => [UploadedFile::fake()->create('video.mp4', 1, 'video/mp4')],
        'idempotency_key' => 'send-rejected-video',
    ])->assertSessionHas('error', 'WhatsApp rechazó el video. Probá con otro archivo o formato de video.');

    expect(Message::query()->firstOrFail()->status)->toBe('failed');
})->with([
    [422, 'WhatsApp rejected the video media'],
    [500, 'page threw {"name":"InvalidMediaCheckRepairFailedType"}'],
]);

it('reports an OpenWA media size rejection as a failed send', function () {
    $this->withoutMiddleware(Authenticate::class);

    Storage::fake('whatsapp_media');
    config()->set('openwa.base_url', 'http://openwa.test/api');
    config()->set('openwa.session_name', 'whatsapp-sistemas');

    Http::fake([
        'openwa.test/api/sessions/session-1/messages/send-video' => Http::response([], 413),
        'openwa.test/api/sessions*' => Http::response([
            'data' => ['id' => 'session-1', 'name' => 'whatsapp-sistemas', 'status' => 'ready'],
        ]),
    ]);

    $conversation = Conversation::query()->create([
        'external_id' => '5491100000000@c.us',
        'title' => 'Cliente Demo',
    ]);

    $this->post(route('whatsapp.conversations.messages.store', $conversation), [
        'media' => [UploadedFile::fake()->create('clip.mp4', 1, 'video/mp4')],
        'idempotency_key' => 'send-video-rejected',
    ])->assertSessionHas('error', 'El archivo es demasiado grande para enviar. Probá con uno más pequeño.');

    expect(Message::query()->firstOrFail()->status)->toBe('failed');
});

it('forwards the replied message external id when sending media', function () {
    $this->withoutMiddleware(Authenticate::class);

    Storage::fake('whatsapp_media');
    config()->set('openwa.base_url', 'http://openwa.test/api');
    config()->set('openwa.session_name', 'whatsapp-sistemas');

    Http::fake([
        'openwa.test/api/sessions/session-1/messages/send-image' => Http::response([
            'messageId' => 'openwa-reply-media-1',
        ]),
        'openwa.test/api/sessions*' => Http::response([
            'data' => [
                'id' => 'session-1',
                'name' => 'whatsapp-sistemas',
                'status' => 'ready',
            ],
        ]),
    ]);

    $conversation = Conversation::query()->create([
        'external_id' => '5491100000000@c.us',
        'title' => 'Cliente Demo',
    ]);
    $replyTarget = Message::query()->create([
        'conversation_id' => $conversation->id,
        'external_id' => 'incoming-media-message-1',
        'direction' => 'inbound',
        'body' => null,
        'type' => 'image',
        'status' => 'received',
        'received_at' => now(),
    ]);

    $this->post(route('whatsapp.conversations.messages.store', $conversation), [
        'media' => [UploadedFile::fake()->image('foto.jpg', 20, 20)],
        'reply_to_message_id' => $replyTarget->id,
        'idempotency_key' => 'send-media-reply-key-1',
    ])->assertRedirect(route('whatsapp.conversations', ['chat' => $conversation->external_id]));

    $reply = Message::query()->where('idempotency_key', 'send-media-reply-key-1')->firstOrFail();

    expect($reply->reply_to_message_id)->toBe($replyTarget->id)
        ->and($reply->quoted_message_external_id)->toBe('incoming-media-message-1')
        ->and($reply->quoted_message_snapshot)->toBe([
            'direction' => 'inbound',
            'type' => 'image',
            'body' => null,
            'label' => 'Imagen',
        ]);

    Http::assertSent(fn ($request): bool => $request->url() === 'http://openwa.test/api/sessions/session-1/messages/send-image'
        && $request['quotedMessageId'] === 'incoming-media-message-1');
});

it('stores an outbound contact message and sends it to OpenWA', function () {
    $this->withoutMiddleware(Authenticate::class);

    config()->set('openwa.base_url', 'http://openwa.test/api');
    config()->set('openwa.session_name', 'whatsapp-sistemas');

    Http::fake([
        'openwa.test/api/sessions/session-1/messages/send-contact' => Http::response([
            'messageId' => 'openwa-contact-1',
        ]),
        'openwa.test/api/sessions*' => Http::response([
            'data' => [
                'id' => 'session-1',
                'name' => 'whatsapp-sistemas',
                'status' => 'ready',
            ],
        ]),
    ]);

    $conversation = Conversation::query()->create([
        'external_id' => '5491100000000@c.us',
        'title' => 'Cliente Demo',
    ]);
    $contact = Contact::query()->create([
        'external_id' => '5491199999999@c.us',
        'name' => 'Contacto Demo',
        'phone' => '+54 9 11 9999-9999',
    ]);

    $response = $this
        ->post(route('whatsapp.conversations.contacts.store', $conversation), [
            'contact_id' => $contact->id,
            'idempotency_key' => 'send-contact-key-1',
        ]);

    $response->assertRedirect(route('whatsapp.conversations', ['chat' => $conversation->external_id]));

    $message = Message::query()->firstOrFail();

    expect($message->direction)->toBe('outbound')
        ->and($message->type)->toBe('contact')
        ->and($message->body)->toBe('Contacto Demo')
        ->and($message->status)->toBe('accepted')
        ->and($message->external_id)->toBe('openwa-contact-1')
        ->and($message->media_metadata['contact']['id'])->toBe($contact->id)
        ->and($message->media_metadata['contact']['phone'])->toBe('5491199999999')
        ->and($message->sent_at)->not->toBeNull();

    $conversation->refresh();

    expect($conversation->last_message_id)->toBe($message->id)
        ->and($conversation->last_message_at)->not->toBeNull();

    Http::assertSent(fn ($request): bool => $request->url() === 'http://openwa.test/api/sessions/session-1/messages/send-contact'
        && $request['chatId'] === '5491100000000@c.us'
        && $request['contactName'] === 'Contacto Demo'
        && $request['contactNumber'] === '5491199999999');
});

it('does not call OpenWA when sending a contact without phone', function () {
    $this->withoutMiddleware(Authenticate::class);

    config()->set('openwa.base_url', 'http://openwa.test/api');

    Http::fake([
        'openwa.test/api/*' => Http::response([], 500),
    ]);

    $conversation = Conversation::query()->create([
        'external_id' => '5491100000000@c.us',
        'title' => 'Cliente Demo',
    ]);
    $contact = Contact::query()->create([
        'external_id' => '5491199999999@c.us',
        'name' => 'Contacto Sin Teléfono',
        'phone' => null,
    ]);

    $response = $this
        ->post(route('whatsapp.conversations.contacts.store', $conversation), [
            'contact_id' => $contact->id,
            'idempotency_key' => 'send-contact-no-phone-key-1',
        ]);

    $response->assertRedirect(route('whatsapp.conversations', ['chat' => $conversation->external_id]));
    $response->assertSessionHas('error', 'El contacto seleccionado no tiene un teléfono válido para enviar.');

    expect(Message::query()->count())->toBe(0);

    Http::assertNothingSent();
});

it('rejects unsupported outbound media with a Spanish validation error', function () {
    $this->withoutMiddleware(Authenticate::class);

    $conversation = Conversation::query()->create([
        'external_id' => '5491100000000@c.us',
        'title' => 'Cliente Demo',
    ]);

    $file = UploadedFile::fake()->create('malware.exe', 1, 'application/x-msdownload');

    $response = $this
        ->from(route('whatsapp.conversations', ['chat' => $conversation->external_id]))
        ->post(route('whatsapp.conversations.messages.store', $conversation), [
            'media' => [$file],
            'idempotency_key' => 'send-invalid-media-key-1',
        ]);

    $response->assertRedirect(route('whatsapp.conversations', ['chat' => $conversation->external_id]));
    $response->assertSessionHasErrors([
        'media.0' => 'Tipo de archivo no permitido.',
    ]);

    expect(Message::query()->count())->toBe(0);
});

it('rejects a PHP-rejected upload without trying to read its MIME type', function () {
    $this->withoutMiddleware(Authenticate::class);

    $conversation = Conversation::query()->create([
        'external_id' => '5491100000000@c.us',
        'title' => 'Cliente Demo',
    ]);

    $file = new UploadedFile('', 'clip.webm', 'video/webm', UPLOAD_ERR_INI_SIZE, true);

    $this->from(route('whatsapp.conversations', ['chat' => $conversation->external_id]))
        ->post(route('whatsapp.conversations.messages.store', $conversation), [
            'media' => [$file],
            'idempotency_key' => 'send-rejected-upload',
        ])
        ->assertRedirect(route('whatsapp.conversations', ['chat' => $conversation->external_id]))
        ->assertSessionHasErrors([
            'media.0' => 'No se pudo subir el archivo. Revisá el límite de carga del servidor e intentá de nuevo.',
        ]);

    expect(Message::query()->count())->toBe(0);
});

it('sends up to three media files as separate messages with derived idempotency keys', function () {
    $this->withoutMiddleware(Authenticate::class);

    Storage::fake('whatsapp_media');
    config()->set('openwa.base_url', 'http://openwa.test/api');
    config()->set('openwa.session_name', 'whatsapp-sistemas');

    Http::fake([
        'openwa.test/api/sessions/session-1/messages/send-document' => Http::sequence()
            ->push(['messageId' => 'openwa-doc-1'])
            ->push(['messageId' => 'openwa-doc-2'])
            ->push(['messageId' => 'openwa-doc-3']),
        'openwa.test/api/sessions*' => Http::response([
            'data' => [
                'id' => 'session-1',
                'name' => 'whatsapp-sistemas',
                'status' => 'ready',
            ],
        ]),
    ]);

    $conversation = Conversation::query()->create([
        'external_id' => '5491100000000@c.us',
        'title' => 'Cliente Demo',
    ]);

    $response = $this
        ->post(route('whatsapp.conversations.messages.store', $conversation), [
            'body' => 'Adjuntos',
            'media' => [
                UploadedFile::fake()->create('consulta.sql', 1, 'text/plain'),
                UploadedFile::fake()->create('notas.rs', 1, 'text/plain'),
                UploadedFile::fake()->create('datos.int', 1, 'application/octet-stream'),
            ],
            'idempotency_key' => 'send-files-key',
        ]);

    $response->assertRedirect(route('whatsapp.conversations', ['chat' => $conversation->external_id]));

    $messages = Message::query()->orderBy('id')->get();

    expect($messages)->toHaveCount(3)
        ->and($messages[0]->body)->toBe('Adjuntos')
        ->and($messages[1]->body)->toBeNull()
        ->and($messages[2]->body)->toBeNull()
        ->and($messages->pluck('idempotency_key')->all())->toBe([
            'send-files-key-1',
            'send-files-key-2',
            'send-files-key-3',
        ])
        ->and($messages->pluck('status')->all())->toBe(['accepted', 'accepted', 'accepted']);

    Http::assertSentCount(4);
});

it('rejects more than three media files', function () {
    $this->withoutMiddleware(Authenticate::class);

    $conversation = Conversation::query()->create([
        'external_id' => '5491100000000@c.us',
        'title' => 'Cliente Demo',
    ]);

    $response = $this
        ->from(route('whatsapp.conversations', ['chat' => $conversation->external_id]))
        ->post(route('whatsapp.conversations.messages.store', $conversation), [
            'media' => [
                UploadedFile::fake()->create('a.txt', 1, 'text/plain'),
                UploadedFile::fake()->create('b.txt', 1, 'text/plain'),
                UploadedFile::fake()->create('c.txt', 1, 'text/plain'),
                UploadedFile::fake()->create('d.txt', 1, 'text/plain'),
            ],
            'idempotency_key' => 'send-too-many-key',
        ]);

    $response->assertRedirect(route('whatsapp.conversations', ['chat' => $conversation->external_id]));
    $response->assertSessionHasErrors([
        'media' => 'Podés enviar hasta 3 archivos por vez.',
    ]);

    expect(Message::query()->count())->toBe(0);
});

it('marks outbound messages as failed when OpenWA rejects the send', function () {
    $this->withoutMiddleware(Authenticate::class);

    config()->set('openwa.base_url', 'http://openwa.test/api');
    config()->set('openwa.session_name', 'whatsapp-sistemas');

    Http::fake([
        'openwa.test/api/sessions/session-1/messages/send-text' => Http::response([
            'message' => 'chatId es obligatorio',
        ], 422),
        'openwa.test/api/sessions*' => Http::response([
            'data' => [
                'id' => 'session-1',
                'name' => 'whatsapp-sistemas',
                'status' => 'ready',
            ],
        ]),
    ]);

    $conversation = Conversation::query()->create([
        'external_id' => '5491100000000@c.us',
        'title' => 'Cliente Demo',
    ]);

    $response = $this
        ->post(route('whatsapp.conversations.messages.store', $conversation), [
            'body' => 'Hola desde Laravel',
            'idempotency_key' => 'send-openwa-error-key-1',
        ]);

    $response->assertRedirect(route('whatsapp.conversations', ['chat' => $conversation->external_id]));
    $response->assertSessionHas('error', 'Revisá el destinatario, el texto o el adjunto.');

    $message = Message::query()->firstOrFail();

    expect($message->status)->toBe('failed')
        ->and($message->error_message)->toBe('Revisá el destinatario, el texto o el adjunto.');
});

it('marks outbound messages as verifying when OpenWA send confirmation is ambiguous', function () {
    $this->withoutMiddleware(Authenticate::class);

    config()->set('openwa.base_url', 'http://openwa.test/api');
    config()->set('openwa.session_name', 'whatsapp-sistemas');

    Http::fake(function ($request) {
        if ($request->url() === 'http://openwa.test/api/sessions/session-1/messages/send-text') {
            throw new ConnectionException('Connection timed out');
        }

        return Http::response([
            'data' => [
                'id' => 'session-1',
                'name' => 'whatsapp-sistemas',
                'status' => 'ready',
            ],
        ]);
    });

    $conversation = Conversation::query()->create([
        'external_id' => '5491100000000@c.us',
        'title' => 'Cliente Demo',
    ]);

    $response = $this
        ->post(route('whatsapp.conversations.messages.store', $conversation), [
            'body' => 'Hola con corte',
            'idempotency_key' => 'send-openwa-timeout-key-1',
        ]);

    $response->assertRedirect(route('whatsapp.conversations', ['chat' => $conversation->external_id]));
    $response->assertSessionMissing('error');

    $message = Message::query()->firstOrFail();

    expect($message->status)->toBe('verifying')
        ->and($message->error_message)->toBeNull();
});

it('does not duplicate messages for the same idempotency key', function () {
    $this->withoutMiddleware(Authenticate::class);

    config()->set('openwa.base_url', 'http://openwa.test/api');

    Http::fake([
        'openwa.test/api/*' => Http::response([
            'data' => [
                'id' => 'session-1',
                'status' => 'ready',
            ],
        ]),
    ]);

    $conversation = Conversation::query()->create([
        'external_id' => '5491100000000@c.us',
        'title' => 'Cliente Demo',
    ]);

    Message::query()->create([
        'conversation_id' => $conversation->id,
        'direction' => 'outbound',
        'body' => 'Mensaje existente',
        'status' => 'accepted',
        'idempotency_key' => 'send-key-1',
        'sent_at' => now(),
    ]);

    $response = $this
        ->post(route('whatsapp.conversations.messages.store', $conversation), [
            'body' => 'Mensaje duplicado',
            'idempotency_key' => 'send-key-1',
        ]);

    $response->assertRedirect(route('whatsapp.conversations', ['chat' => $conversation->external_id]));

    expect(Message::query()->count())->toBe(1);

    Http::assertNothingSent();
});
