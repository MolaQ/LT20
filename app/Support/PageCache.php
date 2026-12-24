<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Pamięć policzonych bloków stron (szybkość, 15.10.2026), np. „Ostatni mistrzowie” na stronie głównej
 * albo awanse i spadki po sezonie na /results, a od 23.12.2026 także tabele wszystkich rozgrywek (Standings::for). Wszystkie wpisy mają wspólną wersję: flush() podbija ją po
 * rozliczeniu kolejki, końcu sezonu, nagrodach HoF, utworzeniu i cofnięciu sezonu, zmianie składu rozgrywek, zmianie nazwy zespołu albo bota,
 * więc stare wpisy przestają być czytane (i same wygasają po TTL).
 */
class PageCache
{
    private const VERSION_KEY = 'page-cache:version';

    /** Domyślny czas życia wpisu w sekundach (zabezpieczenie, gdyby jakaś zmiana ominęła flush). */
    public const TTL = 600;

    /**
     * Wersja odczytana w tym żądaniu; strona czyta kilkadziesiąt wpisów, a wersja to jedno zapytanie (24.12.2026).
     *
     * @var array{v?: int}
     */
    private static array $memo = [];

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function remember(string $key, Closure $callback, int $ttl = self::TTL): mixed
    {
        return Cache::remember('page-cache:'.self::version().':'.$key, $ttl, $callback);
    }

    /** Unieważnia wszystkie wpisy, po zatwierdzeniu bieżącej transakcji (albo od razu, gdy jej nie ma). */
    public static function flush(): void
    {
        DB::afterCommit(function (): void {
            $next = (int) Cache::get(self::VERSION_KEY, 1) + 1;
            Cache::forever(self::VERSION_KEY, $next);
            self::$memo = ['v' => $next];
        });
    }

    private static function version(): int
    {
        return self::$memo['v'] ??= (int) Cache::get(self::VERSION_KEY, 1);
    }
}
