<?php

namespace App\Support;

use App\Enums\CompetitionType;
use App\Enums\League;
use App\Enums\MatchCompetition;
use App\Models\AuditLog;
use App\Models\Competition;
use App\Models\CompetitionEntry;
use App\Models\Fixture;
use App\Models\Friendly;
use App\Models\Matchday;
use App\Models\MatchdayQuestion;
use App\Models\Rival;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\TeamScore;
use App\Models\Tip;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Dane do grafik kolejki w panelu (Promocja → Grafiki kolejki): zapowiedź w barwach drużyn, pytania,
 * typy kibiców, hity kolejki w grze, ostatnia prosta, wynik, „pod prąd” i wyścig o nagrody.
 * Liczymy tylko typy graczy (bez botów), tak jak w MatchdayInsights.
 */
final class MatchdayGraphics
{
    /** Granat gry, gdy rywala nie ma w panelu Rywale. */
    public const FALLBACK = ['#0b1f4d', '#86adff'];

    /** Najwyżej tylu graczy wymieniamy na grafice „Pod prąd”. */
    private const NAMES = 4;

    /** „Pod prąd”: zwycięzcę (albo remis) typowało najwyżej tyle procent graczy. */
    private const AGAINST_PERCENT = 33;

    /** Hity kolejki: najwyżej tyle par z pucharów europejskich. */
    private const EUROPEAN_HITS = 4;

    /**
     * Gospodarz i gość: nazwa, skrót, barwy (#rrggbb) i kolor napisu na pierwszej barwie.
     *
     * @return array{home: array{name: string, short: string, colors: list<string>, ink: string}, away: array{name: string, short: string, colors: list<string>, ink: string}}
     */
    public static function teams(Matchday $matchday): array
    {
        return self::pair((string) $matchday->opponent, (bool) $matchday->is_home);
    }

    /**
     * Gospodarz i gość meczu Lecha z rywalem $opponent (jak teams(), także dla meczu, którego już nie ma w kolejce).
     *
     * @return array{home: array{name: string, short: string, colors: list<string>, ink: string}, away: array{name: string, short: string, colors: list<string>, ink: string}}
     */
    public static function pair(string $opponent, bool $isHome): array
    {
        $club = [
            'name' => (string) config('club.name'),
            'short' => mb_strtoupper(mb_substr((string) config('club.short_name'), 0, 3)),
            'colors' => Rival::LECH_COLORS,
        ];

        $rival = Rival::whereRaw('LOWER(name) = ?', [mb_strtolower(trim($opponent))])->first(['short_name']);
        $colors = Rival::colorsFor($opponent);
        $other = [
            'name' => $opponent,
            'short' => mb_strtoupper(filled($rival?->short_name) ? (string) $rival->short_name : mb_substr($opponent, 0, 3)),
            'colors' => $colors ?: self::FALLBACK,
        ];

        [$home, $away] = $isHome ? [$club, $other] : [$other, $club];

        return [
            'home' => $home + ['ink' => self::ink($home['colors'][0])],
            'away' => $away + ['ink' => self::ink($away['colors'][0])],
        ];
    }

    /**
     * Zmiana w kolejce (23.12.2026): jaki mecz miał być w tej kolejce, zanim wskoczył obecny (np. sparing przed meczem
     * z Torreense), i dokąd ten mecz przeszedł (numer kolejki, następny sezon albo nigdzie, gdy wypadł z kalendarza).
     * Dane z pola replaced (Season::reorderMatchdays, Matchday::assignMatch); dla zmian sprzed tego pola z ostatniego
     * wpisu „matchday.reordered” w dzienniku zmian sezonu. null: bez zmiany.
     *
     * @return array{before: array{home: array<string, mixed>, away: array<string, mixed>}, before_kickoff: ?CarbonInterface, before_competition: ?string, opponent: string, moved_to: ?int, next_season: bool, at: ?CarbonInterface}|null
     */
    public static function change(Matchday $matchday): ?array
    {
        $previous = $matchday->replaced ?: self::changeFromAudit($matchday);
        if (! is_array($previous) || blank($previous['opponent'] ?? null)) {
            return null;
        }

        $old = isset($previous['id']) ? Matchday::find((int) $previous['id'], ['id', 'season_id', 'number', 'opponent', 'status']) : null;
        // Kolejka poprzedniego meczu mogła już dostać inny mecz: liczy się tylko, gdy ma tego samego rywala.
        if ($old !== null && mb_strtolower(trim((string) $old->opponent)) !== mb_strtolower(trim((string) $previous['opponent']))) {
            $old = null;
        }
        $competition = filled($previous['competition'] ?? null) ? (MatchCompetition::tryFrom((string) $previous['competition'])?->label() ?? (string) $previous['competition']) : null;

        return [
            'before' => self::pair((string) $previous['opponent'], (bool) ($previous['is_home'] ?? true)),
            'before_kickoff' => filled($previous['kickoff_at'] ?? null) ? Carbon::parse($previous['kickoff_at'])->timezone(config('app.timezone')) : null,
            'before_competition' => $competition,
            'opponent' => (string) $previous['opponent'],
            // Odłożona kolejka nie ma sezonu (season_id = null, Season::placeMatch).
            'moved_to' => $old !== null && (int) $old->season_id !== 0 && (int) $old->season_id === (int) $matchday->season_id && $old->id !== $matchday->id ? (int) $old->number : null,
            'next_season' => $old !== null && (int) $old->season_id === 0,
            'at' => filled($previous['at'] ?? null) ? Carbon::parse($previous['at'])->timezone(config('app.timezone')) : null,
        ];
    }

