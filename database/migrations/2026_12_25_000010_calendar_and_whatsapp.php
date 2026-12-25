<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kolejki w kalendarzu telefonu i kanał WhatsApp (25.12.2026):
 *  - users.calendar_token: osobisty link do subskrypcji kalendarza (App\Support\MatchdayCalendar),
 *  - users.calendar_prefs: przypomnienie (minuty przed gwizdkiem), znacznik „wytypowane” i rozgrywki w opisie,
 *  - matchdays.whatsapp: kiedy wpis na kanał WhatsApp został udostępniony albo pominięty i kiedy admin dostał push
 *    (App\Support\WhatsAppQueue).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('calendar_token', 40)->nullable()->unique();
            $table->json('calendar_prefs')->nullable();
        });
        Schema::table('matchdays', function (Blueprint $table) {
            $table->json('whatsapp')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['calendar_token']);
            $table->dropColumn(['calendar_token', 'calendar_prefs']);
        });
        Schema::table('matchdays', function (Blueprint $table) {
            $table->dropColumn('whatsapp');
        });
    }
};
