<?php

namespace App\Support;

use App\Enums\League;
use App\Models\Bot;
use App\Models\Competition;
use App\Models\HallOfFameAward;
use App\Models\Matchday;
use App\Models\News;
use App\Models\Rival;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\TeamLike;
use App\Models\User;

/**
 * Obrazki rysowane na serwerze (kampania, 18.11.2026):
 * - podgląd linku do tabeli i do profilu drużyny (1200×630, og:image, App\Http\Controllers\OgImageController),
 * - grafika „przed meczem” z panelu kolejek (post 1080×1350 albo relacja 1080×1920).
 * Styl jak grafiki kampanii na Facebooku: granatowo-niebieski gradient (tabela w barwach rozgrywek), pasy, logo.
 */
final class OgImage
{
    public const WIDTH = 1200;

    public const HEIGHT = 630;

    private const NAVY = '#061331';

    private const BLUE = '#1d4ed8';

    private const GOLD = '#fbbf24';

    private const SKY = '#93c5fd';

    /** Tabela rozgrywek po kolejce: 10 pierwszych miejsc ze strefami awansu i spadku. */
    public static function table(Competition $competition, int $round): string
    {
        $key = CompetitionColors::keyOf($competition);
        $colors = CompetitionColors::for($key);
        $rows = Standings::for($competition, null, max(1, $round));
        $count = $rows->count();
        $name = $competition->name ?: $competition->type->label();

        $g = (new Graphic(self::WIDTH, self::HEIGHT))
            ->gradient($colors['bg1'], $colors['bg2'])
            ->stripes(760)
            ->glow(1100, 640, 360, '#ffffff', 0.18);
        $ink = $colors['ink'];

        // Lewa kolumna: marka, nazwa rozgrywek, sezon i kolejka.
        self::brand($g, 56, 52, $ink);
        $nameSize = $g->fitSize($name, 54, 'Black', 400, 30);
        $g->text(56, 250, $name, $nameSize, $ink, 'Black', maxWidth: 400);
        $g->text(56, 300, __('Table').' · '.($competition->season->title ?? ''), 26, $ink, 'SemiBold', opacity: 0.85, maxWidth: 400);
        $g->text(56, 342, __('After matchday :number', ['number' => max(1, $round)]), 26, $ink, 'SemiBold', opacity: 0.85);
        self::cta($g, 56, 470, 0.9);

        // Prawa kolumna: tabela.
        [$x, $y, $w] = [500, 46, 644];
        $rowH = 48;
        $shown = $rows->take(10)->values();
        $g->rect($x, $y, $w, 50 + max(1, $shown->count()) * $rowH + 8, 22, '#0b1020', 0.62);
        $cols = ['#' => [$x + 46, 'right'], __('Team') => [$x + 66, 'left'], __('M') => [$x + 432, 'center'], __('Goals') => [$x + 512, 'center'], __('Pts') => [$x + $w - 30, 'right']];
        foreach ($cols as $label => [$cx, $align]) {
            $g->text($cx, $y + 33, mb_strtoupper($label), 15, '#cbd5e1', 'Bold', $align);
        }
        foreach ($shown as $i => $row) {
            $top = $y + 50 + $i * $rowH;
            if ($i % 2 === 1) {
                $g->rect($x + 8, $top, $w - 16, $rowH, 10, '#ffffff', 0.05);
            }
            $zone = Standings::zone($competition, $i + 1, $count);
            $bar = match ($zone) {
                'up' => '#22c55e',
                'down' => '#ef4444',
                default => null,
            };
            if ($bar) {
                $g->rect($x + 10, $top + 9, 5, $rowH - 18, 2, $bar);
            }
            $base = $top + 32;
            $g->text($x + 46, $base, ($i + 1).'.', 22, '#94a3b8', 'SemiBold', 'right');
            // Herb drużyny przed nazwą (App\Support\Crests), gdy moduł herbów jest włączony.
            $crest = Crests::enabled() ? Crests::of($row['team']) : null;
            if ($crest !== null) {
                $g->crest($crest, $x + 62, $top + intdiv($rowH - 26, 2), 22);
            }
            $g->text($x + ($crest !== null ? 92 : 66), $base, (string) $row['team']->name, 22, '#ffffff', 'Bold', maxWidth: $crest !== null ? 294 : 320);
            $g->text($x + 432, $base, (string) $row['played'], 22, '#e2e8f0', 'SemiBold', 'center');
            $g->text($x + 512, $base, $row['for'].':'.$row['against'], 22, '#e2e8f0', 'SemiBold', 'center');
            $g->text($x + $w - 30, $base, (string) $row['points'], 24, self::GOLD, 'Black', 'right');
        }
        if ($shown->isEmpty()) {
            $g->text($x + intdiv($w, 2), $y + 90, __('The table appears after the first matchday.'), 20, '#cbd5e1', 'SemiBold', 'center');
        }

        return $g->png();
    }

    /** Profil drużyny: nazwa, sezony, punkty Hall of Fame, trofea i polubienia. */
    public static function team(User $user): string
    {
        $awards = HallOfFameAward::where('user_id', $user->id)->get(['points', 'trophy']);

        return self::profile(__('Team in #LechTYPER'), $user->team_name ?: $user->name, Crests::enabled() ? Crests::of($user) : null, [
            [__('Seasons'), (string) SeasonTeam::where('user_id', $user->id)->count()],
            [__('Hall of Fame points'), HallOfFame::format((float) $awards->sum('points'))],
            [__('Trophies'), (string) $awards->whereNotNull('trophy')->count()],
            [__('Likes'), (string) TeamLike::where('user_id', $user->id)->count()],
        ]);
    }

