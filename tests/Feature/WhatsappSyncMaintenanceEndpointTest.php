<?php

use App\Jobs\RunWhatsappSyncMaintenance;
use App\Models\WhatsappAccount;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->withoutMiddleware(Authenticate::class);
    config(['openwa.session_name' => 'whatsapp-sistemas']);
    Cache::flush();
});

it('dispatches the maintenance sync job from the manual endpoint', function () {
    Queue::fake();
    config(['queue.default' => 'sync']);

    $this->post(route('whatsapp.sync-maintenance'))
        ->assertRedirect()
        ->assertSessionHas('success', 'Sincronización de mantenimiento solicitada.');

    Queue::assertPushed(RunWhatsappSyncMaintenance::class, function (RunWhatsappSyncMaintenance $job) {
        return $job->reason === 'manual';
    });

    $account = WhatsappAccount::query()->where('name', 'whatsapp-sistemas')->firstOrFail();

    expect($account->maintenance_status)->toBe('queued')
        ->and($account->maintenance_reason)->toBe('manual')
        ->and($account->maintenance_requested_at)->not->toBeNull()
        ->and($account->maintenance_started_at)->toBeNull();
});

it('expires the maintenance lock shortly after the worker timeout', function () {
    $timeout = (new ReflectionClass(RunWhatsappSyncMaintenance::class))->getAttributes(Timeout::class)[0]->newInstance()->timeout;

    expect($timeout)->toBe(1500)
        ->and(config('queue.connections.database.retry_after'))->toBeGreaterThan($timeout)
        ->and(RunWhatsappSyncMaintenance::lockSeconds())->toBe(1620)
        ->and(WhatsappAccount::maintenanceStaleMinutes())->toBe(27);
});

it('does not dispatch a duplicate sync while the lock is held', function () {
    Queue::fake();

    $lock = Cache::lock(RunWhatsappSyncMaintenance::lockName(), RunWhatsappSyncMaintenance::lockSeconds());
    $lock->get();

    try {
        $this->post(route('whatsapp.sync-maintenance'))
            ->assertRedirect()
            ->assertSessionHas('error', 'Ya hay una sincronización en curso o esperando ejecución.');

        Queue::assertNotPushed(RunWhatsappSyncMaintenance::class);
    } finally {
        $lock->release();
    }
});

it('does not enqueue two manual runs while another request is preparing one', function () {
    Queue::fake();
    $lock = Cache::lock('whatsapp:sync-maintenance:request', 10);
    $lock->get();

    try {
        $this->post(route('whatsapp.sync-maintenance'))
            ->assertRedirect()
            ->assertSessionHas('error', 'Ya hay una sincronización en curso o esperando ejecución.');

        Queue::assertNotPushed(RunWhatsappSyncMaintenance::class);
    } finally {
        $lock->release();
    }
});

it('marks stale persisted maintenance as failed before queuing a new manual sync', function () {
    Queue::fake();
    config(['openwa.sync_maintenance_stale_minutes' => 90]);

    WhatsappAccount::query()->create([
        'name' => 'whatsapp-sistemas',
        'status' => 'ready',
        'maintenance_status' => 'running',
        'maintenance_started_at' => now()->subMinutes(91),
    ]);

    $this->post(route('whatsapp.sync-maintenance'))
        ->assertRedirect()
        ->assertSessionHas('success', 'Sincronización de mantenimiento solicitada.');

    Queue::assertPushed(RunWhatsappSyncMaintenance::class);

    $account = WhatsappAccount::query()->where('name', 'whatsapp-sistemas')->firstOrFail();

    expect($account->maintenance_status)->toBe('queued')
        ->and($account->maintenance_reason)->toBe('manual')
        ->and($account->maintenance_error)->toBeNull();
});

it('marks stale queued maintenance as failed when checking the conversation maintenance props', function () {
    $account = WhatsappAccount::query()->create([
        'name' => 'whatsapp-sistemas',
        'status' => 'ready',
        'maintenance_status' => 'queued',
        'maintenance_requested_at' => now()->subMinutes(91),
    ]);

    $account->markMaintenanceStaleIfNeeded();
    $account->refresh();

    expect($account->maintenance_status)->toBe('failed')
        ->and($account->maintenance_finished_at)->not->toBeNull()
        ->and($account->maintenance_duration_seconds)->toBeGreaterThanOrEqual(91 * 60)
        ->and($account->maintenance_error)->toBe(WhatsappAccount::STALE_MAINTENANCE_ERROR);
});