    /**
     * Zmiana sprzed pola replaced: ostatnie ułożenie kolejek sezonu (Audit „matchday.reordered”, pary „stary → nowy”),
     * w którym ta kolejka wskoczyła na swój numer, a mecz z tego numeru przeszedł dalej.
     *
     * @return array<string, mixed>|null jak Matchday::snapshot()
     */
    private static function changeFromAudit(Matchday $matchday): ?array
    {
        $season = Season::find((int) $matchday->season_id);
        if ($season === null) {
            return null;
        }

        $log = AuditLog::where('event', 'matchday.reordered')->where('description', $season->title)->latest('id')->first();
        $pairs = [];
        $properties = $log === null ? [] : (array) $log->getAttributeValue('properties');
        foreach ((array) data_get($properties, 'new.moved', []) as $pair) {
            if (preg_match('/^(\d+)\s*→\s*(\d+)$/u', (string) $pair, $m)) {
                $pairs[(int) $m[1]] = (int) $m[2];
            }
        }

        $number = (int) $matchday->number;
        if (! in_array($number, $pairs, true) || ! isset($pairs[$number])) {
            return null;
        }

        $old = Matchday::where('season_id', $season->id)->where('number', $pairs[$number])->first();
        if ($old === null || $old->id === $matchday->id || $old->isEmptySlot()) {
            return null;
        }

        $snapshot = $old->snapshot();
        if ($log?->created_at !== null) {
            $snapshot['at'] = $log->created_at->toIso8601String();
        }

        return $snapshot;
    }

    /** Czytelny kolor napisu na tle $hex: granat na jasnym, biały na ciemnym. */
    public static function ink(string $hex): string
    {
        [$r, $g, $b] = Graphic::rgb($hex);

        return (0.299 * $r + 0.587 * $g + 0.114 * $b) > 160 ? '#0b1f4d' : '#ffffff';
    }

    /** Czy barwa jest tak jasna, że na jasnym pasku trzeba ją obrysować. */
    public static function isLight(string $hex): bool
    {
        return self::ink($hex) !== '#ffffff';
    }

    /**
     * Zestawy pytań kolejki: typ rozgrywek => pytania z odsetkiem odpowiedzi TAK (null, gdy nikt nie odpowiedział).
     *
     * @return array<string, list<array{text: string, yes: ?int, answers: int, correct: ?bool}>>
     */
    public static function questions(Matchday $matchday): array
    {
        $questions = MatchdayQuestion::where('matchday_id', $matchday->id)->where('voided', false)
            ->orderBy('score_set')->orderBy('position')->get(['id', 'score_set', 'text', 'correct']);

        $crowd = Questions::crowd($questions->pluck('id'));

        $sets = [];
        foreach ($questions as $question) {
            $sets[$question->score_set][] = [
                'text' => $question->text,
                'yes' => $crowd[$question->id]['yes'],
                'answers' => $crowd[$question->id]['answers'],
                'correct' => $question->correct,
            ];
        }

        return $sets;
    }

    /**
     * Nowi gracze między kolejkami: kto dołączył po pierwszym gwizdku poprzedniej kolejki (tamtej już nie typował),
     * do pierwszego gwizdka tej kolejki albo do teraz. Z nazwą drużyny i ligą, do której trafił.
     * Pierwsza kolejka sezonu nie ma poprzedniej, więc lista jest pusta.
     *
     * @return list<array{team: string, user_id: int|null, league: string}>
     */
    public static function newcomers(Matchday $matchday): array
    {
        $previous = Matchday::where('season_id', $matchday->season_id)
            ->where('number', '<', $matchday->number)
            ->whereNotNull('kickoff_at')
            ->orderByDesc('number')
            ->value('kickoff_at');

        if ($previous === null) {
            return [];
        }

        $until = $matchday->kickoff_at !== null && $matchday->kickoff_at->isPast() ? $matchday->kickoff_at : now();

        return array_values(SeasonTeam::query()
            ->with('user:id,name,team_name')
            ->where('season_id', $matchday->season_id)
            ->whereNotNull('user_id')
            ->whereIn('user_id', Players::eligible()->select('id'))
            ->where('joined_at', '>', $previous)
            ->where('joined_at', '<=', $until)
            ->orderBy('joined_at')
            ->get()
            ->map(function (SeasonTeam $team): array {
                $position = (int) $team->position;
                $division = League::forPosition($position) === League::Podworkowa ? Backyard::forPosition($position) : null;

                return [
                    'team' => (string) $team->name,
                    'user_id' => $team->user_id,
                    'league' => $division !== null ? Backyard::name($division) : League::forPosition($position)->label(),
                ];
            })
            ->all());
    }

    /**
     * Ostatnia prosta: liczba typów, liczba graczy i odsetek tych, którzy już typowali.
     *
     * @return array{tips: int, players: int, percent: int, missing: int}
     */
    public static function progress(Matchday $matchday): array
    {
        $tips = Tip::where('matchday_id', $matchday->id)->count();
        $players = Players::expected($matchday)->count();

        return [
            'tips' => $tips,
            'players' => $players,
            'percent' => $players > 0 ? min(100, (int) round($tips * 100 / $players)) : 0,
            'missing' => max(0, $players - $tips),
        ];
    }

