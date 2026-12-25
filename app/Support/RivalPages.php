<?php

namespace App\Support;

use App\Enums\MatchdayStatus;
use App\Models\Matchday;
use App\Models\Rival;
use App\Models\Tip;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Strony rywali Lecha (/rywale, 25.12.2026): publiczna strona każdego rywala z meczów gry, z bilansem Lecha w grze,
 * typami kibiców przed każdym meczem i najlepszymi typerami na tego rywala. Pod wyszukiwarki i do udostępniania przed
 * meczem („Lech – Legia: jak typują kibice”). Rywal to nazwa z kolejek (Matchday::opponent), adres to jej slug.
 *
 * Typy kibiców (crowd): liczba typów i podział na wygraną Lecha, remis i wygraną rywala są publiczne od otwarcia
 * typowania. Najczęstsze wyniki i średnie zostają w statystykach premium aż do pierwszego gwizdka (MatchdayInsights),
 * potem widzi je każdy. Liczą się tylko typy graczy (boty nie mają wpisów w tips).
 */
final class RivalPages
{
    /** Najmniej typów, od których pokazujemy procenty (przy kilku typach procenty nic nie mówią). */
    public const MIN_TIPS = 3;

    /** Czas życia typów kibiców przed meczem w sekundach (typy przybywają cały czas). */
    private const CROWD_TTL = 300;

    /**
     * Rywale z meczów gry, od najczęstszego: nazwa, adres, liczba meczów, rozegrane i najbliższy termin.
     *
     * @return Collection<int, array{name: string, slug: string, matches: int, played: int, next: ?Matchday, colors: list<string>}>
     */
    public static function all(): Collection
    {
        return once(fn (): Collection => self::load());
    }

    /** @return Collection<int, array{name: string, slug: string, matches: int, played: int, next: ?Matchday, colors: list<string>}> */
    private static function load(): Collection
    {
        $matchdays = self::visible()->orderBy('kickoff_at')->get(['id', 'season_id', 'number', 'opponent', 'is_home', 'competition', 'kickoff_at', 'status', 'lech_goals', 'opponent_goals']);

        /** @var array<string, array{name: string, slug: string, matches: int, played: int, next: ?Matchday, colors: list<string>}> $rivals */
        $rivals = [];
        foreach ($matchdays as $m) {
            $slug = self::slug($m->opponent);
            if ($slug === '') {
                continue;
            }
            $row = $rivals[$slug] ?? ['name' => '', 'slug' => $slug, 'matches' => 0, 'played' => 0, 'next' => null, 'colors' => []];
            // Nazwa z najnowszego meczu (gdyby w starszych kolejkach była zapisana inaczej).
            $row['name'] = (string) $m->opponent;
            $row['matches']++;
            if (self::isPlayed($m)) {
                $row['played']++;
            } elseif ($row['next'] === null && $m->kickoff_at?->isFuture()) {
                $row['next'] = $m;
            }
            $rivals[$slug] = $row;
        }
        foreach ($rivals as $slug => $row) {
            $rivals[$slug]['colors'] = Rival::colorsFor($row['name']);
        }
        uasort($rivals, fn (array $a, array $b) => [$b['matches'], $a['name']] <=> [$a['matches'], $b['name']]);

        return collect(array_values($rivals));
    }

    /** Nazwa rywala z adresu albo null, gdy w grze nie było takiego meczu. */
    public static function nameFor(string $slug): ?string
    {
        return self::all()->firstWhere('slug', $slug)['name'] ?? null;
    }

    /** Adres strony rywala po nazwie z kolejki. */
    public static function slug(?string $opponent): string
    {
        return Str::slug((string) $opponent);
    }

    /**
     * Mecze gry z tym rywalem, od najnowszego.
     *
     * @return Collection<int, Matchday>
     */
    public static function matches(string $slug): Collection
    {
        return self::visible()->with('season:id,number')->orderByDesc('kickoff_at')->get()
            ->filter(fn (Matchday $m) => self::slug($m->opponent) === $slug)
            ->values();
    }

    /**
     * Bilans Lecha z rywalem w meczach gry: wygrane, remisy, porażki i bramki.
     *
     * @param  Collection<int, Matchday>  $matches
     * @return array{won: int, drawn: int, lost: int, for: int, against: int}
     */
    public static function record(Collection $matches): array
    {
        $out = ['won' => 0, 'drawn' => 0, 'lost' => 0, 'for' => 0, 'against' => 0];
        foreach ($matches->filter(fn (Matchday $m) => self::isPlayed($m)) as $m) {
            $lech = (int) $m->lech_goals;
            $rival = (int) $m->opponent_goals;
            $out[$lech > $rival ? 'won' : ($lech === $rival ? 'drawn' : 'lost')]++;
            $out['for'] += $lech;
            $out['against'] += $rival;
        }

        return $out;
    }

