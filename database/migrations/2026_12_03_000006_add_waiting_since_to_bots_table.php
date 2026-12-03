<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kolejka oczekujących botów (rotacja z ostatniego poziomu Ligi podwórkowej, 3.12.2026): od kiedy bot pauzuje.
 * Wchodzi ten, który czeka najdłużej. Boty, które już pauzują, dostają wspólną datę (dalej decyduje sort_order).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bots', function (Blueprint $table) {
            $table->timestamp('waiting_since')->nullable()->after('is_active');
        });

        DB::table('bots')->where('is_active', false)->update(['waiting_since' => now()]);
    }

    public function down(): void
    {
        Schema::table('bots', function (Blueprint $table) {
            $table->dropColumn('waiting_since');
        });
    }
};
