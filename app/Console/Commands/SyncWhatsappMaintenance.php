<?php

namespace App\Console\Commands;

use App\Models\WhatsappAccount;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('whatsapp:sync-maintenance {--run-id=}')]
#[Description('Run WhatsApp recent sync and media retry maintenance')]
class SyncWhatsappMaintenance extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $runId = $this->option('run-id');
        $runId = is_string($runId) && $runId !== '' ? $runId : null;
        $this->info('Iniciando mantenimiento de sincronización de WhatsApp.');
        $this->checkpoint($runId, 'Consultando chats recientes');

        $syncResult = $this->call('whatsapp:sync-recent', [
            '--limit-chats' => config('openwa.sync_recent.limit_chats'),
            '--limit-messages' => config('openwa.sync_recent.limit_messages'),
            '--run-id' => $runId,
        ]);

        if ($syncResult !== self::SUCCESS) {
            $this->error("whatsapp:sync-recent falló con código {$syncResult}.");
        } else {
            $this->info('Sincronización reciente completada. La multimedia omitida se recupera con retry-media.');
        }

        $this->checkpoint($runId, 'Recuperando archivos multimedia');

        $retryResult = $this->call('whatsapp:retry-media', [
            '--limit' => max(1, (int) config('openwa.sync_maintenance_media_limit', 10)),
            '--minutes' => config('openwa.retry_media.minutes'),
            '--fail-on-errors' => true,
            '--run-id' => $runId,
        ]);

        $this->checkpoint($runId, 'Finalizando sincronización');

        if ($retryResult !== self::SUCCESS) {
            $this->error("whatsapp:retry-media falló con código {$retryResult}.");
        }

        if ($syncResult !== self::SUCCESS || $retryResult !== self::SUCCESS) {
            return self::FAILURE;
        }

        $this->info('Mantenimiento de sincronización de WhatsApp completado.');

        return self::SUCCESS;
    }

    private function checkpoint(?string $runId, string $phase): void
    {
        if ($runId !== null) {
            WhatsappAccount::checkpoint($runId, $phase);
        }
    }
}
