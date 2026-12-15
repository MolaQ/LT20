<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Kampania przed sezonem (App\Support\SeasonLaunch, 15.12.2026): kiedy wysłano mail „nowy sezon startuje” (raz na sezon). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('seasons', 'invite_mail_at')) {
            Schema::table('seasons', function (Blueprint $table) {
                $table->timestamp('invite_mail_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('seasons', 'invite_mail_at')) {
            Schema::table('seasons', function (Blueprint $table) {
                $table->dropColumn('invite_mail_at');
            });
        }
    }
};