    /**
     * Hity kolejki w grze (grafika w blokach w barwach rozgrywek), wybierane samodzielnie, najchętniej pary ludzi (bez botów):
     *  - ligi: lider z wiceliderem; gdy w Ekstraklasie takiej pary ludzi nie ma, szukamy w kolejnych ligach,
     *    a gdy nigdzie jej nie ma, tak samo szukamy meczu 1. z 3. miejscem; w ostateczności najciekawszy mecz Ekstraklasy,
     *  - Liga Legend: starcie najwyżej notowanych w tabeli (1 z 2),
     *  - Puchar Polski: para ludzi z najmniejszą sumą miejsc na liście zespołów,
     *  - puchary europejskie: po parze z każdego (LM, LE, LK), a czwarta to najciekawsza z pozostałych par
     *    (grupy: miejsca w grupie i różnica punktów, faza pucharowa: miejsca w drabince),
     *  - sparing: przyjęty sparing graczy z najwyższych miejsc na liście (gdy moduł sparingów jest włączony).
     * Tabele i miejsca są sprzed tej kolejki; w 1. kolejce miejsc nie pokazujemy.
     *
     * @return list<array<string, mixed>> wiersze jak row() plus home_chance i away_chance (procent wygranej albo null)
     */
    public static function hits(Matchday $matchday): array
    {
        $competitions = Competition::where('season_id', $matchday->season_id)->where('division', 0)->get();
        $fixtures = Fixture::whereIn('competition_id', $competitions->modelKeys())->where('round', $matchday->number)
            ->whereNotNull('home_entry_id')->whereNotNull('away_entry_id')
            ->with(['home.seasonTeam.user:id,name,team_name', 'home.seasonTeam.bot:id,name', 'away.seasonTeam.user:id,name,team_name', 'away.seasonTeam.bot:id,name'])
            ->get()
            ->filter(fn (Fixture $f) => self::team($f->home) && self::team($f->away))
            ->groupBy('competition_id');
        $of = fn (Competition $c) => $fixtures->get($c->id, collect());

        $hits = [];

        // Ligi 1-10 od Ekstraklasy (Liga podwórkowa ma swoje ligi i do hitów nie wchodzi).
        $leagues = $competitions->filter(fn (Competition $c) => $c->type === CompetitionType::League && ! $c->isBackyard())
            ->sortBy('tier')->filter(fn (Competition $c) => $of($c)->isNotEmpty())->values();
        if ($league = self::leagueHit($leagues, $of, $matchday)) {
            $hits[] = $league;
        }

        foreach ($competitions->where('type', CompetitionType::Legends) as $legends) {
            $places = self::places($legends, $matchday);
            $best = self::best($of($legends), fn (Fixture $f) => ($places[$f->home_entry_id]['place'] ?? 99) + ($places[$f->away_entry_id]['place'] ?? 99));
            if ($best) {
                $hits[] = self::row($legends, $best, self::placeNote($places, $best->home_entry_id, $matchday), self::placeNote($places, $best->away_entry_id, $matchday));
            }
        }

        foreach ($competitions->where('type', CompetitionType::Cup) as $cup) {
            $best = self::best($of($cup), fn (Fixture $f) => (self::team($f->home)->position ?? 0) + (self::team($f->away)->position ?? 0));
            if ($best) {
                $hits[] = self::row($cup, $best, '#'.self::team($best->home)?->position, '#'.self::team($best->away)?->position, $cup->type->stageLabel($matchday->number));
            }
        }

        array_push($hits, ...self::europeanHits($competitions->filter(fn (Competition $c) => $c->type->isEuropean()), $of, $matchday));

        if ($friendly = self::friendlyHit($matchday)) {
            $hits[] = $friendly;
        }

        // Parzysta liczba hitów (07.12.2026): grafika ma rzędy po dwa, więc przy nieparzystej (od 3) dochodzi
        // drugi mecz ligowy: najciekawszy z pozostałych, od Ekstraklasy w dół, zaraz po pierwszym hicie ligowym.
        if (count($hits) >= 3 && count($hits) % 2 === 1 && ($extra = self::extraLeagueHit($leagues, $of, $matchday, $hits))) {
            $at = $league ? 1 : 0;
            array_splice($hits, $at, 0, [$extra]);
        }

        return self::withChances($hits, $matchday);
    }

    /** Ile ostatnich rozliczonych kolejek bierze się do szans na wygraną w hitach kolejki. */
    public const CHANCE_MATCHDAYS = 5;

