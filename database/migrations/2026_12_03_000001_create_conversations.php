<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Wiadomości wewnętrzne gracz ↔ administrator (02.12.2026), zamiast Biura skarg i wniosków. Wątek ma temat
 * (zwykła sprawa, odwołanie od bana, od statusu Inactive) i wiadomości obu stron. Stare sprawy z biura
 * (poza wnioskami o nazwy botów; głosowanie nad nazwami usunięte) przechodzą do wątków; stare tabele zostają jako archiwum.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            // Gracz, który pisze z administratorem.
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // other | ban_appeal | inactive_appeal (Conversation::TOPICS).
            $table->string('topic', 20)->default('other');
            $table->string('subject', 120);
            // Ostatnia wiadomość (sortowanie listy) i ostatnia wiadomość przeczytana przez każdą stronę (id, nie czas:
            // odpowiedź w tej samej sekundzie co odczyt też musi być nowa).
            $table->timestamp('last_message_at')->nullable()->index();
            $table->unsignedBigInteger('user_read_id')->nullable();
            $table->unsignedBigInteger('admin_read_id')->nullable();
            // Zamknięty wątek: gracz nie odpisze, admin może go otworzyć.
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'last_message_at']);
        });

        Schema::create('conversation_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            // Wiadomość od administratora (także automatyczna, np. po zdjęciu bana).
            $table->boolean('from_admin')->default(false);
            $table->text('body');
            $table->timestamps();
        });

        // Stare sprawy z biura: treść jako pierwsza wiadomość, odpowiedź admina jako druga.
        if (! Schema::hasTable('office_requests')) {
            return;
        }

        $labels = ['ban_appeal' => 'Odwołanie od bana', 'inactive_appeal' => 'Odwołanie od statusu Inactive', 'other' => 'Sprawa z biura skarg i wniosków'];

        DB::table('office_requests')->where('type', '!=', 'bot_rename')->orderBy('id')->each(function (object $row) use ($labels): void {
            $open = in_array($row->status, ['voting', 'pending'], true);
            $last = $row->reviewed_at ?? $row->created_at;

            $id = DB::table('conversations')->insertGetId([
                'user_id' => $row->user_id,
                'topic' => array_key_exists($row->type, $labels) ? $row->type : 'other',
                'subject' => $labels[$row->type] ?? $labels['other'],
                'last_message_at' => $last,
                'closed_at' => $open ? null : $last,
                'created_at' => $row->created_at,
                'updated_at' => $last,
            ]);

            $first = DB::table('conversation_messages')->insertGetId([
                'conversation_id' => $id, 'author_id' => $row->user_id, 'from_admin' => false,
                'body' => $row->body, 'created_at' => $row->created_at, 'updated_at' => $row->created_at,
            ]);

            $reply = $row->admin_reply ? DB::table('conversation_messages')->insertGetId([
                'conversation_id' => $id, 'author_id' => $row->reviewed_by, 'from_admin' => true,
                'body' => $row->admin_reply, 'created_at' => $last, 'updated_at' => $last,
            ]) : null;

            // Gracz nie widział jeszcze odpowiedzi admina; admin przeczytał sprawy już rozpatrzone.
            DB::table('conversations')->where('id', $id)->update([
                'user_read_id' => $first,
                'admin_read_id' => $open ? null : ($reply ?? $first),
            ]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_messages');
        Schema::dropIfExists('conversations');
    }
};
