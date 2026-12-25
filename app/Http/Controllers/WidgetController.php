<?php

namespace App\Http\Controllers;

use App\Support\RivalPages;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Widżet dla stron kibiców (25.12.2026): mała strona do ramki (iframe) na stronie fanklubu albo forum. Pokazuje
 * najbliższy mecz Lecha z typami kibiców (App\Support\RivalPages::crowd) i przycisk do gry, a bez meczu ostatni wynik.
 * Własny lekki CSS w widoku (bez stylów i skryptów strony), dozwolony w ramce na każdej stronie (frame-ancestors *).
 * Linki otwierają grę w nowej karcie z utm_source=widzet (źródło wejść w statystykach, App\Support\Referrals).
 */
class WidgetController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $next = RivalPages::nextMatch();
        $last = $next ? null : RivalPages::lastMatch();
        $match = $next ?? $last;

        return response()->view('widget.frame', [
            'match' => $match,
            'upcoming' => $next !== null,
            'crowd' => $match ? RivalPages::crowd($match) : null,
            'dark' => $request->query('motyw') === 'ciemny',
        ])->withHeaders([
            'Content-Security-Policy' => 'frame-ancestors *',
            'Cache-Control' => 'public, max-age=300',
        ]);
    }
}
