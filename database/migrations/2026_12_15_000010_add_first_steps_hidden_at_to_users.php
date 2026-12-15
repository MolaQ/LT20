<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lista „Pierwsze kroki” na stronie głównej (15.12.2026, pages::home.first-steps): kiedy gracz ją ukrył albo skończył.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'first_steps_hidden_at')) {
                $table->timestamp('first_steps_hidden_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'first_steps_hidden_at')) {
                $table->dropColumn('first_steps_hidden_at');
            }
        });
    }
};