    /**
     * Szanse na wygraną w hitach kolejki (11.12.2026): średnie ataku (TeamScore offense) i obrony (defense_bonus) każdego
     * zespołu w meczach z ostatnich CHANCE_MATCHDAYS rozliczonych kolejek przed tą; oczekiwane gole = atak minus obrona
     * rywala (jak Scoring::goals), a z nich rozkład Poissona: procent wygranej
     * gospodarza i gościa (reszta to remis). Bez meczów w tych kolejkach zespół nie ma szansy (null).
     *
     * @param  list<array<string, mixed>>  $hits
     * @return list<array<string, mixed>>
     */
    private static function withChances(array $hits, Matchday $matchday): array
    {
        if ($hits === []) {
            return $hits;
        }
        $kickoff = $matchday->kickoff_at ?? now();
        $ids = TeamScore::query()
            ->join('matchdays', 'matchdays.id', '=', 'team_scores.matchday_id')
            ->where('matchdays.kickoff_at', '<', $kickoff)
            ->groupBy('team_scores.matchday_id', 'matchdays.kickoff_at')
            ->orderByDesc('matchdays.kickoff_at')
            ->limit(self::CHANCE_MATCHDAYS)
            ->pluck('team_scores.matchday_id')->all();

        $users = [];
        $bots = [];
        foreach ($hits as $hit) {
            foreach (['home', 'away'] as $side) {
                if (! empty($hit[$side.'_bot_id'])) {
                    $bots[] = (int) $hit[$side.'_bot_id'];
                } elseif (! empty($hit[$side.'_user'])) {
                    $users[] = (int) $hit[$side.'_user'];
                }
            }
        }

        $averages = [];
        if ($ids !== []) {
            $rows = TeamScore::whereIn('matchday_id', $ids)
                ->where(fn ($q) => $q->whereIn('user_id', $users ?: [0])->orWhereIn('bot_id', $bots ?: [0]))
                ->groupBy('user_id', 'bot_id')
                ->selectRaw('user_id, bot_id, avg(offense) as goals, avg(defense_bonus) as defense')
                ->toBase()->get();
            foreach ($rows as $row) {
                $averages[$row->user_id ? 'u'.$row->user_id : 'b'.$row->bot_id] = [(float) $row->goals, (float) $row->defense];
            }
        }

        $average = function (array $hit, string $side) use ($averages): ?array {
            $key = ! empty($hit[$side.'_bot_id']) ? 'b'.$hit[$side.'_bot_id'] : 'u'.($hit[$side.'_user'] ?? 0);

            return $averages[$key] ?? null;
        };

        foreach ($hits as &$hit) {
            $home = $average($hit, 'home');
            $away = $average($hit, 'away');
            // Gole jak w grze (Scoring::goals): atak minus obrona rywala, tu na średnich.
            [$hit['home_chance'], $hit['away_chance']] = $home !== null && $away !== null
                ? self::chances($home[0] - $away[1], $away[0] - $home[1]) : [null, null];
        }
        unset($hit);

        return $hits;
    }

    /**
     * Procent wygranej gospodarza i gościa z rozkładu Poissona średnich goli (najmniej 0,2, żeby zero nie dawało pewności).
     *
     * @return array{0: int, 1: int}
     */
    public static function chances(float $home, float $away): array
    {
        $pmf = function (float $lambda): array {
            $lambda = max(0.2, $lambda);
            $out = [];
            $p = exp(-$lambda);
            for ($k = 0; $k <= 15; $k++) {
                $out[$k] = $p;
                $p *= $lambda / ($k + 1);
            }

            return $out;
        };
        $h = $pmf($home);
        $a = $pmf($away);
        $win = 0.0;
        $loss = 0.0;
        foreach ($h as $i => $ph) {
            foreach ($a as $j => $pa) {
                if ($i > $j) {
                    $win += $ph * $pa;
                } elseif ($i < $j) {
                    $loss += $ph * $pa;
                }
            }
        }

        return [(int) round($win * 100), (int) round($loss * 100)];
    }

    /**
     * Pojedynek kolejki na stronę główną (09.12.2026): hit ligowy z grafiki „Hity kolejki” (para 1-2 albo 1-3 ludzi
     * od Ekstraklasy w dół, inaczej najciekawszy mecz najwyższej ligi) z wynikiem, gdy już jest.
     *
     * @return array{key: string, competition: string, home: string, away: string, home_note: string, away_note: string, home_user: int|null, away_user: int|null, home_bot: bool, away_bot: bool, fixture_id: int, home_goals: int|null, away_goals: int|null}|null
     */
    public static function duel(Matchday $matchday): ?array
    {
        $competitions = Competition::where('season_id', $matchday->season_id)->where('division', 0)->get();
        $fixtures = Fixture::whereIn('competition_id', $competitions->modelKeys())->where('round', $matchday->number)
            ->whereNotNull('home_entry_id')->whereNotNull('away_entry_id')
            ->with(['home.seasonTeam.user:id,name,team_name', 'home.seasonTeam.bot:id,name', 'away.seasonTeam.user:id,name,team_name', 'away.seasonTeam.bot:id,name'])
            ->get()
            ->filter(fn (Fixture $f) => self::team($f->home) && self::team($f->away))
            ->groupBy('competition_id');
        $leagues = $competitions->filter(fn (Competition $c) => $c->type === CompetitionType::League && ! $c->isBackyard())
            ->sortBy('tier')->filter(fn (Competition $c) => $fixtures->get($c->id, collect())->isNotEmpty())->values();
        $hit = self::leagueHit($leagues, fn (Competition $c) => $fixtures->get($c->id, collect()), $matchday);
        if ($hit === null || ! isset($hit['fixture_id'])) {
            return null;
        }
        $fixture = Fixture::find($hit['fixture_id']);

        return [
            'key' => $hit['key'],
            'competition' => $hit['competition'],
            'home' => $hit['home'],
            'away' => $hit['away'],
            'home_note' => $hit['home_note'],
            'away_note' => $hit['away_note'],
            'home_user' => $hit['home_user'] ?? null,
            'away_user' => $hit['away_user'] ?? null,
            'home_bot' => $hit['home_bot'] ?? false,
            'away_bot' => $hit['away_bot'] ?? false,
            'fixture_id' => $hit['fixture_id'],
            'home_goals' => $fixture?->home_goals,
            'away_goals' => $fixture?->away_goals,
        ];
    }

