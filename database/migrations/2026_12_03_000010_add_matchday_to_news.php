<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Zapowiedzi kolejek jako newsy (App\Support\MatchPreview, 03.12.2026): news wie, której kolejki dotyczy i jakiego jest rodzaju. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('news', function (Blueprint $table) {
            $table->foreignId('matchday_id')->nullable()->after('user_id')->constrained()->nullOnDelete();
            $table->string('kind', 20)->nullable()->after('matchday_id');
            $table->unique(['matchday_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::table('news', function (Blueprint $table) {
            $table->dropUnique(['matchday_id', 'kind']);
            $table->dropConstrainedForeignId('matchday_id');
            $table->dropColumn('kind');
        });
    }
};