    /** Profil bota (podgląd linku, SEO 24.12.2026): nazwa, liga w obecnym sezonie, sezony, punkty Hall of Fame i trofea. */
    public static function bot(Bot $bot): string
    {
        $awards = HallOfFameAward::where('bot_id', $bot->id)->get(['points', 'trophy']);
        $season = Season::current();
        $entry = $season ? SeasonTeam::where('season_id', $season->id)->where('bot_id', $bot->id)->first(['position']) : null;

        return self::profile(__('Bot in #LechTYPER'), $bot->name, Crests::enabled() ? Crests::of($bot) : null, [
            [__('League'), $entry ? League::forPosition((int) $entry->position)->label() : '–'],
            [__('Seasons'), (string) SeasonTeam::where('bot_id', $bot->id)->count()],
            [__('Hall of Fame points'), HallOfFame::format((float) $awards->sum('points'))],
            [__('Trophies'), (string) $awards->whereNotNull('trophy')->count()],
        ]);
    }

    /**
     * Wspólny układ podglądu profilu: nadtytuł, duża nazwa, herb po prawej i cztery kafelki z liczbami (drugi złoty).
     *
     * @param  array<string, mixed>|null  $crest
     * @param  list<array{0: string, 1: string}>  $stats
     */
    private static function profile(string $eyebrow, string $name, ?array $crest, array $stats): string
    {
        $g = self::canvas(self::WIDTH, self::HEIGHT, 700);
        self::brand($g, 56, 52, '#ffffff');
        if ($crest !== null) {
            $g->crest($crest, 1004, 40, 140);
        }
        $g->text(56, 214, mb_strtoupper($eyebrow), 20, '#bfdbfe', 'Bold');
        $size = $g->fitSize($name, 76, 'Black', 1088, 36);
        $g->text(56, 214 + 22 + $size, $name, $size, '#ffffff', 'Black', maxWidth: 1088);

        $tileW = 254;
        foreach ($stats as $i => [$label, $value]) {
            $tx = 56 + $i * ($tileW + 24);
            $g->rect($tx, 392, $tileW, 132, 22, '#ffffff', 0.12);
            $valueSize = $g->fitSize($value, 46, 'Black', $tileW - 40, 24);
            $g->text($tx + 24, 462, $value, $valueSize, $i === 1 ? self::GOLD : '#ffffff', 'Black', maxWidth: $tileW - 40);
            $g->text($tx + 24, 500, $label, 18, '#dbeafe', 'SemiBold', maxWidth: $tileW - 40);
        }
        $g->text(1144, 592, ClubText::domain(), 22, '#bfdbfe', 'Bold', 'right');

        return $g->png();
    }

    /** Grafika przed meczem do posta (1080×1350) albo relacji (1080×1920). */
    public static function matchday(Matchday $matchday, string $format = 'post'): string
    {
        $story = $format === 'story';
        [$w, $h] = [1080, $story ? 1920 : 1350];
        $g = self::canvas($w, $h, 620);
        $lech = (string) config('club.name', 'Lech Poznań');
        $rival = (string) ($matchday->opponent ?: __('Rival'));
        $sides = $matchday->is_home ? [[$lech, Rival::LECH_COLORS], [$rival, Rival::colorsFor($rival)]] : [[$rival, Rival::colorsFor($rival)], [$lech, Rival::LECH_COLORS]];

        $top = $story ? 200 : 80;
        self::brand($g, 80, $top, '#ffffff', 92);

        // Rozgrywki i termin.
        $y = $top + ($story ? 330 : 230);
        $tag = mb_strtoupper($matchday->competitionLabel() ?? __('Next match'));
        $g->text(540, $y, $tag, 28, '#bfdbfe', 'Bold', 'center', 920);
        $when = $matchday->kickoff_at?->translatedFormat('l, d.m · H:i');
        if ($when) {
            $g->text(540, $y + 50, $when, 30, '#ffffff', 'SemiBold', 'center', 920);
        }

        // Drużyny jedna pod drugą z paskiem barw.
        $y += $story ? 190 : 180;
        foreach ($sides as $i => [$team, $colors]) {
            $size = $g->fitSize(mb_strtoupper($team), 92, 'Black', 920, 44);
            $g->text(540, $y, mb_strtoupper($team), $size, '#ffffff', 'Black', 'center');
            self::colorBar($g, 540, $y + 22, 180, $colors);
            if ($i === 0) {
                $g->text(540, $y + 110, 'vs', 44, self::SKY, 'Black', 'center');
                $y += 220;
            }
        }

        // Tablica „? : ?” i pytanie.
        $y += $story ? 120 : 60;
        foreach ([-130, 130] as $dx) {
            $g->rect(540 + $dx - 75, $y, 150, 200, 18, '#111827');
            $g->rect(540 + $dx - 75, $y + 99, 150, 3, 0, '#000000');
            $g->text(540 + $dx, $y + 148, '?', 130, '#ffffff', 'Black', 'center');
        }
        $g->ellipse(540, $y + 78, 11, 11, self::SKY)->ellipse(540, $y + 122, 11, 11, self::SKY);
        $y += 290;
        $g->text(540, $y, __('How do you tip it?'), 50, self::GOLD, 'Black', 'center');
        $g->text(540, $y + 52, __('Write your score in the comments and save it in the game.'), 26, '#dbeafe', 'SemiBold', 'center', 920);

        // Stopka: przycisk z adresem i hashtag.
        self::cta($g, 80, $h - ($story ? 330 : 190), 1.0);
        $g->text($w - 80, $h - ($story ? 260 : 120), '#LECHTYPER', 30, self::GOLD, 'Black', 'right');

        return $g->png();
    }

