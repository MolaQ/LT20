<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Kolejka bez relacji na żywo (admin nie będzie wpisywał zdarzeń w trakcie meczu): bez Studia, paska NA ŻYWO i tabel na żywo. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('matchdays', function (Blueprint $table) {
            $table->boolean('live_disabled')->default(false)->after('live_phase_times');
        });
    }

    public function down(): void
    {
        Schema::table('matchdays', function (Blueprint $table) {
            $table->dropColumn('live_disabled');
        });
    }
};
