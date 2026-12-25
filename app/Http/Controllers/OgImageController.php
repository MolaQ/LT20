<?php

namespace App\Http\Controllers;

use App\Models\Bot;
use App\Models\Competition;
use App\Models\Matchday;
use App\Models\News;
use App\Models\Season;
use App\Models\User;
use App\Support\CrestRaster;
use App\Support\Crests;
use App\Support\Graphic;
use App\Support\Modules;
use App\Support\OgImage;
use App\Support\PremiumStats;
use App\Support\RivalPages;
use App\Support\Seo;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Obrazki rysowane na serwerze (App\Support\OgImage): podgląd linków do tabeli i profilu drużyny (og:image)
 * oraz grafika przed meczem do pobrania z panelu. Gotowe pliki leżą chwilę w storage/app/og, żeby robot
 * Facebooka i kolejne udostępnienia nie rysowały ich od nowa. Serwer bez GD oddaje obrazek domyślny.
 */
class OgImageController extends Controller
{
    /** Ważność gotowego pliku w sekundach. */
    private const TTL = 1800;

    public function table(Competition $competition, int $round): Response|RedirectResponse
    {
        return $this->png('table-'.$competition->id.'-'.max(1, $round), fn () => OgImage::table($competition, $round));
    }

    public function team(User $user): Response|RedirectResponse
    {
        return $this->png('team-'.$user->id, fn () => OgImage::team($user));
    }

    /** Podgląd linku do profilu bota (SEO 24.12.2026). */
    public function bot(Bot $bot): Response|RedirectResponse
    {
        return $this->png('bot-'.$bot->id, fn () => OgImage::bot($bot));
    }

    /**
     * Mecz Lecha w kolejce jako podgląd linku (SEO 24.12.2026): strona główna i wyniki kolejki pokazują rywala
     * (okładka zapowiedzi z datą albo podsumowania z wynikiem, OgImage::newsCover). Kolejka w szkicu albo bez
     * rywala nie ma obrazka (404), żeby nie zdradzić planu przed publikacją. Nazwa pliku w pamięci zawiera
     * skrót danych meczu, więc zmiana daty, rywala albo wynik od razu dają nowy obrazek.
     */
    public function match(Matchday $matchday): Response|RedirectResponse
    {
        abort_unless($matchday->season_id && $matchday->isReady(), 404);
        $recap = $matchday->lech_goals !== null && $matchday->opponent_goals !== null;
        $hash = substr(md5(implode('|', [$matchday->opponent, (int) $matchday->is_home, $matchday->competition, $matchday->kickoff_at?->getTimestamp(), $matchday->lech_goals, $matchday->opponent_goals])), 0, 8);

        return $this->png('match-'.$matchday->id.'-'.$hash, fn () => OgImage::newsCover($matchday, $recap ? News::RECAP : News::PREVIEW));
    }

    /**
     * Podgląd linku do strony rywala (25.12.2026): najbliższy mecz z tym rywalem z typami kibiców, a bez niego ostatni
     * rozegrany z wynikiem. Nazwa pliku zawiera liczbę typów, więc nowe typy dają nowy obrazek. Bez meczu: obrazek domyślny.
     */
    public function rival(string $slug): Response|RedirectResponse
    {
        $matches = RivalPages::matches($slug);
        $match = $matches->sortBy('kickoff_at')->first(fn (Matchday $m) => ! RivalPages::isPlayed($m) && $m->kickoff_at?->isFuture())
            ?? $matches->first(fn (Matchday $m) => RivalPages::isPlayed($m));
        if ($match === null) {
            return redirect(asset(Seo::defaultImage()));
        }
        $crowd = RivalPages::crowd($match);

        return $this->png('rival-'.$match->id.'-'.$crowd['count'].'-'.(int) RivalPages::isPlayed($match), fn () => OgImage::rival($match, $crowd));
    }

    /**
     * Typy kibiców na mecz jako post 1080×1350 do pobrania i udostępnienia (25.12.2026, OgImage::crowdPost). Kolejka
     * w szkicu albo bez rywala: 404. Nazwa pliku w pamięci zawiera liczbę typów i stan meczu, więc nowe typy dają nowy
     * obrazek. ?pobierz: nagłówek pobierania z czytelną nazwą pliku.
     */
    public function crowd(Matchday $matchday): Response|RedirectResponse
    {
        abort_unless(Modules::enabled(Modules::FAN_TIPS) && $matchday->season_id && $matchday->isReady() && filled($matchday->opponent), 404);
        $crowd = RivalPages::crowd($matchday);
        $key = 'crowd-'.$matchday->id.'-'.$crowd['count'].'-'.(int) $crowd['started'].'-'.(int) RivalPages::isPlayed($matchday);
        $response = $this->png($key, fn () => OgImage::crowdPost($matchday, $crowd));
        if (request()->has('pobierz') && ! $response instanceof RedirectResponse) {
            $response->headers->set('Content-Disposition', 'attachment; filename="'.Str::slug('typy-kibicow-lech-'.$matchday->opponent).'.png"');
        }

        return $response;
    }