    /**
     * Okładka newsa o kolejce (09.12.2026, App\Support\NewsCover): 1200×630, czyli od razu podgląd linku. Na górze marka,
     * rodzaj („Zapowiedź” / „Podsumowanie”) z numerem kolejki i rozgrywkami, w środku drużyny z paskami barw, a między
     * nimi wynik (podsumowanie) albo „VS” z datą meczu (zapowiedź). Na dole przycisk lechtyper.pl i hashtag.
     */
    public static function newsCover(Matchday $matchday, string $kind): string
    {
        [$w, $h] = [self::WIDTH, self::HEIGHT];
        $g = self::canvas($w, $h, 760);
        $recap = $kind === News::RECAP && $matchday->lech_goals !== null && $matchday->opponent_goals !== null;
        $lech = (string) config('club.name', 'Lech Poznań');
        $rival = (string) ($matchday->opponent ?: __('Rival'));
        $sides = $matchday->is_home ? [[$lech, Rival::LECH_COLORS], [$rival, Rival::colorsFor($rival)]] : [[$rival, Rival::colorsFor($rival)], [$lech, Rival::LECH_COLORS]];

        self::brand($g, 56, 44, '#ffffff', 64);
        $eyebrow = mb_strtoupper($recap ? __('Summary of matchday :number', ['number' => $matchday->number]) : __('Preview of matchday :number', ['number' => $matchday->number]));
        $g->text($w - 56, 86, $eyebrow, 26, self::GOLD, 'Black', 'right');
        if ($label = $matchday->competitionLabel()) {
            $g->text($w - 56, 120, mb_strtoupper($label), 20, '#bfdbfe', 'Bold', 'right', 560);
        }

        // Drużyny po bokach, w środku wynik albo VS.
        $y = 330;
        foreach ($sides as $i => [$team, $colors]) {
            $name = mb_strtoupper($team);
            $size = $g->fitSize($name, 64, 'Black', 400, 30);
            $cx = $i === 0 ? 300 : 900;
            $g->text($cx, $y, $name, $size, '#ffffff', 'Black', 'center');
            self::colorBar($g, $cx, $y + 26, 160, $colors);
        }
        if ($recap) {
            $home = $matchday->is_home ? (int) $matchday->lech_goals : (int) $matchday->opponent_goals;
            $away = $matchday->is_home ? (int) $matchday->opponent_goals : (int) $matchday->lech_goals;
            $g->rect(600 - 110, $y - 92, 220, 128, 22, '#0b1020', 0.75);
            $g->text(600, $y + 8, $home.':'.$away, 96, '#ffffff', 'Black', 'center');
        } else {
            $g->ellipse(600, $y - 24, 54, 54, '#0b1020', 0.75);
            $g->text(600, $y - 6, 'VS', 44, self::SKY, 'Black', 'center');
            if ($when = $matchday->kickoff_at?->translatedFormat('l, d.m · H:i')) {
                $g->text(600, $y + 110, $when, 30, '#ffffff', 'SemiBold', 'center', 900);
            }
        }

        self::cta($g, 56, $h - 140, 0.8);
        $g->text($w - 56, $h - 70, '#LECHTYPER', 30, self::GOLD, 'Black', 'right');

        return $g->png();
    }

    /**
     * Podgląd linku do strony rywala (25.12.2026, App\Support\RivalPages): mecz z tym rywalem (najbliższy albo ostatni)
     * z drużynami po bokach, a pod nimi typy kibiców: udział typów na wygraną klubu, remis i wygraną rywala z paskiem.
     *
     * @param  array{count: int, lech: ?int, draw: ?int, opponent: ?int, popular: ?string, popular_count: int, exact: ?int, started: bool, scores: array<string, int>}  $crowd
     */
    public static function rival(Matchday $matchday, array $crowd): string
    {
        $club = (string) config('club.short_name', 'Lech');
        $lech = (string) config('club.name', 'Lech Poznań');
        $rival = (string) ($matchday->opponent ?: __('Rival'));
        $rivalColors = Rival::colorsFor($rival);
        $sides = $matchday->is_home ? [[$lech, Rival::LECH_COLORS], [$rival, $rivalColors]] : [[$rival, $rivalColors], [$lech, Rival::LECH_COLORS]];
        $played = RivalPages::isPlayed($matchday);
        $score = $played ? $matchday->orderScore($matchday->lech_goals, $matchday->opponent_goals) : null;
        $rivalBar = $rivalColors[0] ?? '#94a3b8';
        if (in_array(strtolower($rivalBar), ['#ffffff', '#fff'], true)) {
            $rivalBar = $rivalColors[1] ?? '#cbd5e1';
        }
        $parts = [[$club, $crowd['lech'], Rival::LECH_COLORS[0]], [__('Drawn result'), $crowd['draw'], '#cbd5e1'], [$rival, $crowd['opponent'], $rivalBar]];
        // Procenty w kolejności drużyn na karcie (gospodarz z lewej).
        if (! $matchday->is_home) {
            $parts = array_reverse($parts);
        }

        return self::crowdCard(
            $sides,
            mb_strtoupper(__('How the fans tip')),
            $played ? $matchday->kickoff_at?->translatedFormat('j F Y') : $matchday->kickoff_at?->translatedFormat('l, d.m · H:i'),
            $score,
            $crowd['lech'] === null ? [] : $parts,
            trans_choice(':count tip|:count tips', $crowd['count'], ['count' => $crowd['count']]),
        );
    }

