<?php

namespace App\Jobs;

use App\Models\WhatsappAccount;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

#[Timeout(self::TIMEOUT_SECONDS)]
#[FailOnTimeout]
class RunWhatsappSyncMaintenance implements ShouldQueue
{
    use Queueable;

    private const TIMEOUT_SECONDS = 1500;

    public string $runId;

    public function __construct(public string $reason = 'manual', ?string $runId = null)
    {
        $this->runId = $runId ?? Str::uuid()->toString();
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $lock = Cache::lock(self::lockName(), self::lockSeconds());

        if (! $lock->get()) {
            return;
        }

        try {
            $startedAt = now();
            $account = $this->account();
            $started = DB::transaction(function () use ($account, $startedAt): bool {
                $current = WhatsappAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();

                if ($current->isMaintenanceStale()) {
                    $current->forceFill([
                        'maintenance_status' => 'failed',
                        'maintenance_finished_at' => $startedAt,
                        'maintenance_error' => WhatsappAccount::STALE_MAINTENANCE_ERROR,
                    ])->save();
                }

                if ($current->maintenance_run_id === $this->runId && $current->maintenance_status !== 'queued') {
                    return false;
                }

                if (in_array($current->maintenance_status, ['queued', 'running', 'cancelling'], true)
                    && $current->maintenance_run_id !== $this->runId) {
                    return false;
                }

                $current->forceFill([
                    'maintenance_run_id' => $this->runId,
                    'maintenance_status' => 'running',
                    'maintenance_reason' => $this->reason,
                    'maintenance_requested_at' => $current->maintenance_run_id === $this->runId
                        ? ($current->maintenance_requested_at ?? $startedAt)
                        : $startedAt,
                    'maintenance_started_at' => $startedAt,
                    'maintenance_heartbeat_at' => $startedAt,
                    'maintenance_phase' => 'Iniciando sincronización',
                    'maintenance_finished_at' => null,
                    'maintenance_duration_seconds' => null,
                    'maintenance_error' => null,
                ])->save();

                return true;
            });

            if (! $started) {
                return;
            }

            WhatsappAccount::checkpoint($this->runId, 'Iniciando sincronización');
            $exitCode = Artisan::call('whatsapp:sync-maintenance', ['--run-id' => $this->runId]);
            $output = trim(Artisan::output());

            if ($exitCode !== 0) {
                $this->markFailed($output !== '' ? $output : "whatsapp:sync-maintenance falló con código {$exitCode}.");

                return;
            }

            $account->finishMaintenance($this->runId, 'success');
        } catch (Throwable $exception) {
            $output = trim(Artisan::output());
            $message = $exception->getMessage();

            if ($output !== '') {
                $message .= PHP_EOL.$output;
            }

            $this->markFailed($message);
        } finally {
            $lock->release();
        }
    }

    public function failed(?Throwable $exception): void
    {
        $this->markFailed($exception?->getMessage() ?? 'La sincronización superó el tiempo máximo del worker.');
    }

    public static function lockName(): string
    {
        return 'whatsapp:sync-maintenance';
    }

    public static function lockSeconds(): int
    {
        return self::TIMEOUT_SECONDS + 120;
    }

    private function account(): WhatsappAccount
    {
        return WhatsappAccount::query()->firstOrCreate([
            'name' => (string) config('openwa.session_name'),
        ], [
            'status' => 'disconnected',
        ]);
    }

    private function markFailed(string $message): void
    {
        $this->account()->finishMaintenance($this->runId, 'failed', $message);
    }
}
