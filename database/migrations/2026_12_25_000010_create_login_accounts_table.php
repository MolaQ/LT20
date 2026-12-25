<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Logowanie przez Google i X (25.12.2026, App\Support\SocialLogin): konto w serwisie połączone z kontem gracza.
 * Konto założone przez Google lub X nie ma hasła (password null), a gracz z X może grać bez e-maila (email null).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('login_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 20);
            $table->string('provider_id', 100);
            $table->string('nickname', 100)->nullable();
            $table->string('email')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_id']);
            $table->unique(['user_id', 'provider']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->nullable()->change();
            $table->string('password')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('login_accounts');
    }
};
