<?php

namespace App\Models;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property string $name
 * @property string $status
 * @property string|null $phone_number
 * @property Carbon|null $last_seen_at
 * @property string|null $last_error
 * @property Carbon|null $maintenance_started_at
 * @property Carbon|null $maintenance_finished_at
 * @property Carbon|null $maintenance_requested_at
 * @property int|null $maintenance_duration_seconds
 * @property string|null $maintenance_status
 * @property string|null $maintenance_reason
 * @property string|null $maintenance_error
 * @property string|null $maintenance_run_id
 * @property string|null $maintenance_phase
 * @property Carbon|null $maintenance_heartbeat_at
 * @property string|null $openwa_last_status
 * @property Carbon|null $openwa_last_checked_at
 * @property Carbon|null $openwa_last_ready_at
 * @property Carbon|null $openwa_last_recovery_sync_at
 * @property string|null $openwa_recovery_sync_error
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class WhatsappAccount extends WhatsappModel
{
    public const STALE_MAINTENANCE_ERROR = 'La sincronización quedó sin confirmación de finalización. Puede haber sido interrumpida o excedió el tiempo máximo.';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'status',
        'phone_number',
        'last_seen_at',
        'last_error',
        'maintenance_started_at',
        'maintenance_finished_at',
        'maintenance_requested_at',
        'maintenance_duration_seconds',
        'maintenance_status',
        'maintenance_reason',
        'maintenance_error',
        'maintenance_run_id',
        'maintenance_phase',
        'maintenance_heartbeat_at',
        'openwa_last_status',
        'openwa_last_checked_at',
        'openwa_last_ready_at',
        'openwa_last_recovery_sync_at',
        'openwa_recovery_sync_error',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
            'maintenance_started_at' => 'datetime',
            'maintenance_finished_at' => 'datetime',
            'maintenance_requested_at' => 'datetime',
            'maintenance_heartbeat_at' => 'datetime',
            'openwa_last_checked_at' => 'datetime',
            'openwa_last_ready_at' => 'datetime',
            'openwa_last_recovery_sync_at' => 'datetime',
        ];
    }

    public static function maintenanceStaleMinutes(): int
    {
        return max(1, (int) config('openwa.sync_maintenance_stale_minutes', 27));
    }

    public function isMaintenanceStale(): bool
    {
        if (! in_array($this->maintenance_status, ['queued', 'running', 'cancelling'], true)) {
            return false;
        }

        $referenceAt = $this->maintenance_status === 'queued'
            ? $this->maintenance_requested_at
            : ($this->maintenance_heartbeat_at ?? $this->maintenance_started_at);
        $minutes = $this->maintenance_run_id === null
            ? self::maintenanceStaleMinutes()
            : ($this->maintenance_status === 'queued'
                ? max(1, (int) config('openwa.sync_maintenance_queue_stale_minutes', 10))
                : max(1, (int) config('openwa.sync_maintenance_heartbeat_stale_minutes', 3)));

        return $referenceAt !== null
            && $referenceAt->lessThanOrEqualTo(now()->subMinutes($minutes));
    }

    public function markMaintenanceStaleIfNeeded(): bool
    {
        if (! $this->isMaintenanceStale()) {
            return false;
        }

        $finishedAt = now();
        DB::transaction(function () use ($finishedAt): void {
            $account = self::query()->whereKey($this->id)->lockForUpdate()->first();

            if ($account === null || ! $account->isMaintenanceStale()) {
                return;
            }

            $startedAt = $account->maintenance_started_at ?? $account->maintenance_requested_at;

            $account->forceFill([
                'maintenance_status' => 'failed',
                'maintenance_finished_at' => $finishedAt,
                'maintenance_duration_seconds' => $startedAt === null ? null : (int) round(max(0, $startedAt->diffInSeconds($finishedAt))),
                'maintenance_error' => self::STALE_MAINTENANCE_ERROR,
            ])->save();
        });

        $this->refresh();

        return $this->maintenance_status === 'failed';
    }

    public static function checkpoint(string $runId, string $phase): void
    {
        $account = self::query()->where('name', (string) config('openwa.session_name'))->first();

        if ($account?->maintenance_run_id !== $runId || $account->maintenance_status !== 'running') {
            throw new \RuntimeException('La sincronización fue cancelada o reemplazada.');
        }

        $account->forceFill([
            'maintenance_phase' => $phase,
            'maintenance_heartbeat_at' => now(),
        ])->save();
    }

    public function finishMaintenance(string $runId, string $status, ?string $error = null): void
    {
        DB::transaction(function () use ($runId, $status, $error): void {
            $account = self::query()->whereKey($this->id)->lockForUpdate()->first();

            if ($account === null || $account->maintenance_run_id !== $runId
                || ! in_array($account->maintenance_status, ['queued', 'running', 'cancelling'], true)) {
                return;
            }

            $finishedAt = now();
            $startedAt = $account->maintenance_started_at;
            $finalStatus = $account->maintenance_status === 'cancelling' ? 'cancelled' : $status;

            $account->forceFill([
                'maintenance_status' => $finalStatus,
                'maintenance_phase' => null,
                'maintenance_heartbeat_at' => $finishedAt,
                'maintenance_finished_at' => $finishedAt,
                'maintenance_duration_seconds' => $startedAt === null ? null : (int) round(max(0, $startedAt->diffInSeconds($finishedAt))),
                'maintenance_error' => $finalStatus === 'failed' ? mb_substr($error ?? 'La sincronización falló.', 0, 65000) : null,
            ])->save();
        });
    }

    /**
     * @return array<string, mixed>
     */
    public static function maintenanceSnapshot(): array
    {
        $account = self::query()->where('name', (string) config('openwa.session_name'))->first();

        $account?->markMaintenanceStaleIfNeeded();

        return [
            'run_id' => $account?->maintenance_run_id,
            'status' => $account?->maintenance_status,
            'phase' => $account?->maintenance_phase,
            'heartbeat_at' => $account?->maintenance_heartbeat_at?->toISOString(),
            'reason' => $account?->maintenance_reason,
            'requested_at' => $account?->maintenance_requested_at?->toISOString(),
            'started_at' => $account?->maintenance_started_at?->toISOString(),
            'finished_at' => $account?->maintenance_finished_at?->toISOString(),
            'duration_seconds' => $account?->maintenance_duration_seconds,
            'error' => $account?->maintenance_error,
            'recent_sync_window_hours' => (int) config('openwa.recent_sync_window_hours'),
            'retry_media_window_hours' => (int) config('openwa.retry_media_window_hours'),
            'retry_media_cooldown_hours' => (int) config('openwa.retry_media_cooldown_hours'),
            'retry_media_every_minutes' => 5,
            'sync_maintenance_stale_minutes' => self::maintenanceStaleMinutes(),
            'scheduler' => 'Programado todos los días a las 7:00 a. m.',
        ];
    }
}
