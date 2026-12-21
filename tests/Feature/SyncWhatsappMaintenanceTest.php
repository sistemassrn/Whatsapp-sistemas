<?php

use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    config([
        'openwa.api_key' => 'testing-key',
        'openwa.base_url' => 'http://openwa.test/api',
        'openwa.session_name' => 'whatsapp-sistemas',
        'openwa.sync_recent.limit_chats' => 3,
        'openwa.sync_recent.limit_messages' => 4,
        'openwa.retry_media.limit' => 5,
        'openwa.retry_media.minutes' => 1440,
    ]);
});

it('runs recent sync before retrying media', function () {
    Http::fake(function ($request) {
        $url = rawurldecode(rawurldecode($request->url()));

        if (str_contains($url, '/sessions/session-1/chats')) {
            return Http::response(['data' => []]);
        }

        if (str_contains($url, '/sessions')) {
            return Http::response([
                'data' => [
                    'id' => 'session-1',
                    'name' => 'whatsapp-sistemas',
                    'status' => 'ready',
                ],
            ]);
        }

        return Http::response([], 404);
    });

    $this->artisan('whatsapp:sync-maintenance')
        ->expectsOutput('Iniciando mantenimiento de sincronización de WhatsApp.')
        ->expectsOutput('Chats escaneados: 0')
        ->expectsOutput('Sincronización reciente completada. La multimedia omitida se recupera con retry-media.')
        ->expectsOutput('Intentados: 0')
        ->expectsOutput('Mantenimiento de sincronización de WhatsApp completado.')
        ->assertSuccessful();

    expect(Message::query()->count())->toBe(0);
});

it('does not report success when recent sync cannot reach OpenWA', function () {
    Http::fake(['openwa.test/api/sessions*' => Http::response([], 503)]);

    $this->artisan('whatsapp:sync-maintenance')
        ->expectsOutput('whatsapp:sync-recent falló con código 1.')
        ->assertFailed();

    Http::assertSentCount(2);
});

it('recovers pending images even when a chat history sync fails', function () {
    Storage::fake('whatsapp_media');

    $conversation = Conversation::query()->create([
        'external_id' => '5491100000000@c.us',
        'title' => 'Cliente Demo',
    ]);

    $message = Message::query()->create([
        'conversation_id' => $conversation->id,
        'external_id' => 'wamid-recover-after-sync-failure',
        'direction' => 'inbound',
        'type' => 'image',
        'status' => 'received',
        'received_at' => now(),
        'media_download_status' => 'omitted',
    ]);

    Http::fake(function ($request) {
        $url = rawurldecode(rawurldecode($request->url()));

        if (str_contains($url, '/media')) {
            return Http::response('image-bytes', 200, ['Content-Type' => 'image/jpeg']);
        }

        if (str_contains($url, '/history')) {
            return Http::response([], 503);
        }

        if (str_contains($url, '/sessions/session-1/chats')) {
            return Http::response(['data' => [['id' => '5491100000000@c.us', 'name' => 'Cliente Demo']]]);
        }

        return Http::response([
            'data' => ['id' => 'session-1', 'name' => 'whatsapp-sistemas', 'status' => 'ready'],
        ]);
    });

    $this->artisan('whatsapp:sync-maintenance')
        ->expectsOutput('Guardados: 1')
        ->assertFailed();

    expect($message->refresh()->media_download_status)->toBe('stored');
});

it('bounds manual maintenance media work without losing the remaining retries', function () {
    Storage::fake('whatsapp_media');
    config(['openwa.sync_maintenance_media_limit' => 2]);

    $conversation = Conversation::query()->create([
        'external_id' => '5491100000000@c.us',
        'title' => 'Cliente Demo',
    ]);

    foreach (['first', 'second', 'third'] as $suffix) {
        Message::query()->create([
            'conversation_id' => $conversation->id,
            'external_id' => "wamid-maintenance-{$suffix}",
            'direction' => 'inbound',
            'type' => 'image',
            'status' => 'received',
            'received_at' => now(),
            'media_mime_type' => 'image/jpeg',
            'media_download_status' => 'omitted',
        ]);
    }

    Http::fake(function ($request) {
        $url = rawurldecode(rawurldecode($request->url()));

        if (str_contains($url, '/media')) {
            return Http::response('image-bytes', 200, ['Content-Type' => 'image/jpeg']);
        }

        if (str_contains($url, '/sessions/session-1/chats')) {
            return Http::response(['data' => []]);
        }

        return Http::response([
            'data' => ['id' => 'session-1', 'name' => 'whatsapp-sistemas', 'status' => 'ready'],
        ]);
    });

    $this->artisan('whatsapp:sync-maintenance')
        ->expectsOutput('Intentados: 2')
        ->assertSuccessful();

    expect(Message::query()->where('media_download_status', 'stored')->count())->toBe(2)
        ->and(Message::query()->where('media_download_status', 'omitted')->count())->toBe(1);
});

it('reports maintenance failure when an image still cannot be recovered', function () {
    config(['openwa.sync_maintenance_media_limit' => 1]);

    $conversation = Conversation::query()->create([
        'external_id' => '5491100000000@c.us',
        'title' => 'Cliente Demo',
    ]);

    Message::query()->create([
        'conversation_id' => $conversation->id,
        'external_id' => 'wamid-unavailable-image',
        'direction' => 'inbound',
        'type' => 'image',
        'status' => 'received',
        'received_at' => now(),
        'media_download_status' => 'omitted',
    ]);

    Http::fake(function ($request) {
        $url = rawurldecode(rawurldecode($request->url()));

        if (str_contains($url, '/media')) {
            return Http::response([], 404);
        }

        if (str_contains($url, '/history') || str_contains($url, '/sessions/session-1/chats')) {
            return Http::response(['data' => []]);
        }

        return Http::response([
            'data' => ['id' => 'session-1', 'name' => 'whatsapp-sistemas', 'status' => 'ready'],
        ]);
    });

    $this->artisan('whatsapp:sync-maintenance')
        ->expectsOutput('Fallidos: 1')
        ->assertFailed();

    expect(Message::query()->firstOrFail()->media_download_status)->toBe('omitted');
});
