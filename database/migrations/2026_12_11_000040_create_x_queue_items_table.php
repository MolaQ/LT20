<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kolejka ręcznej publikacji na X (App\Support\XQueue, 11.12.2026): zestawy grafik „Po kolejce” i „Promocja”.
 * Grafika to strona z galerii (source, klucz z App\Support\SocialGallery) i tytuł grafiki (data-share-title).
 * Po publikacji grafika znika z kolejki i wraca według reguły (repeat): po następnej kolejce, po nowych typach,
 * raz na dobę przed meczem albo po 3 dniach na końcu kolejki.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('x_queue_items', function (Blueprint $table) {
            $table->id();
            $table->string('set', 16);
            $table->string('source', 64);
            $table->string('title', 191);
            $table->string('repeat', 16)->default('matchday');
            $table->unsignedInteger('position')->default(0);
            $table->timestamp('published_at')->nullable();
            $table->unsignedBigInteger('published_matchday_id')->nullable();
            $table->unsignedInteger('published_tips')->nullable();
            $table->timestamps();
            $table->unique(['set', 'source', 'title']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('x_queue_items');
    }
};