    /**
     * Typy kibiców na mecz: liczba typów, procenty wygranej Lecha, remisu i wygranej rywala, a po pierwszym gwizdku
     * także najczęstszy wynik (gospodarz:gość) i po meczu liczba dokładnych trafień. Procenty null przy mniej niż
     * MIN_TIPS typach. scores: liczba typów na każdy wynik z perspektywy Lecha („gole Lecha:gole rywala”), od
     * najczęstszego; z niej crowdFor() pokazuje najczęstszy wynik graczowi, który już zatypował (25.12.2026).
     *
     * @return array{count: int, lech: ?int, draw: ?int, opponent: ?int, popular: ?string, popular_count: int, exact: ?int, started: bool, scores: array<string, int>}
     */
    public static function crowd(Matchday $matchday): array
    {
        $started = $matchday->kickoff_at !== null && $matchday->kickoff_at->isPast();
        $compute = function () use ($matchday): array {
            $tips = Tip::where('matchday_id', $matchday->id)->get(['lech_goals', 'opponent_goals']);
            $count = $tips->count();
            $enough = $count >= self::MIN_TIPS;
            $lech = $tips->filter(fn (Tip $t) => $t->lech_goals > $t->opponent_goals)->count();
            $draw = $tips->filter(fn (Tip $t) => $t->lech_goals === $t->opponent_goals)->count();
            $lechPct = $enough ? (int) round($lech * 100 / $count) : null;
            $drawPct = $enough ? (int) round($draw * 100 / $count) : null;
            $exact = null;
            if (self::isPlayed($matchday) && $count > 0) {
                $exact = $tips->filter(fn (Tip $t) => $t->lech_goals === (int) $matchday->lech_goals && $t->opponent_goals === (int) $matchday->opponent_goals)->count();
            }

            return [
                'count' => $count,
                'lech' => $lechPct,
                'draw' => $drawPct,
                // Reszta do 100, żeby trzy liczby zawsze się sumowały.
                'opponent' => $enough ? max(0, 100 - (int) $lechPct - (int) $drawPct) : null,
                'exact' => $exact,
                'scores' => $tips->countBy(fn (Tip $t) => (int) $t->lech_goals.':'.(int) $t->opponent_goals)->sortDesc()->all(),
            ];
        };

        // Rozegrany mecz: typy już się nie zmieniają, pamięć z tabelami (PageCache). Przed meczem: krótka pamięć.
        $key = 'rival-crowd:v2:'.$matchday->id.':'.($started ? 'after' : 'before');
        $data = self::isPlayed($matchday)
            ? PageCache::remember($key, $compute)
            : PageCache::remember($key, $compute, self::CROWD_TTL);
        $top = $started && $data['lech'] !== null ? self::topScore($matchday, $data['scores']) : null;

        return $data + ['popular' => $top[0] ?? null, 'popular_count' => $top[1] ?? 0, 'started' => $started];
    }

    /**
     * Typy kibiców oglądane przez gracza (25.12.2026): jak crowd(), a gdy gracz już zatypował ten mecz, także przed
     * pierwszym gwizdkiem najczęstszy wynik i mine: jego typ (gospodarz:gość) i ilu kibiców postawiło to samo (procent).
     * Gość i gracz bez typu widzą przed meczem tylko procenty, żeby gotowy wynik nie podpowiadał typu; premium ($premium)
     * widzi najczęstszy wynik zawsze, jak wcześniej w statystykach premium.
     *
     * @return array{count: int, lech: ?int, draw: ?int, opponent: ?int, popular: ?string, popular_count: int, exact: ?int, started: bool, scores: array<string, int>, mine: array{score: string, percent: int}|null}
     */
    public static function crowdFor(Matchday $matchday, ?Tip $tip, bool $premium = false): array
    {
        $crowd = self::crowd($matchday);
        $crowd['mine'] = null;
        if (($tip !== null || $premium) && $crowd['popular'] === null && $crowd['lech'] !== null) {
            [$crowd['popular'], $crowd['popular_count']] = self::topScore($matchday, $crowd['scores']) ?? [null, 0];
        }
        if ($tip === null) {
            return $crowd;
        }
        // Typy są w krótkiej pamięci, więc świeżo zapisany typ może jeszcze nie być policzony: wtedy liczymy go sami.
        $same = $crowd['scores'][(int) $tip->lech_goals.':'.(int) $tip->opponent_goals] ?? 0;
        $total = $crowd['count'] + ($same === 0 ? 1 : 0);
        $crowd['mine'] = [
            'score' => $matchday->orderScore($tip->lech_goals, $tip->opponent_goals),
            'percent' => (int) round(max(1, $same) * 100 / $total),
        ];

        return $crowd;
    }

