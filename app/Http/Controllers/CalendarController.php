<?php

namespace App\Http\Controllers;

use App\Models\Matchday;
use App\Support\MatchdayCalendar;
use Symfony\Component\HttpFoundation\Response;

/**
 * Kolejki w kalendarzu telefonu (25.12.2026, App\Support\MatchdayCalendar): osobisty link do subskrypcji (bez logowania,
 * kalendarz pobiera go sam, więc dostęp daje token) i plik jednej kolejki z karty meczu na stronie głównej.
 */
class CalendarController extends Controller
{
    public function feed(string $token): Response
    {
        $user = MatchdayCalendar::userFor($token);
        abort_unless($user !== null, 404);
        // Kalendarz pobiera link bez ciasteczek: opis w języku gracza.
        app()->setLocale($user->locale ?: (string) config('app.locale'));

        return response(MatchdayCalendar::feed($user), 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'inline; filename="'.str(MatchdayCalendar::name())->slug().'.ics"',
            'Cache-Control' => 'private, max-age=900',
            'X-Robots-Tag' => 'noindex',
        ]);
    }

    public function matchday(Matchday $matchday): Response
    {
        abort_unless(MatchdayCalendar::addable($matchday), 404);

        // inline: iPhone od razu pokazuje okno „Dodaj do kalendarza”, Android i komputer otwierają plik w aplikacji kalendarza.
        return response(MatchdayCalendar::single($matchday), 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'inline; filename="'.MatchdayCalendar::filename($matchday).'"',
            'Cache-Control' => 'public, max-age=300',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
