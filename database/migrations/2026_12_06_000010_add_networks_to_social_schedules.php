<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Wpis z kolejki publikacji tylko na wybranych sieciach (facebook, instagram); null = jak dotąd, wszędzie. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_schedules', function (Blueprint $table) {
            $table->json('networks')->nullable()->after('link');
        });
    }

    public function down(): void
    {
        Schema::table('social_schedules', function (Blueprint $table) {
            $table->dropColumn('networks');
        });
    }
};
