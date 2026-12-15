<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Threads (App\Support\Threads, 15.12.2026): token ważny 60 dni, odświeżany co tydzień, więc zapamiętujemy jego koniec. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('social_accounts', 'token_expires_at')) {
            Schema::table('social_accounts', function (Blueprint $table) {
                $table->timestamp('token_expires_at')->nullable()->after('token');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('social_accounts', 'token_expires_at')) {
            Schema::table('social_accounts', function (Blueprint $table) {
                $table->dropColumn('token_expires_at');
            });
        }
    }
};