    /**
     * Najczęstszy wynik (gospodarz:gość) i liczba jego typów.
     *
     * @param  array<string, int>  $scores
     * @return array{0: string, 1: int}|null
     */
    private static function topScore(Matchday $matchday, array $scores): ?array
    {
        if ($scores === []) {
            return null;
        }
        $key = (string) array_key_first($scores);
        [$lech, $opponent] = explode(':', $key);

        return [$matchday->orderScore((int) $lech, (int) $opponent), (int) $scores[$key]];
    }

    /**
     * Mapa wyników (premium, 25.12.2026): procent typów na każdy wynik od 0:0 do 3:3 z perspektywy Lecha, a gole
     * powyżej trzech w ostatnim wierszu i kolumnie („3+”). Wiersze to gole Lecha, kolumny gole rywala.
     *
     * @param  array<string, int>  $scores
     * @return list<list<int>>
     */
    public static function grid(array $scores, int $count): array
    {
        $grid = array_fill(0, 4, array_fill(0, 4, 0));
        foreach ($scores as $key => $n) {
            [$lech, $opponent] = array_map('intval', explode(':', (string) $key));
            $grid[max(0, min(3, $lech))][max(0, min(3, $opponent))] += $n;
        }

        return array_map(fn (array $row) => array_map(fn (int $n) => $count > 0 ? (int) round($n * 100 / $count) : 0, $row), $grid);
    }

    /**
     * Najlepsi typerzy na tego rywala: suma punktów za typ (wynik, różnica, dokładny) ze wszystkich rozegranych meczów
     * gry z rywalem, potem więcej dokładnych typów i więcej meczów. Tylko kluby z nazwą (bez imion graczy w wyszukiwarce).
     *
     * @param  Collection<int, Matchday>  $matches
     * @return list<array{user: User, points: int, exact: int, tips: int}>
     */
    public static function bestTipsters(Collection $matches, int $limit = 10): array
    {
        $played = $matches->filter(fn (Matchday $m) => self::isPlayed($m))->keyBy('id');
        if ($played->isEmpty()) {
            return [];
        }

        $rows = PageCache::remember('rival-best:'.md5($played->keys()->sort()->implode(',')).':'.$limit, function () use ($played, $limit): array {
            $tally = [];
            foreach (Tip::whereIn('matchday_id', $played->keys())->get(['matchday_id', 'user_id', 'lech_goals', 'opponent_goals']) as $tip) {
                $m = $played->get($tip->matchday_id);
                $score = Scoring::tip($tip->lech_goals, $tip->opponent_goals, (int) $m->lech_goals, (int) $m->opponent_goals);
                $row = $tally[$tip->user_id] ?? ['user_id' => $tip->user_id, 'points' => 0, 'exact' => 0, 'tips' => 0];
                $row['points'] += $score['points'];
                $row['exact'] += (int) $score['exact'];
                $row['tips']++;
                $tally[$tip->user_id] = $row;
            }
            $named = User::whereIn('id', array_keys($tally))->whereNotNull('team_name')->where('team_name', '!=', '')->pluck('id')->flip();
            $tally = array_filter($tally, fn (array $row) => $named->has($row['user_id']) && $row['points'] > 0);
            usort($tally, fn (array $a, array $b) => [$b['points'], $b['exact'], $b['tips'], $a['user_id']] <=> [$a['points'], $a['exact'], $a['tips'], $b['user_id']]);

            return array_slice($tally, 0, $limit);
        });

        $users = User::whereIn('id', array_column($rows, 'user_id'))->get(['id', 'name', 'team_name'])->keyBy('id');

        return array_values(array_filter(array_map(
            fn (array $row) => $users->has($row['user_id']) ? ['user' => $users->get($row['user_id']), 'points' => $row['points'], 'exact' => $row['exact'], 'tips' => $row['tips']] : null,
            $rows,
        )));
    }

    /** Najbliższy mecz Lecha w grze (opublikowana kolejka przed pierwszym gwizdkiem), np. do widżetu. */
    public static function nextMatch(): ?Matchday
    {
        return self::visible()->where('status', MatchdayStatus::Planned->value)
            ->whereNotNull('kickoff_at')->where('kickoff_at', '>', now())
            ->orderBy('kickoff_at')->first();
    }

    /** Ostatni rozegrany mecz Lecha w grze. */
    public static function lastMatch(): ?Matchday
    {
        return self::visible()->where('status', MatchdayStatus::Played->value)
            ->whereNotNull('lech_goals')->whereNotNull('opponent_goals')
            ->orderByDesc('kickoff_at')->first();
    }

    public static function isPlayed(Matchday $matchday): bool
    {
        return $matchday->status === MatchdayStatus::Played && $matchday->lech_goals !== null && $matchday->opponent_goals !== null;
    }

    /** @return Builder<Matchday> kolejki widoczne dla graczy: z sezonem, opublikowane, z wpisanym rywalem */
    private static function visible(): Builder
    {
        return Matchday::query()
            ->whereNotNull('season_id')
            ->where('is_draft', false)
            ->whereNotNull('opponent')
            ->where('opponent', '!=', '');
    }
}
