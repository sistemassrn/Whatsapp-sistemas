<?php

namespace App\Console\Commands;

use App\Models\WhatsappAccount;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('whatsapp:check-sync-maintenance')]
#[Description('Mark interrupted WhatsApp maintenance runs as failed')]
class CheckWhatsappSyncMaintenance extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $account = WhatsappAccount::query()
            ->where('name', (string) config('openwa.session_name'))
            ->first();

        if ($account?->markMaintenanceStaleIfNeeded()) {
            $this->warn('La sincronización sin actividad se marcó como fallida.');
        }

        return self::SUCCESS;
    }
}
