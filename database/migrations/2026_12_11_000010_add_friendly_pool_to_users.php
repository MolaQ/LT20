<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pula sparingów (App\Support\FriendlyPairing, 11.12.2026): gracz w puli sam akceptuje każde wyzwanie na sparing
 * i w każdej kolejce od razu dostaje sparing z najlepszym automatem, który ma wolne miejsce.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('friendly_pool')->default(false)->after('crest_by_user_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('friendly_pool');
        });
    }
};
