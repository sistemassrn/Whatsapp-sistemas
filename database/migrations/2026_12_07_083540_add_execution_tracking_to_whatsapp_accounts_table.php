<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('whatsapp_accounts', function (Blueprint $table) {
            $table->string('maintenance_run_id', 36)->nullable();
            $table->string('maintenance_phase')->nullable();
            $table->timestamp('maintenance_heartbeat_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('whatsapp_accounts', function (Blueprint $table) {
            $table->dropColumn([
                'maintenance_run_id',
                'maintenance_phase',
                'maintenance_heartbeat_at',
            ]);
        });
    }
};