    /**
     * Dodatkowy hit ligowy: najciekawsza para (ludzie przed botami) najwyższej ligi, w której jest mecz spoza hitów.
     *
     * @param  Collection<int, Competition>  $leagues  od najwyższej
     * @param  Closure(Competition): Collection<int, Fixture>  $of
     * @param  list<array{key: string, competition: string, home: string, away: string, home_note: string, away_note: string, home_user?: int|null, away_user?: int|null, home_bot?: bool, away_bot?: bool, fixture_id?: int, home_bot_id?: int|null, away_bot_id?: int|null}>  $hits
     * @return array{key: string, competition: string, home: string, away: string, home_note: string, away_note: string, home_user?: int|null, away_user?: int|null, home_bot?: bool, away_bot?: bool, fixture_id?: int, home_bot_id?: int|null, away_bot_id?: int|null}|null
     */
    private static function extraLeagueHit(Collection $leagues, Closure $of, Matchday $matchday, array $hits): ?array
    {
        $taken = array_map(fn (array $hit) => $hit['home'].'|'.$hit['away'], $hits);
        foreach ($leagues as $league) {
            $places = self::places($league, $matchday);
            $free = $of($league)->reject(fn (Fixture $f) => in_array(self::team($f->home)?->name.'|'.self::team($f->away)?->name, $taken, true));
            $best = self::best($free, fn (Fixture $f) => self::pairScore($places, $f));
            if ($best) {
                return self::row($league, $best, self::placeNote($places, $best->home_entry_id, $matchday), self::placeNote($places, $best->away_entry_id, $matchday));
            }
        }

        return null;
    }

    /**
     * Liga: para ludzi 1-2 w Ekstraklasie albo kolejnej lidze, potem para 1-3, a w ostateczności
     * najciekawszy mecz najwyższej ligi (miejsca i różnica punktów, ludzie przed botami).
     *
     * @param  Collection<int, Competition>  $leagues  od najwyższej
     * @param  Closure(Competition): Collection<int, Fixture>  $of
     * @return array{key: string, competition: string, home: string, away: string, home_note: string, away_note: string, home_user?: int|null, away_user?: int|null, home_bot?: bool, away_bot?: bool, fixture_id?: int, home_bot_id?: int|null, away_bot_id?: int|null}|null
     */
    private static function leagueHit(Collection $leagues, Closure $of, Matchday $matchday): ?array
    {
        if ($leagues->isEmpty()) {
            return null;
        }

        $tables = [];
        foreach ([[1, 2], [1, 3]] as $pair) {
            foreach ($leagues as $league) {
                $places = $tables[$league->id] ??= self::places($league, $matchday);
                $found = $of($league)->first(function (Fixture $f) use ($places, $pair) {
                    $both = [$places[$f->home_entry_id]['place'] ?? 0, $places[$f->away_entry_id]['place'] ?? 0];
                    sort($both);

                    return $both === $pair && self::bots($f) === 0;
                });
                if ($found) {
                    return self::row($league, $found, self::placeNote($places, $found->home_entry_id, $matchday), self::placeNote($places, $found->away_entry_id, $matchday));
                }
            }
        }

        $top = $leagues->first();
        $places = $tables[$top->id];
        $best = self::best($of($top), fn (Fixture $f) => self::pairScore($places, $f));

        return $best ? self::row($top, $best, self::placeNote($places, $best->home_entry_id, $matchday), self::placeNote($places, $best->away_entry_id, $matchday)) : null;
    }

