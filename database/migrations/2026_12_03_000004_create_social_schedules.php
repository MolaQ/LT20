<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Zaplanowane wpisy na Facebooku (App\Support\SocialSchedules, 02.12.2026): grafika z podglądu udostępniania
 * albo z pliku (zapisana od razu) albo tabela rozgrywek rysowana w chwili publikacji, z tekstem i terminem.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('source', 20);
            $table->foreignId('competition_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('image_path')->nullable();
            $table->text('message');
            $table->dateTime('publish_at')->index();
            $table->string('status', 20)->default('pending');
            $table->foreignId('social_post_id')->nullable()->constrained()->nullOnDelete();
            $table->string('error', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_schedules');
    }
};
