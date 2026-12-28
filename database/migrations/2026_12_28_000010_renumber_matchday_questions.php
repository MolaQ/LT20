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

        // Zestaw ma najwyżej 5 pytań: każdy numer powyżej 5 to ślad błędu (101, 102 … albo po kilku zmianach 201, 202 …).
        $broken = DB::table('matchday_questions')->where('position', '>', 5)
            ->select('matchday_id', 'score_set')->distinct()->get();

        foreach ($broken as $group) {
            $inSet = fn () => DB::table('matchday_questions')
                ->where('matchday_id', $group->matchday_id)->where('score_set', $group->score_set);

            // Pozycja 101 (albo 201) to pierwotnie 1., 102 to 2. … (przesunięcie o 100 przed nowym ułożeniem zestawu).
            $rows = $inSet()->get(['id', 'position'])
                ->sortBy(fn ($row) => [(((int) $row->position - 1) % 100) + 1, (int) $row->position])
                ->values();

            // Kolumna position to TINYINT UNSIGNED (0-255): bez dodawania 1000. Najpierw każdy wiersz na wolny numer
            // spoza 1..liczba pytań (unikalny indeks matchday_id + score_set + position), potem numery od 1.
            $used = $rows->pluck('position')->map(fn ($p) => (int) $p)->all();
            $parking = array_values(array_diff(range(6, 255), $used));

            DB::transaction(function () use ($rows, $parking) {
                foreach ($rows as $index => $row) {
                    if ((int) $row->position <= $rows->count()) {
                        DB::table('matchday_questions')->where('id', $row->id)->update(['position' => $parking[$index]]);
                    }
                }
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