    /**
     * Puchary europejskie: najciekawsza para każdego pucharu (w kolejności LM, LE, LK), a resztę miejsc
     * (do EUROPEAN_HITS) dopełniają najciekawsze z pozostałych par wszystkich pucharów.
     *
     * @param  Collection<int, Competition>  $cups
     * @param  Closure(Competition): Collection<int, Fixture>  $of
     * @return list<array{key: string, competition: string, home: string, away: string, home_note: string, away_note: string, home_user?: int|null, away_user?: int|null, home_bot?: bool, away_bot?: bool, fixture_id?: int, home_bot_id?: int|null, away_bot_id?: int|null}>
     */
    private static function europeanHits(Collection $cups, Closure $of, Matchday $matchday): array
    {
        $round = $matchday->number;
        $candidates = [];
        foreach ($cups->sortBy(fn (Competition $c) => CompetitionColors::rank($c->trophyKey())) as $cup) {
            $fixtures = $of($cup);
            if ($fixtures->isEmpty()) {
                continue;
            }

            $places = [];
            $group = EuropeanCup::isGroupRound($round);
            // Faza pucharowa (11.12.2026): numer na liście po wyjściu z grup (miejsce w drabince, EuropeanCup::knockoutSeats).
            $seatOf = $group ? [] : array_flip(EuropeanCup::knockoutSeats($cup));
            if ($group) {
                // Miejsca w grupach przed tą kolejką.
                $seeds = $cup->entries()->pluck('seed', 'id');
                foreach (EuropeanCup::GROUPS as $letter) {
                    $ids = $seeds->filter(fn (int $seed) => EuropeanCup::groupOf($seed) === $letter)->keys()->all();
                    foreach (Standings::for($cup, $ids, $round - 1)->values() as $i => $row) {
                        $places[$row['entry_id']] = ['place' => $i + 1, 'points' => $row['points'], 'group' => $letter];
                    }
                }
            }

            foreach ($fixtures as $fixture) {
                $score = $group ? self::pairScore($places, $fixture) : (int) $fixture->home_seat + (int) $fixture->away_seat;
                $note = fn (int $entryId) => $group
                    ? ($round > 1 && isset($places[$entryId]) ? $places[$entryId]['group'].$places[$entryId]['place'] : '')
                    : (isset($seatOf[$entryId]) ? '#'.$seatOf[$entryId] : '');
                $candidates[] = [
                    'cup' => $cup->id,
                    'order' => [self::bots($fixture), $score, CompetitionColors::rank($cup->trophyKey())],
                    'row' => self::row($cup, $fixture, $note((int) $fixture->home_entry_id), $note((int) $fixture->away_entry_id), $group ? '' : $cup->type->stageLabel($round)),
                ];
            }
        }

        usort($candidates, fn (array $a, array $b) => $a['order'] <=> $b['order']);

        $picked = [];
        foreach ($candidates as $i => $candidate) {
            if (! isset($picked[$candidate['cup']])) {
                $picked[$candidate['cup']] = $i;
            }
        }
        foreach (array_keys($candidates) as $i) {
            if (count($picked) >= self::EUROPEAN_HITS) {
                break;
            }
            if (! in_array($i, $picked, true)) {
                $picked['extra'.$i] = $i;
            }
        }
        $picked = array_slice($picked, 0, self::EUROPEAN_HITS, true);

        // Na grafice w kolejności rozgrywek (LM, LE, LK), w obrębie pucharu od najciekawszej pary.
        usort($picked, fn (int $a, int $b) => [$candidates[$a]['order'][2], $a] <=> [$candidates[$b]['order'][2], $b]);

        return array_map(fn (int $i) => $candidates[$i]['row'], $picked);
    }

    /**
     * Sparing kolejki: przyjęty, dwóch graczy, z najmniejszą sumą miejsc na liście zespołów sezonu.
     *
     * @return array{key: string, competition: string, home: string, away: string, home_note: string, away_note: string, home_user?: int|null, away_user?: int|null, home_bot?: bool, away_bot?: bool, fixture_id?: int, home_bot_id?: int|null, away_bot_id?: int|null}|null
     */
    private static function friendlyHit(Matchday $matchday): ?array
    {
        if (! Friendlies::on()) {
            return null;
        }

        $friendlies = Friendly::where('matchday_id', $matchday->id)->where('status', Friendly::ACCEPTED)->whereNotNull('opponent_id')
            ->with(['challenger:id,name,team_name', 'opponent:id,name,team_name'])->get();
        if ($friendlies->isEmpty()) {
            return null;
        }

        $positions = SeasonTeam::where('season_id', $matchday->season_id)
            ->whereIn('user_id', $friendlies->pluck('challenger_id')->merge($friendlies->pluck('opponent_id'))->unique()->all())
            ->pluck('position', 'user_id');
        $position = fn (?int $userId) => (int) ($positions[$userId] ?? 0);
        $rank = fn (?int $userId) => $position($userId) ?: 100000;

        $best = $friendlies->sortBy(fn (Friendly $f) => [$rank($f->challenger_id) + $rank($f->opponent_id), $f->id])->first();
        // Numer na liście sezonu z bieżących wyników, czyli taki, jaki byłby po zakończeniu sezonu teraz (FriendlyPairing::rank).
        $list = FriendlyPairing::rank($matchday->season_id);
        $note = fn (?int $userId) => isset($list[$userId]) ? '#'.$list[$userId] : '';

        return [
            'key' => Friendlies::COLORS,
            'competition' => __('Friendly'),
            'home' => Friendlies::teamName($best->challenger),
            'away' => Friendlies::teamName($best->opponent),
            'home_note' => $note($best->challenger_id),
            'away_note' => $note($best->opponent_id),
            'home_user' => $best->challenger_id,
            'away_user' => $best->opponent_id,
        ];
    }

    /**
     * Miejsca w tabeli rozgrywek przed tą kolejką: id wpisu => miejsce i punkty.
     *
     * @return array<int, array{place: int, points: int}>
     */
    private static function places(Competition $competition, Matchday $matchday): array
    {
        $places = [];
        foreach (Standings::for($competition, null, $matchday->number - 1)->values() as $i => $row) {
            $places[$row['entry_id']] = ['place' => $i + 1, 'points' => $row['points']];
        }

        return $places;
    }

    /**
     * Miejsce zespołu („1.”) na grafice; w 1. kolejce tabela jeszcze nic nie mówi.
     *
     * @param  array<int, array{place: int, points: int}>  $places
     */
    private static function placeNote(array $places, ?int $entryId, Matchday $matchday): string
    {
        return $matchday->number > 1 && isset($places[$entryId]) ? $places[$entryId]['place'].'.' : '';
    }

