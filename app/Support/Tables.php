<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Czy tabela (albo kolumna) już istnieje, bez pytania bazy o schemat przy każdym wejściu (szybkość, 28.12.2026).
 * Schema::hasTable na MySQL to zapytanie do information_schema, a strona robiła ich 4-6 (zabezpieczenia „przed migracją”).
 * Pamiętamy tylko istniejące tabele: brakującą sprawdzamy na żywo, a gdy się pojawi (po migracji), odświeżamy listę.
 * Tabele nie znikają w trakcie gry, a wdrożenie i tak czyści pamięć (optimize:clear).
 */
final class Tables
{
    private const CACHE = 'schema:tables';

    private const COLUMNS = 'schema:columns:';

    public static function has(string $table): bool
    {
        if (in_array($table, self::listing(), true)) {
            return true;
        }

        if (! Schema::hasTable($table)) {
            return false;
        }

        // Nowa tabela (świeża migracja): następne wejście wczyta pełną listę.
        self::forget(self::CACHE);

        return true;
    }

    public static function hasColumn(string $table, string $column): bool
    {
        $column = strtolower($column);

        if (in_array($column, self::columns($table), true)) {
            return true;
        }

        if (! Schema::hasColumn($table, $column)) {
            return false;
        }

        self::forget(self::COLUMNS.$table);

        return true;
    }

    /**
     * Istniejące tabele, raz na żądanie. Bez działającej pamięci (np. tabela cache przed pierwszą migracją)
     * pusta lista, czyli sprawdzanie na żywo jak dotąd.
     *
     * @return list<string>
     */
    private static function listing(): array
    {
        return once(function (): array {
            try {
                return Cache::rememberForever(self::CACHE, fn (): array => array_values(Schema::getTableListing(schemaQualified: false)));
            } catch (Throwable) {
                return [];
            }
        });
    }

    /** @return list<string> kolumny tabeli małymi literami */
    private static function columns(string $table): array
    {
        return once(function () use ($table): array {
            try {
                return Cache::rememberForever(self::COLUMNS.$table, fn (): array => array_values(array_map(strtolower(...), Schema::getColumnListing($table))));
            } catch (Throwable) {
                return [];
            }
        });
    }

    private static function forget(string $key): void
    {
        try {
            Cache::forget($key);
        } catch (Throwable) {
            // Bez pamięci nie ma czego odświeżać.
        }
    }
}