it('does not dispatch a duplicate sync while the persisted status is fresh running', function () {
    Queue::fake();

    WhatsappAccount::query()->create([
        'name' => 'whatsapp-sistemas',
        'status' => 'ready',
        'maintenance_status' => 'running',
        'maintenance_started_at' => now(),
    ]);

    $this->post(route('whatsapp.sync-maintenance'))
        ->assertRedirect()
        ->assertSessionHas('error', 'Ya hay una sincronización en curso o esperando ejecución.');

    Queue::assertNotPushed(RunWhatsappSyncMaintenance::class);
});

it('does not dispatch a duplicate sync while the persisted status is fresh queued', function () {
    Queue::fake();

    WhatsappAccount::query()->create([
        'name' => 'whatsapp-sistemas',
        'status' => 'ready',
        'maintenance_status' => 'queued',
        'maintenance_requested_at' => now(),
    ]);

    $this->post(route('whatsapp.sync-maintenance'))
        ->assertRedirect()
        ->assertSessionHas('error', 'Ya hay una sincronización en curso o esperando ejecución.');

    Queue::assertNotPushed(RunWhatsappSyncMaintenance::class);
});

it('persists successful maintenance job status', function () {
    Carbon::setTestNow('2026-10-09 10:00:00');
    $job = new RunWhatsappSyncMaintenance('scheduled', 'run-success');

    Artisan::shouldReceive('call')
        ->once()
        ->with('whatsapp:sync-maintenance', ['--run-id' => 'run-success'])
        ->andReturn(0);
    Artisan::shouldReceive('output')
        ->once()
        ->andReturn('Mantenimiento completado.');

    $job->handle();

    $account = WhatsappAccount::query()->where('name', 'whatsapp-sistemas')->firstOrFail();

    expect($account->maintenance_status)->toBe('success')
        ->and($account->maintenance_reason)->toBe('scheduled')
        ->and($account->maintenance_requested_at)->not->toBeNull()
        ->and($account->maintenance_started_at)->not->toBeNull()
        ->and($account->maintenance_finished_at)->not->toBeNull()
        ->and($account->maintenance_duration_seconds)->toBe(0)
        ->and($account->maintenance_error)->toBeNull();

    Carbon::setTestNow();
});

it('persists failed maintenance job status', function () {
    $job = new RunWhatsappSyncMaintenance('manual', 'run-failed');

    Artisan::shouldReceive('call')
        ->once()
        ->with('whatsapp:sync-maintenance', ['--run-id' => 'run-failed'])
        ->andReturn(1);
    Artisan::shouldReceive('output')
        ->once()
        ->andReturn('Falló el mantenimiento.');

    $job->handle();

    $account = WhatsappAccount::query()->where('name', 'whatsapp-sistemas')->firstOrFail();

    expect($account->maintenance_status)->toBe('failed')
        ->and($account->maintenance_started_at)->not->toBeNull()
        ->and($account->maintenance_finished_at)->not->toBeNull()
        ->and($account->maintenance_error)->toContain('Falló el mantenimiento.');
});

it('persists a worker failure instead of leaving manual maintenance running', function () {
    $job = new RunWhatsappSyncMaintenance;

    WhatsappAccount::query()->create([
        'name' => 'whatsapp-sistemas',
        'status' => 'connected',
        'maintenance_status' => 'running',
        'maintenance_run_id' => $job->runId,
        'maintenance_reason' => 'manual',
        'maintenance_started_at' => now()->subMinute(),
    ]);

    $job->failed(new RuntimeException('El worker superó el tiempo máximo.'));

    $account = WhatsappAccount::query()->where('name', 'whatsapp-sistemas')->firstOrFail();

    expect($account->maintenance_status)->toBe('failed')
        ->and($account->maintenance_finished_at)->not->toBeNull()
        ->and($account->maintenance_error)->toContain('El worker superó el tiempo máximo.');
});

it('cancels a queued manual run before the worker can start it', function () {
    Queue::fake();

    $this->post(route('whatsapp.sync-maintenance'))->assertRedirect();

    $account = WhatsappAccount::query()->where('name', 'whatsapp-sistemas')->firstOrFail();
    $runId = $account->maintenance_run_id;

    $this->post(route('whatsapp.sync-maintenance.cancel', ['runId' => $runId]))->assertRedirect();

    Artisan::shouldReceive('call')->never();
    (new RunWhatsappSyncMaintenance('manual', $runId))->handle();

    expect($account->refresh()->maintenance_status)->toBe('cancelled')
        ->and($account->maintenance_finished_at)->not->toBeNull();
});