    /**
     * Ciekawość meczu ligowego: suma miejsc i różnica punktów (mniej = ciekawiej).
     *
     * @param  array<int, array{place: int, points: int}>  $places
     */
    private static function pairScore(array $places, Fixture $fixture): int
    {
        $home = $places[$fixture->home_entry_id] ?? ['place' => 99, 'points' => 0];
        $away = $places[$fixture->away_entry_id] ?? ['place' => 99, 'points' => 0];

        return $home['place'] + $away['place'] + abs($home['points'] - $away['points']);
    }

    /**
     * Najciekawszy mecz: najpierw pary ludzi, potem z jednym botem, na końcu same boty; dalej według $score (mniej = lepiej).
     *
     * @param  Collection<int, Fixture>  $fixtures
     */
    private static function best(Collection $fixtures, Closure $score): ?Fixture
    {
        return $fixtures->sortBy(fn (Fixture $f) => [self::bots($f), $score($f), $f->id])->first();
    }

    /** Ile botów gra w meczu (0-2). */
    private static function bots(Fixture $fixture): int
    {
        return (int) (self::team($fixture->home)?->user_id === null) + (int) (self::team($fixture->away)?->user_id === null);
    }

    /** Zespół wpisu w rozgrywkach (albo dorobku kolejki); relacje bez typów generycznych, więc sprawdzamy klasę. */
    private static function team(mixed $model): ?SeasonTeam
    {
        $team = ($model instanceof CompetitionEntry || $model instanceof TeamScore) ? $model->seasonTeam : null;

        return $team instanceof SeasonTeam ? $team : null;
    }

    /** @return array{key: string, competition: string, home: string, away: string, home_note: string, away_note: string, home_user?: int|null, away_user?: int|null, home_bot?: bool, away_bot?: bool, fixture_id?: int, home_bot_id?: int|null, away_bot_id?: int|null} */
    private static function row(Competition $competition, Fixture $fixture, string $homeNote, string $awayNote, string $stage = ''): array
    {
        return [
            'key' => $competition->trophyKey(),
            'competition' => trim($competition->name.($stage !== '' ? ' · '.$stage : '')),
            'home' => (string) self::team($fixture->home)?->name,
            'away' => (string) self::team($fixture->away)?->name,
            'home_note' => $homeNote,
            'away_note' => $awayNote,
            // Herby na grafice (09.12.2026): gracz po id, bot wspólnym herbem botów.
            'home_user' => self::team($fixture->home)?->user_id,
            'away_user' => self::team($fixture->away)?->user_id,
            'home_bot' => self::team($fixture->home)?->user_id === null,
            'away_bot' => self::team($fixture->away)?->user_id === null,
            'home_bot_id' => self::team($fixture->home)?->user_id === null ? self::team($fixture->home)?->bot_id : null,
            'away_bot_id' => self::team($fixture->away)?->user_id === null ? self::team($fixture->away)?->bot_id : null,
            'fixture_id' => (int) $fixture->id,
        ];
    }

    /**
     * Najwięcej goli w kolejce (liga): trzy zespoły graczy z największym atakiem.
     *
     * @return list<array{name: string, goals: int, user_id: int|null}>
     */
    public static function scorers(Matchday $matchday): array
    {
        return array_values(TeamScore::where('matchday_id', $matchday->id)
            ->where('score_set', CompetitionType::League->value)
            ->whereNotNull('user_id')
            ->with(['seasonTeam.user:id,name,team_name', 'seasonTeam.bot:id,name'])
            ->orderByDesc('offense')
            ->orderBy('tip_order')
            ->limit(3)
            ->get()
            ->map(fn (TeamScore $s) => ['name' => (string) self::team($s)?->name, 'goals' => $s->offense, 'user_id' => self::team($s)?->user_id])
            ->all());
    }

    /**
     * „Pod prąd”: wynik, którego zwycięzcę typowała mniejszość, i gracze, którzy trafili go dokładnie
     * (albo choć zwycięzcę). Null, gdy nie było niespodzianki albo meczu jeszcze nie rozliczono.
     *
     * @return array{percent: int, outcome: string, exact: bool, names: list<string>, more: int}|null
     */
    public static function against(Matchday $matchday): ?array
    {
        $lech = $matchday->lech_goals;
        $rival = $matchday->opponent_goals;
        if ($lech === null || $rival === null) {
            return null;
        }

        $tips = Tip::where('matchday_id', $matchday->id)
            ->join('users', 'users.id', '=', 'tips.user_id')
            ->get(['tips.lech_goals', 'tips.opponent_goals', 'tips.save_order', 'users.team_name', 'users.name']);
        if ($tips->isEmpty()) {
            return null;
        }

        $scored = $tips->map(fn (Tip $t) => ['tip' => $t] + Scoring::tip($t->lech_goals, $t->opponent_goals, $lech, $rival));
        $outcomeHits = $scored->where('outcome', true);
        $percent = (int) round($outcomeHits->count() * 100 / $tips->count());
        if ($outcomeHits->isEmpty() || $percent > self::AGAINST_PERCENT) {
            return null;
        }

        $exact = $scored->where('exact', true);
        $winners = ($exact->isNotEmpty() ? $exact : $outcomeHits)->sortBy(fn ($s) => $s['tip']->save_order);
        $names = $winners->map(fn (array $s) => (string) ($s['tip']->getAttribute('team_name') ?: $s['tip']->getAttribute('name')))->values();

        $diff = $lech <=> $rival;
        $outcome = match ($diff) {
            0 => __('a draw'),
            1 => __('a win for :team', ['team' => config('club.short_name')]),
            default => __('a win for :team', ['team' => $matchday->opponent]),
        };

        return [
            'percent' => $percent,
            'outcome' => (string) $outcome,
            'exact' => $exact->isNotEmpty(),
            'names' => array_values($names->take(self::NAMES)->all()),
            'more' => max(0, $names->count() - self::NAMES),
        ];
    }

