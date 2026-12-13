<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Aktywne automaty do puli sparingów (13.12.2026): jak gracz, który kliknął „Dołącz do puli”. Nowe i włączane automaty
 * trafiają do puli same (App\Models\Automat::booted).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('automats') || ! Schema::hasColumn('users', 'friendly_pool')) {
            return;
        }

        DB::table('users')->whereIn('id', DB::table('automats')->where('active', true)->select('user_id'))->update(['friendly_pool' => true]);
    }

    public function down(): void
    {
        // Pula zostaje: automat można z niej wypisać w panelu automatów, wyłączając go.
    }
};
