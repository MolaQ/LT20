<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/** Zdjęcia w tle gabloty wycofane tego samego dnia (16.12.2026): gablota to same trofea na półprzezroczystych kafelkach. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('cabinet_backdrops');
    }

    public function down(): void
    {
        // Bez odtwarzania: tabela nie jest już używana.
    }
};