    /**
     * Typy kibiców jako post 1080×1350 (25.12.2026, X, Instagram, WhatsApp): drużyny jedna pod drugą z paskami barw,
     * trzy procenty z paskiem w kolejności meczu i liczba typów. Najczęstszy wynik tylko po pierwszym gwizdku
     * (grafika krąży publicznie, a przed meczem wynik widzą tylko gracze z oddanym typem), po meczu wynik meczu.
     *
     * @param  array{count: int, lech: ?int, draw: ?int, opponent: ?int, popular: ?string, popular_count: int, exact: ?int, started: bool, scores: array<string, int>}  $crowd
     */
    public static function crowdPost(Matchday $matchday, array $crowd): string
    {
        [$w, $h] = [1080, 1350];
        $g = self::canvas($w, $h, 620);
        $club = (string) config('club.short_name', 'Lech');
        $lech = (string) config('club.name', 'Lech Poznań');
        $rival = (string) ($matchday->opponent ?: __('Rival'));
        $rivalColors = Rival::colorsFor($rival);
        $sides = $matchday->is_home ? [[$lech, Rival::LECH_COLORS], [$rival, $rivalColors]] : [[$rival, $rivalColors], [$lech, Rival::LECH_COLORS]];
        $played = RivalPages::isPlayed($matchday);

        self::brand($g, 80, 80, '#ffffff', 92);
        $y = 290;
        $g->text(540, $y, mb_strtoupper(__('How the fans tip')), 34, self::GOLD, 'Black', 'center');
        $when = $matchday->kickoff_at?->translatedFormat('l, d.m · H:i');
        $tag = trim(($matchday->competitionLabel() ? $matchday->competitionLabel().' · ' : '').($when ?? ''), ' ·');
        if ($tag !== '') {
            $g->text(540, $y + 48, $tag, 28, '#bfdbfe', 'SemiBold', 'center', 920);
        }

        // Drużyny jedna pod drugą, między nimi wynik meczu albo „vs”.
        $y += 180;
        foreach ($sides as $i => [$team, $colors]) {
            $size = $g->fitSize(mb_strtoupper($team), 80, 'Black', 920, 40);
            $g->text(540, $y, mb_strtoupper($team), $size, '#ffffff', 'Black', 'center');
            self::colorBar($g, 540, $y + 20, 180, $colors);
            if ($i === 0) {
                if ($played) {
                    $g->rect(540 - 95, $y + 56, 190, 92, 20, '#0b1020', 0.75);
                    $g->text(540, $y + 128, $matchday->orderScore($matchday->lech_goals, $matchday->opponent_goals), 64, '#ffffff', 'Black', 'center');
                } else {
                    $g->text(540, $y + 118, 'vs', 44, self::SKY, 'Black', 'center');
                }
                $y += 220;
            }
        }

        // Procenty i pasek (gospodarz z lewej).
        $y += 120;
        $rivalBar = $rivalColors[0] ?? '#94a3b8';
        if (in_array(strtolower($rivalBar), ['#ffffff', '#fff'], true)) {
            $rivalBar = $rivalColors[1] ?? '#cbd5e1';
        }
        $parts = [[$club, $crowd['lech'], Rival::LECH_COLORS[0]], [__('Drawn result'), $crowd['draw'], '#cbd5e1'], [$rival, $crowd['opponent'], $rivalBar]];
        if (! $matchday->is_home) {
            $parts = array_reverse($parts);
        }
        if ($crowd['lech'] === null) {
            $g->text(540, $y + 40, __('Make your tip and be among the first!'), 40, '#ffffff', 'Black', 'center', 920);
        } else {
            foreach ($parts as $i => [$label, $percent]) {
                $cx = [220, 540, 860][$i];
                $g->text($cx, $y, ((int) $percent).'%', 76, '#ffffff', 'Black', 'center');
                $g->text($cx, $y + 42, mb_strtoupper($label), 22, '#bfdbfe', 'Bold', 'center', 300);
            }
            $x = 90;
            $barY = $y + 76;
            $g->rect(86, $barY - 4, 908, 32, 16, '#ffffff', 0.25);
            foreach ($parts as $i => [, $percent, $color]) {
                $width = $i === count($parts) - 1 ? 990 - $x : (int) round(900 * ((int) $percent) / 100);
                if ($width > 0) {
                    $g->rect($x, $barY, $width, 24, 0, $color);
                }
                $x += $width;
            }
            if ($crowd['popular'] !== null) {
                $y += 170;
                $g->text(540, $y, mb_strtoupper(__('most common score')), 24, '#bfdbfe', 'Bold', 'center');
                $g->text(540, $y + 84, $crowd['popular'], 84, self::GOLD, 'Black', 'center');
            }
        }
        $g->text(540, $h - 250, trans_choice(':count tip|:count tips', $crowd['count'], ['count' => $crowd['count']]), 26, '#dbeafe', 'SemiBold', 'center', 900);

        self::cta($g, 80, $h - 190, 1.0);
        $g->text($w - 80, $h - 120, '#LECHTYPER', 30, self::GOLD, 'Black', 'right');

        return $g->png();
    }

