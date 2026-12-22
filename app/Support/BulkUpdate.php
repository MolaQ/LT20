<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Zapis wielu wierszy jednym zapytaniem (szybkość przeliczenia kolejki, 22.12.2026): zamiast osobnego UPDATE dla
 * każdego wiersza jedno UPDATE … SET kolumna = CASE id WHEN … THEN … END na paczkę wierszy. Działa tak samo w MySQL,
 * MariaDB i SQLite. Wiersz bez danej kolumny zostawia jej wartość bez zmian (ELSE kolumna).
 * Omija modele (bez zdarzeń Eloquent i bez rzutowań), więc nadaje się tylko do tabel bez obserwatorów.
 */
final class BulkUpdate
{
    /** Ile wierszy na jedno zapytanie (MySQL do 65 535 parametrów, SQLite od 3.32 do 32 766). */
    public const CHUNK = 500;

    /**
     * @param  array<int, array<string, mixed>>  $rows  id => [kolumna => wartość]
     * @return int liczba zapytań
     */
    public static function byId(string $table, array $rows, bool $touch = true): int
    {
        if ($rows === []) {
            return 0;
        }

        $grammar = DB::connection()->getQueryGrammar();
        $now = now();
        $queries = 0;

        foreach (array_chunk($rows, self::chunkSize($rows), true) as $part) {
            if ($touch) {
                $part = array_map(fn (array $values) => $values + ['updated_at' => $now], $part);
            }

            $columns = array_keys(array_merge(...array_values($part)));
            $sets = [];
            $bindings = [];

            foreach ($columns as $column) {
                $wrapped = $grammar->wrap($column);
                $cases = '';
                foreach ($part as $id => $values) {
                    if (array_key_exists($column, $values)) {
                        $cases .= ' WHEN ? THEN ?';
                        $bindings[] = (int) $id;
                        $bindings[] = $values[$column];
                    }
                }
                $sets[] = $wrapped.' = CASE '.$grammar->wrap('id').$cases.' ELSE '.$wrapped.' END';
            }

            $ids = array_map('intval', array_keys($part));

            DB::update(
                'UPDATE '.$grammar->wrapTable($table).' SET '.implode(', ', $sets)
                    .' WHERE '.$grammar->wrap('id').' IN ('.implode(', ', array_fill(0, count($ids), '?')).')',
                [...$bindings, ...$ids],
            );
            $queries++;
        }

        return $queries;
    }

    /**
     * Paczka tak duża, żeby parametry zapytania zmieściły się z zapasem także w SQLite (do ok. 30 000).
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return int<1, max>
     */
    private static function chunkSize(array $rows): int
    {
        $columns = count(array_merge(...array_values($rows))) + 1; // + updated_at

        return max(1, min(self::CHUNK, intdiv(30000, $columns * 2 + 1)));
    }
}
