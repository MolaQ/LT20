<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/**
 * Zapas dla plików wyników na żywo (App\Support\LiveFeed): gdy pliku nie ma w public/live (np. brak prawa zapisu),
 * ta sama treść z pamięci podręcznej. Zwykle serwer WWW podaje plik sam, bez PHP.
 */
class LiveFeedController extends Controller
{
    public function __invoke(string $path): JsonResponse
    {
        $data = Cache::get('live.feed.file.'.$path);
        if ($path === 'state.json' && ! is_array($data)) {
            $data = ['live' => false, 'v' => 'none', 'matchday' => null, 'competitions' => []];
        }
        abort_unless(is_array($data), 404);

        return response()->json($data, 200, ['Cache-Control' => 'no-cache'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
