<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Trofeum zastępcze (16.12.2026): przedmiot z panelu (Sezon → Grafiki gabloty), który stoi w gablocie drużyny bez trofeów,
 * np. pusta puszka „Zero tituli”. Znika, gdy drużyna zdobędzie pierwsze prawdziwe trofeum. Jeden wiersz.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cabinet_placeholders')) {
            return;
        }

        Schema::create('cabinet_placeholders', function (Blueprint $table) {
            $table->id();
            $table->string('path')->nullable();
            $table->string('label', 60)->default('Zero tituli');
            $table->string('note', 60)->default('od zawsze');
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cabinet_placeholders');
    }
};
