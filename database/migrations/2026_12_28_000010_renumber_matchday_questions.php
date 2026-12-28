<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Numeracja pytań kolejki (28.12.2026): po ręcznej zmianie zestawu pytania, które zostały na swoim miejscu,
 * zostawały z numerem 101, 102 … (Questions::setForMatchday). Każdy zestaw dostaje numery od 1 po kolei,
 * w dotychczasowej kolejności.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('matchday_questions')) {
            return;
        }

        $broken = DB::table('matchday_questions')->where('position', '>', 100)
            ->select('matchday_id', 'score_set')->distinct()->get();

        foreach ($broken as $group) {
            $inSet = fn () => DB::table('matchday_questions')
                ->where('matchday_id', $group->matchday_id)->where('score_set', $group->score_set);

            // Pozycja 101 to pierwotnie 1., 102 to 2. … (przesunięcie o 100 przed nowym ułożeniem zestawu).
            $rows = $inSet()->get(['id', 'position'])
                ->sortBy(fn ($row) => [$row->position > 100 ? $row->position - 100 : $row->position, $row->position])
                ->values();

            DB::transaction(function () use ($inSet, $rows) {
                $inSet()->update(['position' => DB::raw('position + 1000')]);
                foreach ($rows as $index => $row) {
                    DB::table('matchday_questions')->where('id', $row->id)->update(['position' => $index + 1]);
                }
            });
        }
    }

    public function down(): void
    {
        // Naprawa danych, bez cofania.
    }
};