    /**
     * Podsumowanie sezonu gracza (25.12.2026, „Twój sezon”): poziomo na X i do podglądu linku (1200×630), post 4:5
     * (1080×1350) albo relacja 9:16 (1080×1920). Herb i nazwa klubu, duża liczba punktów z miejscem w lidze, trzy
     * kafelki (trafione rozstrzygnięcia, dokładne wyniki, najlepsza kolejka), a niżej najlepszy typ, ulubiony zawodnik,
     * porównanie z innymi graczami i trofea (ile się zmieści w danym formacie).
     *
     * @param  array<string, mixed>  $wrap  PremiumStats::wrap
     */
    public static function seasonCard(User $user, Season $season, array $wrap, string $format): string
    {
        $crest = Crests::enabled() ? Crests::of($user) : null;
        $team = (string) ($user->team_name ?: $user->name);
        $place = $wrap['league'] ? (string) __(':place. place · :league', ['place' => $wrap['league']['place'], 'league' => $wrap['league']['name']]) : null;
        $tiles = [
            [$wrap['outcome'].'%', __('correct outcomes')],
            [(string) $wrap['exact'], __('exact scores')],
            [$wrap['best'] ? (string) $wrap['best']['points'] : '–', __('best matchday')],
        ];
        $lines = [];
        if ($wrap['best_tip']) {
            $lines[] = [__('Best tip'), __(':score in :fixture, only :percent% of the players', ['score' => $wrap['best_tip']['score'], 'fixture' => $wrap['best_tip']['fixture'], 'percent' => $wrap['best_tip']['percent']])];
        }
        if ($wrap['player']) {
            $lines[] = [__('Favourite player'), __(':name · wins :wins of :count · :points pts', ['name' => $wrap['player']['name'], 'wins' => $wrap['player']['wins'] ?? 0, 'count' => $wrap['player']['games'] ?? 0, 'points' => $wrap['player']['points']])];
        }
        if ($wrap['compare']) {
            $lines[] = [__('Against the others'), __('Better than :percent% of the players', ['percent' => $wrap['compare']['better_than']])];
        }
        if ($wrap['trophies'] !== []) {
            $lines[] = [trans_choice('trophy of the season|trophies of the season', count($wrap['trophies'])), implode(' · ', array_column($wrap['trophies'], 'label'))];
        }

        if ($format === 'x') {
            [$w, $h] = [self::WIDTH, self::HEIGHT];
            $g = self::canvas($w, $h, 700);
            self::brand($g, 56, 44, '#ffffff', 56);
            $g->text($w - 56, 82, mb_strtoupper(__('Season :season', ['season' => $season->title])), 24, self::GOLD, 'Black', 'right', 560);
            $x = 56;
            if ($crest !== null) {
                $g->crest($crest, 56, 150, 84);
                $x = 160;
            }
            $g->text($x, 214, $team, $g->fitSize($team, 44, 'Black', 520 - $x, 24), '#ffffff', 'Black', maxWidth: 520 - $x);
            $g->text(56, 390, (string) $wrap['points'], 150, '#ffffff', 'Black');
            $g->text(56, 436, mb_strtoupper(__('points')).($place ? ' · '.$place : ''), 22, '#bfdbfe', 'Bold', maxWidth: 520);
            // Prawa kolumna: kafelki i najważniejsze linie.
            foreach ($tiles as $i => [$value, $label]) {
                $tx = 600 + $i * 184;
                $g->rect($tx, 150, 170, 120, 20, '#ffffff', 0.12);
                $g->text($tx + 85, 218, $value, $g->fitSize($value, 48, 'Black', 150, 24), '#ffffff', 'Black', 'center');
                $g->text($tx + 85, 252, $label, 16, '#dbeafe', 'SemiBold', 'center', 156);
            }
            $y = 300;
            foreach (array_slice($lines, 0, 3) as [$label, $text]) {
                $g->rect(600, $y, 536, 70, 16, '#ffffff', 0.08);
                $g->text(620, $y + 28, mb_strtoupper($label), 15, self::GOLD, 'Bold', maxWidth: 500);
                $g->text(620, $y + 56, $text, 20, '#ffffff', 'SemiBold', maxWidth: 500);
                $y += 82;
            }
            self::cta($g, 56, $h - 120, 0.7);
            $g->text($w - 56, $h - 40, '#LECHTYPER', 26, self::GOLD, 'Black', 'right');

            return $g->png();
        }

        $story = $format === 'story';
        [$w, $h] = [1080, $story ? 1920 : 1350];
        $g = self::canvas($w, $h, 620);
        $top = $story ? 180 : 70;
        self::brand($g, 80, $top, '#ffffff', 84);
        $y = $top + ($story ? 260 : 200);
        $g->text(540, $y, mb_strtoupper(__('Season :season', ['season' => $season->title])), 30, self::GOLD, 'Black', 'center', 920);
        $y += 40;
        if ($crest !== null) {
            $g->crest($crest, 540 - 60, $y, 120);
            $y += 175;
        } else {
            $y += 30;
        }
        $g->text(540, $y + 40, $team, $g->fitSize($team, 60, 'Black', 920, 30), '#ffffff', 'Black', 'center', 920);
        $y += 230;
        $g->text(540, $y, (string) $wrap['points'], 190, '#ffffff', 'Black', 'center');
        $g->text(540, $y + 56, mb_strtoupper(__('points')).($place ? ' · '.mb_strtoupper($place) : ''), 26, '#bfdbfe', 'Bold', 'center', 920);
        $y += 110;
        foreach ($tiles as $i => [$value, $label]) {
            $tx = 80 + $i * 312;
            $g->rect($tx, $y, 296, 150, 24, '#ffffff', 0.12);
            $g->text($tx + 148, $y + 80, $value, $g->fitSize($value, 64, 'Black', 260, 30), '#ffffff', 'Black', 'center');
            $g->text($tx + 148, $y + 122, $label, 22, '#dbeafe', 'SemiBold', 'center', 270);
        }
        $y += 180;
        $room = (int) floor(($h - ($story ? 360 : 230) - $y) / 112);
        foreach (array_slice($lines, 0, max(0, $room)) as [$label, $text]) {
            $g->rect(80, $y, 920, 96, 22, '#ffffff', 0.08);
            $g->text(112, $y + 38, mb_strtoupper($label), 20, self::GOLD, 'Bold', maxWidth: 860);
            $g->text(112, $y + 76, $text, 28, '#ffffff', 'SemiBold', maxWidth: 860);
            $y += 112;
        }
        self::cta($g, 80, $h - ($story ? 330 : 190), 1.0);
        $g->text($w - 80, $h - ($story ? 260 : 120), '#LECHTYPER', 30, self::GOLD, 'Black', 'right');

        return $g->png();
    }