it('keeps a running cancellation pending until the worker checks it', function () {
    $account = WhatsappAccount::query()->create([
        'name' => 'whatsapp-sistemas',
        'status' => 'connected',
        'maintenance_run_id' => 'run-cancel',
        'maintenance_status' => 'running',
        'maintenance_started_at' => now(),
        'maintenance_heartbeat_at' => now(),
    ]);

    $this->post(route('whatsapp.sync-maintenance.cancel', ['runId' => 'run-cancel']))->assertRedirect();

    expect($account->refresh()->maintenance_status)->toBe('cancelling');

    try {
        WhatsappAccount::checkpoint('run-cancel', 'Siguiente chat');
        $this->fail('El siguiente paso debería respetar la cancelación.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toContain('cancelada');
    }

    $account->finishMaintenance('run-cancel', 'success');

    expect($account->refresh()->maintenance_status)->toBe('cancelled')
        ->and($account->maintenance_finished_at)->not->toBeNull();
});

it('refuses to cancel a run that has already been replaced', function () {
    $account = WhatsappAccount::query()->create([
        'name' => 'whatsapp-sistemas',
        'status' => 'connected',
        'maintenance_run_id' => 'run-new',
        'maintenance_status' => 'running',
        'maintenance_started_at' => now(),
        'maintenance_heartbeat_at' => now(),
    ]);

    $this->post(route('whatsapp.sync-maintenance.cancel', ['runId' => 'run-old']))
        ->assertRedirect()
        ->assertSessionHas('error', 'La sincronización seleccionada ya no es la actual.');

    expect($account->refresh()->maintenance_status)->toBe('running');
});

it('detects a stopped worker through the status endpoint and does not accept a late success', function () {
    $account = WhatsappAccount::query()->create([
        'name' => 'whatsapp-sistemas',
        'status' => 'connected',
        'maintenance_run_id' => 'run-stale',
        'maintenance_status' => 'running',
        'maintenance_started_at' => now()->subMinutes(5),
        'maintenance_heartbeat_at' => now()->subMinutes(4),
    ]);

    $this->getJson(route('whatsapp.sync-maintenance.status'))
        ->assertOk()
        ->assertJsonPath('status', 'failed')
        ->assertJsonPath('run_id', 'run-stale');

    $account->finishMaintenance('run-stale', 'success');

    expect($account->refresh()->maintenance_status)->toBe('failed')
        ->and($account->maintenance_error)->toBe(WhatsappAccount::STALE_MAINTENANCE_ERROR);
});

it('lets the scheduler mark an abandoned queued run as failed without a page visit', function () {
    $account = WhatsappAccount::query()->create([
        'name' => 'whatsapp-sistemas',
        'status' => 'connected',
        'maintenance_run_id' => 'run-no-worker',
        'maintenance_status' => 'queued',
        'maintenance_requested_at' => now()->subMinutes(11),
    ]);

    $this->artisan('whatsapp:check-sync-maintenance')->assertSuccessful();

    expect($account->refresh()->maintenance_status)->toBe('failed')
        ->and($account->maintenance_finished_at)->not->toBeNull();
});

it('prevents an old worker failure from overwriting a newer run', function () {
    $account = WhatsappAccount::query()->create([
        'name' => 'whatsapp-sistemas',
        'status' => 'connected',
        'maintenance_run_id' => 'run-new',
        'maintenance_status' => 'running',
        'maintenance_started_at' => now(),
    ]);

    (new RunWhatsappSyncMaintenance('manual', 'run-old'))->failed(new RuntimeException('Error anterior'));

    expect($account->refresh()->maintenance_status)->toBe('running')
        ->and($account->maintenance_error)->toBeNull();
});

it('stops the real maintenance loop before the next chat after cancellation', function () {
    config([
        'openwa.base_url' => 'http://openwa.test/api',
        'openwa.session_name' => 'whatsapp-sistemas',
    ]);

    $account = WhatsappAccount::query()->create([
        'name' => 'whatsapp-sistemas',
        'status' => 'connected',
        'maintenance_run_id' => 'run-loop-cancel',
        'maintenance_status' => 'queued',
        'maintenance_requested_at' => now(),
    ]);

    Http::fake(function ($request) use ($account) {
        $url = rawurldecode(rawurldecode($request->url()));

        if (str_contains($url, '/messages/5491111111111@c.us/history')) {
            $account->refresh()->forceFill(['maintenance_status' => 'cancelling'])->save();

            return Http::response(['data' => []]);
        }

        if (str_contains($url, '/sessions/session-1/chats')) {
            return Http::response(['data' => [
                ['id' => '5491111111111@c.us', 'name' => 'Primero'],
                ['id' => '5492222222222@c.us', 'name' => 'Segundo'],
            ]]);
        }

        return Http::response([
            'data' => ['id' => 'session-1', 'name' => 'whatsapp-sistemas', 'status' => 'ready'],
        ]);
    });

    (new RunWhatsappSyncMaintenance('manual', 'run-loop-cancel'))->handle();

    expect($account->refresh()->maintenance_status)->toBe('cancelled');

    Http::assertNotSent(fn ($request): bool => str_contains(rawurldecode(rawurldecode($request->url())), '/messages/5492222222222@c.us/history'));
});
