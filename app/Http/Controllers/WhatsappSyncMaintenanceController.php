<?php

namespace App\Http\Controllers;

use App\Jobs\RunWhatsappSyncMaintenance;
use App\Models\WhatsappAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WhatsappSyncMaintenanceController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(): RedirectResponse
    {
        $requestLock = Cache::lock('whatsapp:sync-maintenance:request', 10);

        if (! $requestLock->get()) {
            return redirect()
                ->back()
                ->with('error', 'Ya hay una sincronización en curso o esperando ejecución.');
        }

        try {
            if ($this->isMaintenanceRunning()) {
                return redirect()
                    ->back()
                    ->with('error', 'Ya hay una sincronización en curso o esperando ejecución.');
            }

            $runId = Str::uuid()->toString();

            $this->account()->forceFill([
                'maintenance_run_id' => $runId,
                'maintenance_status' => 'queued',
                'maintenance_reason' => 'manual',
                'maintenance_requested_at' => now(),
                'maintenance_started_at' => null,
                'maintenance_finished_at' => null,
                'maintenance_duration_seconds' => null,
                'maintenance_error' => null,
                'maintenance_phase' => 'Esperando al worker',
                'maintenance_heartbeat_at' => null,
            ])->save();

            RunWhatsappSyncMaintenance::dispatch('manual', $runId)->afterResponse();

            return redirect()
                ->back()
                ->with('success', 'Sincronización de mantenimiento solicitada.');
        } finally {
            $requestLock->release();
        }
    }

    public function status(): JsonResponse
    {
        return response()->json(WhatsappAccount::maintenanceSnapshot())
            ->header('Cache-Control', 'no-store');
    }

    public function cancel(string $runId): RedirectResponse
    {
        $result = DB::transaction(function () use ($runId): string {
            $account = WhatsappAccount::query()
                ->where('name', (string) config('openwa.session_name'))
                ->lockForUpdate()
                ->first();

            if ($account === null || $account->maintenance_run_id !== $runId) {
                return 'La sincronización seleccionada ya no es la actual.';
            }

            if ($account->maintenance_status === 'queued') {
                $account->forceFill([
                    'maintenance_status' => 'cancelled',
                    'maintenance_phase' => null,
                    'maintenance_finished_at' => now(),
                    'maintenance_error' => null,
                ])->save();

                return '';
            }

            if ($account->maintenance_status === 'running') {
                $account->forceFill([
                    'maintenance_status' => 'cancelling',
                    'maintenance_phase' => 'Deteniendo en el próximo paso',
                ])->save();

                return '';
            }

            return 'Esta sincronización ya terminó o está en proceso de cancelación.';
        });

        return redirect()->back()->with($result === '' ? 'success' : 'error', $result === ''
            ? 'Se solicitó detener la sincronización.'
            : $result);
    }

    private function isMaintenanceRunning(): bool
    {
        $account = $this->account(false);

        if ($account !== null) {
            if ($account->markMaintenanceStaleIfNeeded()) {
                $account->refresh();
            }

            if (in_array($account->maintenance_status, ['queued', 'running', 'cancelling'], true)) {
                return true;
            }
        }

        $lock = Cache::lock(RunWhatsappSyncMaintenance::lockName(), RunWhatsappSyncMaintenance::lockSeconds());

        if (! $lock->get()) {
            return true;
        }

        $lock->release();

        return false;
    }

    private function account(bool $create = true): ?WhatsappAccount
    {
        $query = WhatsappAccount::query()->where('name', (string) config('openwa.session_name'));

        if (! $create) {
            return $query->first();
        }

        return WhatsappAccount::query()->firstOrCreate([
            'name' => (string) config('openwa.session_name'),
        ], [
            'status' => 'disconnected',
        ]);
    }
}