    /**
     * Karta typów kibiców 1200×630 z gotowych danych (bez bazy).
     *
     * @param  array<int, array{0: string, 1: array<int, string>}>  $sides  [nazwa, barwy] gospodarza i gościa
     * @param  list<array{0: string, 1: ?int, 2: string}>  $parts  [etykieta, procent, kolor] albo pusta lista (za mało typów)
     */
    public static function crowdCard(array $sides, string $eyebrow, ?string $when, ?string $score, array $parts, string $footnote): string
    {
        [$w, $h] = [self::WIDTH, self::HEIGHT];
        $g = self::canvas($w, $h, 760);

        self::brand($g, 56, 44, '#ffffff', 64);
        $g->text($w - 56, 86, $eyebrow, 26, self::GOLD, 'Black', 'right');
        if ($when) {
            $g->text($w - 56, 120, $when, 22, '#bfdbfe', 'SemiBold', 'right', 560);
        }

        // Drużyny po bokach, w środku wynik albo VS.
        $y = 250;
        foreach ($sides as $i => [$team, $colors]) {
            $name = mb_strtoupper($team);
            $size = $g->fitSize($name, 56, 'Black', 360, 26);
            $cx = $i === 0 ? 300 : 900;
            $g->text($cx, $y, $name, $size, '#ffffff', 'Black', 'center');
            self::colorBar($g, $cx, $y + 24, 160, $colors);
        }
        if ($score !== null) {
            $g->rect(600 - 85, $y - 74, 170, 100, 22, '#0b1020', 0.75);
            $g->text(600, $y + 4, $score, 70, '#ffffff', 'Black', 'center');
        } else {
            $g->ellipse(600, $y - 20, 48, 48, '#0b1020', 0.75);
            $g->text(600, $y - 4, 'VS', 40, self::SKY, 'Black', 'center');
        }

        // Typy kibiców: trzy procenty i pasek.
        $y = 365;
        if ($parts === []) {
            $g->text(600, $y + 50, __('Make your tip and be among the first!'), 36, '#ffffff', 'Black', 'center', 1000);
        } else {
            foreach ($parts as $i => [$label, $percent, $color]) {
                $cx = [250, 600, 950][$i];
                $g->text($cx, $y + 40, ((int) $percent).'%', 64, '#ffffff', 'Black', 'center');
                $g->text($cx, $y + 76, mb_strtoupper($label), 20, '#bfdbfe', 'Bold', 'center', 320);
            }
            $x = 100;
            $barY = $y + 100;
            $g->rect(96, $barY - 4, 1008, 26, 13, '#ffffff', 0.25);
            foreach ($parts as $i => [, $percent, $color]) {
                $width = $i === count($parts) - 1 ? 1100 - $x : (int) round(1000 * ((int) $percent) / 100);
                if ($width > 0) {
                    $g->rect($x, $barY, $width, 18, 0, $color);
                }
                $x += $width;
            }
        }
        $g->text(600, $y + 150, $footnote, 22, '#dbeafe', 'SemiBold', 'center', 900);

        self::cta($g, 56, $h - 110, 0.7);
        $g->text($w - 56, $h - 56, '#LECHTYPER', 28, self::GOLD, 'Black', 'right');

        return $g->png();
    }