    /**
     * Podsumowanie sezonu gracza jako obrazek (25.12.2026, OgImage::seasonCard): x (1200×630, też podgląd linku),
     * post (1080×1350) albo story (1080×1920). Te same liczby są publicznie na profilu klubu. Bez rozegranych kolejek: 404.
     * Nazwa pliku w pamięci zawiera punkty, kolejki i trofea, więc nowa kolejka daje nowy obrazek. ?pobierz: plik do zapisania.
     */
    public function season(User $user, Season $season, string $format): Response|RedirectResponse
    {
        abort_unless(Modules::enabled(Modules::SEASON_CARDS), 404);
        $format = in_array($format, ['x', 'post', 'story'], true) ? $format : 'x';
        $wrap = PremiumStats::wrap($user, $season);
        abort_unless($wrap !== null && $wrap['played'] > 0, 404);
        $key = 'season-'.$user->id.'-'.$season->id.'-'.$format.'-'.substr(md5((string) json_encode([$wrap['points'], $wrap['played'], $wrap['trophies'], $wrap['league'], $user->team_name])), 0, 10);
        $response = $this->png($key, fn () => OgImage::seasonCard($user, $season, $wrap, $format));
        if (request()->has('pobierz') && ! $response instanceof RedirectResponse) {
            $response->headers->set('Content-Disposition', 'attachment; filename="'.Str::slug('lechtyper-'.$season->title.'-'.$format).'.png"');
        }

        return $response;
    }

    /**
     * Herb drużyny jako kwadratowy PNG 192 × 192 (ikona powiadomień push, 09.12.2026). Nazwa pliku w pamięci zawiera
     * skrót herbu, więc zmiana herbu od razu daje nowy obrazek. Bez modułu herbów: logo gry.
     */
    public function crest(User $user): Response|RedirectResponse
    {
        $spec = Crests::enabled() ? Crests::of($user) : null;
        if ($spec === null) {
            return redirect(asset('images/lechtyper-logo.png'));
        }

        return $this->png('crest-'.$user->id.'-'.substr(md5((string) json_encode($spec)), 0, 8), function () use ($spec): string {
            $square = imagecreatetruecolor(192, 192);
            if ($square === false) {
                return '';
            }
            imagealphablending($square, false);
            imagesavealpha($square, true);
            imagefill($square, 0, 0, (int) imagecolorallocatealpha($square, 0, 0, 0, 127));
            imagealphablending($square, true);
            // Herb 150 × 180 na środku kwadratu.
            imagecopy($square, CrestRaster::render($spec, 150), 21, 6, 0, 0, 150, 180);
            ob_start();
            imagepng($square);

            return (string) ob_get_clean();
        });
    }

    /** Grafika „przed meczem” do pobrania (panel kolejek): post albo relacja. */
    public function matchday(Matchday $matchday, string $format): Response|RedirectResponse
    {
        $format = $format === 'story' ? 'story' : 'post';
        if (! Graphic::available()) {
            return redirect()->back()->with('error', __('The server cannot draw images (missing GD).'));
        }

        $name = Str::slug('lech-'.($matchday->opponent ?: 'kolejka-'.$matchday->number).'-'.($format === 'story' ? 'relacja' : 'post')).'.png';

        return response(OgImage::matchday($matchday, $format), 200, [
            'Content-Type' => 'image/png',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** @param  Closure(): string  $draw */
    private function png(string $key, Closure $draw): Response|RedirectResponse
    {
        if (! Graphic::available()) {
            return redirect(asset(Seo::defaultImage()));
        }

        $disk = Storage::disk('local');
        $path = 'og/'.$key.'.png';
        if (! $disk->exists($path) || $disk->lastModified($path) < now()->subSeconds(self::TTL)->getTimestamp()) {
            $disk->put($path, $draw());
        }

        return response((string) $disk->get($path), 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'public, max-age='.self::TTL,
        ]);
    }
}
