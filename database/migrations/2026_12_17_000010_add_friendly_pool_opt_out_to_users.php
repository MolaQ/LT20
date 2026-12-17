<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wypisanie z puli sparingów (17.12.2026): nowi gracze i wszyscy na start nowego sezonu trafiają do puli,
 * oprócz tych, którzy sami się z niej wypisali.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('friendly_pool_opt_out')->default(false)->after('friendly_pool');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('friendly_pool_opt_out');
        });
    }
};