    /**
     * Okładka artykułu „Nowości w grze” (19.12.2026, App\Support\GameUpdates): po lewej nadtytuł z numerem części,
     * tytuł w dwóch wierszach i podtytuł, po prawej ilustracja tematu ($theme: battery, assist, friendly, awards, misc).
     */
    public static function updateCover(string $title, string $subtitle, string $theme, int $part, int $parts): string
    {
        [$w, $h] = [self::WIDTH, self::HEIGHT];
        $g = self::canvas($w, $h, 760);

        self::brand($g, 56, 44, '#ffffff', 64);
        $eyebrow = mb_strtoupper(__('What is new in the game'));
        $g->text(56, 196, $eyebrow, 26, self::GOLD, 'Black');
        if ($parts > 1) {
            $chipX = 56 + $g->measure($eyebrow, 26, 'Black') + 18;
            $chip = $part.'/'.$parts;
            $g->rect($chipX, 170, $g->measure($chip, 20, 'Black') + 24, 34, 17, self::GOLD, 0.18);
            $g->text($chipX + 12, 194, $chip, 20, self::GOLD, 'Black');
        }

        $lines = self::wrap($g, $title, 60, 'Black', 640, 2);
        $size = $g->fitSize($lines[0], 60, 'Black', 640, 40);
        foreach ($lines as $line) {
            $size = min($size, $g->fitSize($line, 60, 'Black', 640, 40));
        }
        $y = 268;
        foreach ($lines as $line) {
            $g->text(56, $y, $line, $size, '#ffffff', 'Black', maxWidth: 640);
            $y += (int) round($size * 1.12);
        }
        foreach (self::wrap($g, $subtitle, 26, 'SemiBold', 620, 2) as $line) {
            $g->text(56, $y + 8, $line, 26, '#bfdbfe', 'SemiBold', maxWidth: 620);
            $y += 36;
        }

        // Ilustracja w szklanej karcie po prawej.
        [$cx, $cy] = [950, 300];
        $g->rect($cx - 190, $cy - 190, 380, 380, 48, '#ffffff', 0.08);
        match ($theme) {
            'battery' => self::themeBattery($g, $cx, $cy),
            'assist' => self::themeAssist($g, $cx, $cy),
            'friendly' => self::themeFriendly($g, $cx, $cy),
            'awards' => self::themeAwards($g, $cx, $cy),
            default => self::themeMisc($g, $cx, $cy),
        };

        self::cta($g, 56, $h - 140, 0.8);
        $g->text($w - 56, $h - 70, '#LECHTYPER', 30, self::GOLD, 'Black', 'right');

        return $g->png();
    }

    /**
     * Okładka artykułu o zdobywcy trofeum pory roku (27.12.2026): granat jak „Nowości w grze”, po lewej nazwa trofeum jako
     * nadtytuł, tytuł „Najlepszy typer jesieni”, pora roku i zdobywca, po prawej grafika trofeum z panelu w całości, bez białego tła.
     */
    public static function seasonTrophyCover(string $trophy, string $title, string $period, string $team, string $score, ?string $icon): string
    {
        [$w, $h] = [self::WIDTH, self::HEIGHT];
        $g = self::canvas($w, $h, 760);

        self::brand($g, 56, 44, '#ffffff', 64);
        $g->text(56, 196, mb_strtoupper($trophy), 26, self::GOLD, 'Black');

        $size = $g->fitSize($title, 64, 'Black', 620, 36);
        $g->text(56, 272, $title, $size, '#ffffff', 'Black', maxWidth: 620);
        $g->text(56, 318, mb_strtoupper($period), 28, '#bfdbfe', 'Black', maxWidth: 620);
        $y = 384;
        foreach (self::wrap($g, $team, 38, 'Black', 620, 2) as $line) {
            $g->text(56, $y, $line, 38, self::GOLD, 'Black', maxWidth: 620);
            $y += 44;
        }
        $g->text(56, $y + 4, $score, 26, '#bfdbfe', 'SemiBold', maxWidth: 620);

        [$cx, $cy] = [950, 300];
        $g->glow($cx, $cy, 230, '#fbbf24', 0.22);
        if ($icon !== null) {
            $g->picture($icon, $cx - 220, $cy - 250, 440, 500, true);
        } else {
            self::themeAwards($g, $cx, $cy);
        }

        self::cta($g, 56, $h - 140, 0.8);
        $g->text($w - 56, $h - 40, '#LECHTYPER', 30, self::GOLD, 'Black', 'right');

        return $g->png();
    }

    /**
     * Napis łamany na wiersze do $maxWidth (najwyżej $max wierszy, reszta trafia do ostatniego i skraca się wielokropkiem).
     *
     * @return list<string>
     */
    private static function wrap(Graphic $g, string $text, int $size, string $weight, int $maxWidth, int $max): array
    {
        // Jednoliterowe słowa (i, w, z…) nie zostają na końcu wiersza: sklejone twardą spacją z następnym.
        $text = (string) preg_replace('/(?<=^| )(\p{L}) +/u', "$1\u{00A0}", trim($text));
        $lines = [''];
        foreach (preg_split('/ +/u', $text) ?: [] as $word) {
            $last = count($lines) - 1;
            $try = trim($lines[$last].' '.$word);
            if ($lines[$last] === '' || $g->measure($try, $size, $weight) <= $maxWidth || count($lines) >= $max) {
                $lines[$last] = $try;
            } else {
                $lines[] = $word;
            }
        }

        return $lines;
    }

    /** Bateria z czterema kreskami w kolorach kondycji (niebieska, zielona, żółta, pomarańczowa) i piorunem. */
    private static function themeBattery(Graphic $g, int $cx, int $cy): void
    {
        $g->rect($cx - 120, $cy - 64, 230, 128, 26, '#ffffff');
        $g->rect($cx + 114, $cy - 24, 22, 48, 8, '#ffffff');
        $g->rect($cx - 108, $cy - 52, 206, 104, 18, self::NAVY);
        foreach (['#f97316', '#facc15', '#22c55e', '#3b82f6'] as $i => $color) {
            $g->rect($cx - 98 + $i * 50, $cy - 42, 42, 84, 10, $color);
        }
        $g->text($cx, $cy + 150, '4/4', 40, '#ffffff', 'Black', 'center');
    }

