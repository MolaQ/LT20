<?php

use App\Models\Matchday;
use App\Support\NewsCover;
use App\Support\NewsHtml;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Schemat newsa tytuł – lead – okładka – rozwinięcie (09.12.2026). Stare newsy przechodzą raz: lead z pierwszego
 * akapitu (krótki akapit znika z treści), obrazek z samego początku treści staje się okładką, a zapowiedzi
 * i podsumowania kolejek dostają okładkę rysowaną na serwerze zamiast dużej grafiki w treści.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('news', function (Blueprint $table) {
            $table->string('lead', 255)->nullable()->after('title');
            $table->string('cover')->nullable()->after('lead');
        });

        foreach (DB::table('news')->orderBy('id')->get(['id', 'kind', 'matchday_id', 'body']) as $row) {
            $split = NewsHtml::splitLead((string) $row->body);
            $cover = null;
            try {
                $matchday = $row->kind && $row->matchday_id ? Matchday::find($row->matchday_id) : null;
                $cover = $matchday instanceof Matchday ? NewsCover::forMatchday($matchday, (string) $row->kind) : null;
                if ($cover === null && $split['image'] !== null) {
                    $path = ltrim((string) parse_url($split['image'], PHP_URL_PATH), '/');
                    $cover = NewsCover::fromStored((string) preg_replace('#^storage/#', '', $path));
                }
            } catch (Throwable $e) {
                report($e);
            }

            // Obrazek z początku treści znika tylko wtedy, gdy jest okładka; inaczej treść zostaje jak była.
            $body = $split['body'];
            if ($cover === null && $split['image'] !== null) {
                $body = trim('<p><img src="'.e($split['image']).'" alt="" data-width="100" data-align="center"></p>'."\n".$body);
            }

            DB::table('news')->where('id', $row->id)->update(['lead' => $split['lead'] ?: null, 'cover' => $cover, 'body' => $body]);
        }
    }

    public function down(): void
    {
        Schema::table('news', function (Blueprint $table) {
            $table->dropColumn(['lead', 'cover']);
        });
    }
};
