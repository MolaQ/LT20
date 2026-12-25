<?php

namespace App\Support;

use App\Models\News;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Mapa strony dla wyszukiwarek (sitemap.xml) i robots.txt: strony publiczne, opublikowane newsy i kluby graczy.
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
            'Disallow: /sparing',
            'Disallow: /wiadomosci',
            'Disallow: /partner/',
            'Disallow: /payments/',
            'Disallow: /locale/',
            'Disallow: /offline',
            // Przekierowania banerów i partnerów (liczą kliknięcia, nie mają treści).
            'Disallow: /b/',
            'Disallow: /p/',
            '',
            'Sitemap: '.route('sitemap'),
            '',
        ]);
    }

    public static function xml(): string
    {
        return Cache::remember('sitemap.xml', 3600, function () {
            $urls = [];
            foreach (['home' => 'daily', 'typer' => 'weekly', 'results' => 'daily', 'awards' => 'daily', 'hall-of-fame' => 'weekly', 'history' => 'weekly', 'stars' => 'weekly',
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
            foreach (User::whereNotNull('team_name')->whereHas('roles')->orderBy('id')->limit(5000)->get(['id', 'updated_at']) as $user) {
                $urls[] = [route('team.show', $user), null, 'weekly'];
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