    /** Asystent: trzy uzupełnione miejsca składu i przycisk „jednym kliknięciem”. */
    private static function themeAssist(Graphic $g, int $cx, int $cy): void
    {
        foreach ([-110, -30, 50] as $i => $dy) {
            $g->rect($cx - 140, $cy + $dy, 280, 62, 16, '#ffffff', 0.92);
            $g->ellipse($cx - 104, $cy + $dy + 31, 18, 18, '#22c55e');
            $g->text($cx - 104, $cy + $dy + 40, '✓', 24, '#ffffff', 'Black', 'center');
            $g->rect($cx - 70, $cy + $dy + 22, [150, 120, 170][$i], 18, 9, '#cbd5e1');
        }
        $g->rect($cx - 140, $cy + 130, 280, 54, 27, self::GOLD);
        $g->text($cx, $cy + 166, mb_strtoupper(__('Fill in everything')), 20, self::NAVY, 'Black', 'center', 250);
    }

    /** Sparing: dwie tarcze w fiolecie sparingów i VS. */
    private static function themeFriendly(Graphic $g, int $cx, int $cy): void
    {
        foreach ([[-90, '#a855f7'], [90, '#ffffff']] as [$dx, $color]) {
            $g->rect($cx + $dx - 62, $cy - 90, 124, 120, 18, $color);
            $g->ellipse($cx + $dx, $cy + 30, 62, 62, $color);
        }
        $g->ellipse($cx, $cy - 10, 48, 48, self::NAVY, 0.9);
        $g->text($cx, $cy + 6, 'VS', 38, '#d8b4fe', 'Black', 'center');
        $g->text($cx, $cy + 160, mb_strtoupper(__('Friendlies')), 30, '#d8b4fe', 'Black', 'center');
    }

    /** Puchar: czasza, uszy, nóżka i podstawa w złocie. */
    private static function themeAwards(Graphic $g, int $cx, int $cy): void
    {
        $g->ellipse($cx - 96, $cy - 70, 40, 46, '#f59e0b');
        $g->ellipse($cx + 96, $cy - 70, 40, 46, '#f59e0b');
        $g->rect($cx - 100, $cy - 130, 200, 90, 0, self::GOLD);
        $g->ellipse($cx, $cy - 40, 100, 96, self::GOLD);
        $g->rect($cx - 18, $cy + 40, 36, 60, 0, '#f59e0b');
        $g->rect($cx - 80, $cy + 96, 160, 34, 10, '#f59e0b');
        $g->rect($cx - 100, $cy + 126, 200, 30, 10, self::GOLD);
        $g->text($cx, $cy - 30, '★', 64, '#ffffff', 'Black', 'center', null, 0.9);
    }

    /** Drobne zmiany: siatka kafelków z jednym wyróżnionym. */
    private static function themeMisc(Graphic $g, int $cx, int $cy): void
    {
        $colors = ['#ffffff', '#93c5fd', '#ffffff', self::GOLD, '#ffffff', '#93c5fd', '#ffffff', '#93c5fd', '#ffffff'];
        foreach ($colors as $i => $color) {
            $x = $cx - 140 + ($i % 3) * 100;
            $y = $cy - 140 + intdiv($i, 3) * 100;
            $g->rect($x, $y, 80, 80, 18, $color, $color === '#ffffff' ? 0.85 : 1);
        }
        $g->text($cx, $cy + 6, '+', 64, self::NAVY, 'Black', 'center');
    }

    /** Tło kampanii: gradient, pasy od $stripesFrom i poświaty. */
    public static function canvas(int $w, int $h, int $stripesFrom): Graphic
    {
        return (new Graphic($w, $h))
            ->gradient(self::NAVY, self::BLUE)
            ->stripes($stripesFrom)
            ->glow($w - 60, $h - 40, (int) ($w * 0.42), '#60a5fa', 0.5)
            ->glow(0, 0, (int) ($w * 0.3), '#3b82f6', 0.3);
    }

    /** Logo z napisem LechTYPER. */
    public static function brand(Graphic $g, int $x, int $y, string $ink, int $size = 64): void
    {
        $g->logo($x, $y, $size);
        $font = (int) round($size * 0.62);
        $base = $y + intdiv($size, 2) + intdiv($font, 3);
        $lech = $g->text($x + $size + 16, $base, 'Lech', $font, $ink, 'Black');
        $g->text($x + $size + 16 + $lech, $base, 'TYPER', $font, $ink === '#ffffff' ? self::SKY : $ink, 'Black', opacity: $ink === '#ffffff' ? 1 : 0.7);
    }

    /** Biały przycisk „lechtyper.pl / ZAGRAJ ZA DARMO”. */
    public static function cta(Graphic $g, int $x, int $y, float $scale): void
    {
        $s = fn (int $v) => (int) round($v * $scale);
        $g->rect($x, $y, $s(330), $s(108), $s(24), '#ffffff');
        $g->text($x + $s(30), $y + $s(58), ClubText::domain(), $s(44), '#0b2f74', 'Black');
        $g->text($x + $s(32), $y + $s(88), mb_strtoupper(__('Play for free')), $s(18), '#475569', 'Bold');
    }

    /**
     * Pasek barw drużyny (równe pasy) pod nazwą.
     *
     * @param  array<int, string>  $colors
     */
    public static function colorBar(Graphic $g, int $cx, int $y, int $width, array $colors): void
    {
        $colors = array_values($colors) ?: ['#94a3b8'];
        $part = intdiv($width, count($colors));
        $g->rect($cx - intdiv($width, 2) - 3, $y - 3, $part * count($colors) + 6, 18, 9, '#ffffff', 0.35);
        foreach ($colors as $i => $color) {
            $g->rect($cx - intdiv($width, 2) + $i * $part, $y, $part, 12, 0, $color);
        }
    }
}
