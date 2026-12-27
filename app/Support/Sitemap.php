<?php

namespace App\Support;

use App\Enums\MatchdayStatus;
use App\Enums\SeasonStatus;
use App\Models\Bot;
use App\Models\Competition;
use App\Models\LechPlayer;
use App\Models\Matchday;
use App\Models\News;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Mapa strony dla wyszukiwarek (sitemap.xml) i robots.txt: strony publiczne, opublikowane newsy, kluby graczy i boty,
 * zawodnicy Lecha, tabele nagród oraz wyniki każdych rozgrywek po każdej rozegranej kolejce (SEO 24.12.2026).
 * Panel, ustawienia, logowanie, strefa gracza (typowanie, wiadomości) i żądania Livewire są wyłączone z indeksowania.
 * Mapa w cache na godzinę.
 */
final class Sitemap
{
    public static function robots(): string
    {
        return implode("\n", [
            'User-agent: *',
            'Disallow: /panel',
            'Disallow: /dashboard',
            'Disallow: /settings',
            'Disallow: /livewire',
            'Disallow: /login',
            'Disallow: /register',
            'Disallow: /forgot-password',
            'Disallow: /reset-password',
            'Disallow: /user/',
            'Disallow: /email/',
            'Disallow: /tips',
            'Disallow: /my-stats',
            // Zaproszenie na sparing i strefa sparingów gracza; publiczna tabela sparingów (/sparingi/tabela) zostaje.
            'Disallow: /sparing/',
            'Disallow: /sparingi$',
            'Disallow: /wiadomosci',
            // Prywatne ligi znajomych i ich zaproszenia (25.12.2026).
            'Disallow: /ligi',
            'Disallow: /partner/',
            'Disallow: /payments/',
            'Disallow: /locale/',
            'Disallow: /offline',
            // Przekierowania banerów i partnerów (liczą kliknięcia, nie mają treści).
            'Disallow: /b/',
            'Disallow: /p/',
            // Grafiki dla Instagrama pod losową nazwą i stan wyników na żywo (pliki techniczne).
            'Disallow: /media/ig/',
            'Disallow: /live/',
            '',
            'Sitemap: '.route('sitemap'),
            '',
        ]);
    }

    public static function xml(): string
    {
        return Cache::remember('sitemap.xml', 3600, function () {
            $urls = [];
            foreach (['home' => 'daily', 'typer' => 'weekly', 'results' => 'daily', 'awards' => 'daily', 'hall-of-fame' => 'weekly', 'history' => 'weekly', 'pennant' => 'weekly', 'stars' => 'weekly',
                'howto' => 'monthly', 'rules' => 'monthly', 'faq' => 'monthly', 'support' => 'monthly', 'system' => 'daily'] as $route => $freq) {
                // Strona wyłączonego modułu (Modules::PAGES) zwraca 404, więc nie trafia do mapy.
                $module = array_search($route, Modules::PAGES, true);
                if ($module !== false && ! Modules::enabled($module)) {
                    continue;
                }
                $urls[] = [route($route), null, $freq];
            }
            // Historia każdych rozgrywek i nagrody ma własny adres (/history/{slug}); Ekstraklasa jest też pod samym /history.
            foreach (array_keys(CompetitionHistory::keys()) as $key) {
                $urls[] = [route('history', CompetitionHistory::slug($key)), null, 'weekly'];
            }
            // Rywale Lecha (25.12.2026): lista i strona każdego rywala z meczów gry, widżet dla stron kibiców.
            $urls[] = [route('rivals'), null, 'weekly'];
            foreach (RivalPages::all() as $rival) {
                $urls[] = [route('rivals', ['slug' => $rival['slug']]), null, $rival['next'] ? 'daily' : 'weekly'];
            }
            $urls[] = [route('widget'), null, 'monthly'];
            foreach (News::published()->latest('published_at')->limit(500)->get(['id', 'title', 'updated_at']) as $news) {
                $urls[] = [route('news.show', $news), $news->updated_at, 'monthly'];
            }
            // Kluby graczy i boty (SEO 24.12.2026): każdy klub z nazwą ma swoją stronę w wyszukiwarce. Konto bez nazwy klubu
            // pomijamy (profil pokazałby imię gracza i ma noindex).
            foreach (User::whereNotNull('team_name')->where('team_name', '!=', '')->whereHas('roles')->orderBy('id')->limit(5000)->get(['id', 'name', 'team_name', 'updated_at']) as $user) {
                $urls[] = [route('team.show', $user), $user->updated_at, 'weekly'];
            }
            $bots = SeasonTeam::whereNotNull('bot_id')->distinct()->pluck('bot_id');
            foreach (Bot::whereIn('id', $bots)->orderBy('id')->get(['id', 'name']) as $bot) {
                $urls[] = [route('bot.show', $bot), null, 'weekly'];
            }
            // Zawodnicy Lecha: „Gdzie gra najlepiej?” (/stars/77-luis-palma).
            foreach (LechPlayer::orderBy('id')->limit(1000)->get(['id', 'name']) as $player) {
                $urls[] = [PlayerGraphics::url($player->id, $player->name), null, 'weekly'];
            }
            // Nagrody indywidualne: każda tabela pod własnym adresem (/nagrody/golden-boot).
            if (Modules::enabled(Modules::AWARDS)) {
                // MVP to domyślna tabela pod samym /nagrody (już w mapie), więc bez drugiego adresu.
                foreach (array_diff([...AwardRace::keys(), 'scorers'], ['mvp']) as $award) {
                    $urls[] = [route('awards', str_replace('_', '-', $award)), null, 'daily'];
                }
            }
            if (Friendlies::on()) {
                $urls[] = [route('friendlies.table'), null, 'daily'];
            }
            // Wyniki: każde rozgrywki każdego sezonu i każda rozegrana kolejka. Tytuł i opis strony kolejki mają mecz
            // Lecha z rywalem i wynikiem, więc te adresy niosą nazwy rywali do wyszukiwarki.
            foreach (Season::whereIn('status', [SeasonStatus::Active->value, SeasonStatus::Finished->value])->orderBy('number')->get(['id', 'number']) as $season) {
                $played = Matchday::where('season_id', $season->id)->where('status', MatchdayStatus::Played->value)->orderBy('number')->get(['number', 'updated_at']);
                foreach (Competition::where('season_id', $season->id)->orderBy('id')->get() as $competition) {
                    $base = ['season_slug' => 'sezon-'.$season->number, 'competition_slug' => $competition->slug()];
                    $urls[] = [route('results', $base), null, 'daily'];
                    foreach ($played as $matchday) {
                        $urls[] = [route('results', $base + ['round_slug' => 'kolejka-'.$matchday->number]), $matchday->updated_at, 'weekly'];
                    }
                }
            }

            $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
            foreach ($urls as [$loc, $modified, $freq]) {
                $xml .= '  <url><loc>'.e($loc).'</loc>'
                    .($modified ? '<lastmod>'.$modified->toAtomString().'</lastmod>' : '')
                    .'<changefreq>'.$freq.'</changefreq></url>'."\n";
            }

            return $xml.'</urlset>'."\n";
        });
    }
}