    /**
     * Liderzy wyścigu o nagrody indywidualne: nagroda => [etykieta, zespół, wartość z jednostką].
     *
     * @return list<array{label: string, name: string, value: string, user_id: int|null, bot: bool}>
     */
    public static function awardLeaders(Season $season): array
    {
        $leaders = [];
        foreach (AwardRace::meta() as $award => $meta) {
            $first = AwardRace::ranking($season, $award)[0] ?? null;
            // Fair Play: lider to pierwszy w klasyfikacji (mniej = lepiej, także 0), reszta nagród od 1 punktu.
            if ($first && $first['rank'] !== null && ($award === 'fair_play' || (int) $first['value'] > 0)) {
                $leaders[] = ['label' => $meta['label'], 'name' => (string) $first['name'], 'value' => AwardRace::show($award, $first['value']).' '.$meta['unit'], 'user_id' => $first['user_id'] ?? null, 'bot' => (bool) ($first['bot'] ?? false)];
            }
        }

        return $leaders;
    }

    /**
     * Puchary europejskie po fazie grupowej (09.12.2026, grafiki po kolejce 5): dla każdych rozgrywek pary 1/8 finału
     * (z miejscem w grupie, np. „A1 – D4”) i zespoły, które odpadły (miejsca 5 i 6 w grupach). Puste, dopóki drabinka
     * nie jest rozlosowana (EuropeanCup::drawKnockout po przeliczeniu ostatniej kolejki grupowej).
     *
     * @return list<array{name: string, key: string, pairs: list<array{0: string, 1: string, 2: string, 3: string}>, out: list<array{0: string, 1: string}>}>
     */
    public static function europeanKnockout(Matchday $matchday): array
    {
        $competitions = Competition::where('season_id', $matchday->season_id)
            ->whereIn('type', array_map(fn (CompetitionType $t) => $t->value, array_filter(CompetitionType::cases(), fn (CompetitionType $t) => $t->isEuropean())))
            ->get();
        $out = [];
        foreach ($competitions as $competition) {
            $fixtures = Fixture::where('competition_id', $competition->id)->where('round', EuropeanCup::GROUP_ROUNDS + 1)
                ->whereNotNull('home_entry_id')->orderBy('home_seat')->get();
            if ($fixtures->isEmpty()) {
                continue;
            }
            // Miejsce w grupie każdego wpisu: „A1” … „D6”, i nazwy drużyn.
            $where = [];
            $names = [];
            foreach (EuropeanCup::groupTables($competition) as $group => $table) {
                foreach ($table->values() as $i => $row) {
                    $where[(int) $row['entry_id']] = $group.($i + 1);
                    $names[(int) $row['entry_id']] = (string) $row['team']->name;
                }
            }
            $pairs = [];
            foreach ($fixtures as $fx) {
                $home = (int) $fx->home_entry_id;
                $away = (int) $fx->away_entry_id;
                $pairs[] = [$names[$home] ?? '?', $where[$home] ?? '', $names[$away] ?? '?', $where[$away] ?? ''];
            }
            $gone = CompetitionEntry::where('competition_id', $competition->id)->where('eliminated_round', EuropeanCup::GROUP_ROUNDS)->pluck('id')
                ->map(fn ($id) => [(string) ($names[(int) $id] ?? '?'), (string) ($where[(int) $id] ?? '')])
                ->sortBy(fn (array $row) => $row[1])
                ->values()
                ->all();
            $out[] = [
                'name' => $competition->name ?: $competition->type->label(),
                'key' => $competition->trophyKey(),
                'pairs' => $pairs,
                'out' => array_values($gone),
            ];
        }

        return $out;
    }

    /**
     * Najbardziej doświadczone kadry (09.12.2026): drużyny graczy (bez botów) z największą sumą doświadczenia
     * zawodników Lecha zebranego w klubie (ze wszystkich sezonów, jak Squad::clubExperience) i liczbą tych zawodników.
     *
     * @return list<array{team: string, user_id: int, total: float, players: int}>
     */
    public static function experiencedTeams(int $limit = 8): array
    {
        $rows = DB::table('designated_players')
            ->join('users', 'users.id', '=', 'designated_players.user_id')
            ->whereNotNull('designated_players.user_id')
            ->groupBy('designated_players.user_id', 'users.team_name', 'users.name')
            ->selectRaw('designated_players.user_id, users.team_name, users.name, SUM(designated_players.experience * designated_players.matches) as total, COUNT(DISTINCT CASE WHEN designated_players.experience * designated_players.matches > 0 THEN designated_players.lech_player_id END) as players')
            ->havingRaw('SUM(designated_players.experience * designated_players.matches) > 0')
            ->orderByDesc('total')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => [
                'team' => (string) ($row->team_name ?: $row->name),
                'user_id' => (int) $row->user_id,
                'total' => round((float) $row->total, 1),
                'players' => (int) $row->players,
            ])
            ->values()
            ->all();

        return array_values($rows);
    }
}
