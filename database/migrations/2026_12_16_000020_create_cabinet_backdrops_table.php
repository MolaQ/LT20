<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Grafiki gabloty (16.12.2026): zdjęcia w tle gabloty na profilu drużyny, wgrywane w panelu (Hall of Fame → Grafiki gabloty).
 * Kadrowanie (punkt ostrości), wysokość na telefonie i komputerze, przyciemnienie oraz opcjonalna wersja pionowa na telefon.
 * Jedna grafika może być ustawiona dla pustej gabloty (use_empty), jedna dla gabloty z trofeami (use_full).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cabinet_backdrops')) {
            return;
        }

        Schema::create('cabinet_backdrops', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('path');
            $table->string('mobile_path')->nullable();
            $table->unsignedTinyInteger('focus_x')->default(50);
            $table->unsignedTinyInteger('focus_y')->default(50);
            $table->unsignedSmallInteger('height_mobile')->default(240);
            $table->unsignedSmallInteger('height_desktop')->default(380);
            $table->unsignedTinyInteger('overlay')->default(35);
            $table->boolean('use_empty')->default(false);
            $table->boolean('use_full')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cabinet_backdrops');
    }
};
