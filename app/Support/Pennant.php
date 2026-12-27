<?php

namespace App\Support;

use App\Enums\CompetitionType;
use App\Enums\MatchdayStatus;
use App\Enums\RoleName;
use App\Enums\SeasonStatus;
use App\Models\Competition;
use App\Models\CompetitionEntry;
use App\Models\Fixture;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\TeamScore;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Niebieski proporzec (27.12.2026, moduł Modules::PENNANT): kibicowska fana w kratę, która wędruje między drużynami.
 *
 * Zasady (decyzje MolaQ, 27.12.2026):
 *  - Start: proporzec ma drużyna gracza o id 1 (albo ostatni posiadacz z poprzedniego sezonu, bo proporzec przechodzi
 *    z sezonu na sezon). W 1. kolejce sezonu broni go w meczu ligowym, jeśli gra w lidze z człowiekiem.
 *  - Każda kolejka: losujemy jeden mecz posiadacza z tej kolejki ze wszystkich rozgrywek (liga, puchary, Liga Legend),
 *    bez meczów z botami i bez wolnego losu, z wagami rozgrywek z panelu (domyślnie puchary i Liga Legend
 *    ×4, liga ×1). W Lidze Legend tylko mecz z rywalem bezpośrednio niżej w tabeli, ostatni gra z liderem. Losowanie jest powtarzalne (ziarno: sezon, kolejka, posiadacz, mecz Lecha w kolejce) i zapisane, więc
 *    przeliczenie wstecz nie zmienia meczów rozegranych kolejek. Zmiana w kalendarzu gry (inny mecz Lecha w kolejce)
 *    losuje mecz najbliższej kolejki od nowa. Bez meczu z człowiekiem: kolejka bez obrony (rest).
 *  - Wygrana albo remis = obrona (defended), porażka = proporzec bierze zwycięzca (captured). W pucharze rozstrzygniętym
 *    czasem typu decyduje zwycięzca meczu (winner_entry_id).
 *  - Posiadacz przestał grać miejscem (Inactive, ban, odejście, bot przejął miejsce): walkower (walkover), proporzec
 *    bierze rywal z wylosowanego meczu. Bez rywala-człowieka wraca do poprzedniego posiadacza.
 *  - Kolejka z proporcem = kolejka zakończona jako posiadacz po obronie, przejęciu albo walkowerze (bez „rest”).
 *    Trofeum przechodnie ma gracz z największą łączną liczbą kolejek w sezonie; remis zostaje u tego, kto był pierwszy.
 *    Kolejki zbanowanych się nie liczą.
 *
 * Historia leży w pennant_rounds i liczy się od nowa w całości (rebuild) po każdym przeliczeniu kolejki
 * (RecalcSteps), poleceniem pennant:rebuild albo sama przy pierwszym odczycie (np. zaraz po wdrożeniu).
 *
 * @phpstan-type PennantState array{season_id: int, holder_team_id: int, holder_user_id: int, since: int, rounds: int, stake_fixture_id: int|null, stake_number: int|null, record_user_id: int|null, record_rounds: int}
 */
final class Pennant
{
    public const PENDING = 'pending';

    public const DEFENDED = 'defended';

    public const CAPTURED = 'captured';

    public const WALKOVER = 'walkover';

    public const REST = 'rest';

    /** Wyniki, po których posiadacz kończy kolejkę z proporcem (liczą się do trofeum przechodniego). */
    public const COUNTED = [self::DEFENDED, self::CAPTURED, self::WALKOVER];

    /** Gracz, który ma proporzec na start pierwszego sezonu. */
    public const FIRST_HOLDER_USER_ID = 1;

    /** Trofeum przechodnie (złote koziołki, na wyświetlaczu liczba kolejek) i pamiątka (srebrne, liczba dni). */
    public const TROPHY = 'pennant';

    public const KEEPSAKE = 'pennant_keepsake';

    /**
     * Okienko wyświetlacza na domyślnych grafikach trofeów (database/seeders/trophies): lewo, góra, szerokość, wysokość
     * w procentach obrazka. Inna grafika wgrana w panelu Hall of Fame potrzebuje tych samych proporcji.
     */
    public const DISPLAY = [
        self::TROPHY => [27.1, 78.0, 45.9, 10.4],
        self::KEEPSAKE => [26.9, 82.0, 46.3, 9.6],
    ];

    /** Domyślne wagi losowania meczu o proporzec (MolaQ, 27.12.2026: liga ×1, puchary i Liga Legend ×4). */
    public const DEFAULT_WEIGHTS = ['league' => 1, 'cup' => 4, 'european' => 4, 'legends' => 4];

    /** Domyślne barwy fany: niebieski klubu i biały. */
    public const DEFAULT_COLORS = ['#0b4ea2', '#ffffff'];

    private const CACHE = 'pennant.state';

    /** @var PennantState|false|null stan w pamięci na czas żądania (false = brak) */
    private static array|false|null $state = null;

    /** @var list<string>|null */
    private static ?array $colors = null;

    /** @var array<string, string> gotowe SVG fany (rozmiar => kod) */
    private static array $svg = [];

    public static function enabled(): bool
    {
        return Modules::enabled(Modules::PENNANT);
    }

    /* ------------------------------------------------------------------
     | Odczyt
     * ----------------------------------------------------------------*/

    /**
     * Stan bieżącego sezonu albo null (moduł wyłączony, brak sezonu albo posiadacza).
     *
     * @return PennantState|null
     */
    public static function state(): ?array
    {
        if (! self::enabled()) {
            return null;
        }
        if (self::$state === null) {
            try {
                /** @var PennantState|false $value */
                $value = Cache::remember(self::CACHE, 600, fn () => self::compute() ?? false);
                self::$state = $value;
            } catch (Throwable $e) {
                report($e);
                self::$state = false;
            }
        }

        return self::$state ?: null;
    }

    /** Id gracza, który ma teraz proporzec, albo null. */
    public static function holderUserId(): ?int
    {
        return self::state()['holder_user_id'] ?? null;
    }

    /**
     * Czy ten zespół (SeasonTeam, User albo samo id gracza) ma teraz proporzec? Bot nigdy go nie ma.
     */
    public static function holds(mixed $team, ?int $userId = null, bool $bot = false): bool
    {
        $holder = self::holderUserId();
        if ($holder === null || $bot) {
            return false;
        }
        $id = match (true) {
            $team instanceof SeasonTeam => $team->user_id,
            $team instanceof User => (int) $team->getKey(),
            default => $userId,
        };

        return $id !== null && (int) $id === $holder;
    }

    /** Czy to mecz o proporzec (wylosowany mecz posiadacza w najbliższej kolejce)? */
    public static function isStake(?int $fixtureId): bool
    {
        // Od 27.12.2026 krata zostaje też na rozegranych meczach o proporzec (obroniony albo przejęty), nie tylko na najbliższym.
        return $fixtureId !== null && isset(self::stakes()[$fixtureId]);
    }

    /** @var array<int, true>|null */
    private static ?array $stakes = null;

    /**
     * Id meczów o proporzec ze wszystkich sezonów: rozegrane (obrona albo przejęcie) i najbliższy do rozegrania.
     *
     * @return array<int, true>
     */
    private static function stakes(): array
    {
        if (self::$stakes === null) {
            self::$stakes = [];
            if (self::state() !== null) {
                try {
                    /** @var list<int> $ids */
                    $ids = Cache::remember(self::CACHE.'.stakes', 600, fn () => DB::table('pennant_rounds')
                        ->whereIn('outcome', [self::PENDING, self::DEFENDED, self::CAPTURED])->whereNotNull('fixture_id')
                        ->pluck('fixture_id')->map(fn ($id) => (int) $id)->values()->all());
                    self::$stakes = array_fill_keys($ids, true);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }

        return self::$stakes;
    }

    /** Klasa CSS meczu o proporzec (krata w tle) albo pusty tekst. */
    public static function stakeClass(?int $fixtureId): string
    {
        return self::isStake($fixtureId) ? 'pennant-stake' : '';
    }

    /**
     * Historia sezonu po kolejkach (do strony proporca i profilu drużyny).
     *
     * @return Collection<int, \stdClass>
     */
    public static function history(int $seasonId): Collection
    {
        return DB::table('pennant_rounds')->where('season_id', $seasonId)->orderBy('number')->get();
    }

    /**
     * Kolejki z proporcem w sezonie: gracz => liczba, od najwięcej (zbanowani pominięci).
     *
     * @return array<int, int>
     */
    public static function ranking(int $seasonId): array
    {
        return self::tally(self::history($seasonId), self::bannedIds())['counts'];
    }

    /* ------------------------------------------------------------------
     | Przeliczenie
     * ----------------------------------------------------------------*/

    /**
     * Stan z bazy; brakujące losowanie najbliższej kolejki (albo brak historii po wdrożeniu) liczy przy okazji.
     *
     * @return PennantState|null
     */
    private static function compute(): ?array
    {
        if (! Schema::hasTable('pennant_rounds')) {
            return null;
        }
        $season = Season::current();
        if ($season === null) {
            return null;
        }

        $next = self::nextMatchday($season);
        $rows = self::history($season->id);
        $last = $rows->last();
        $stale = $rows->isEmpty()
            || ($next !== null && ! $rows->contains(fn ($r) => (int) $r->matchday_id === (int) $next->id && $r->outcome === self::PENDING && $r->draw_key === self::drawKey($next)))
            || ($next === null && $last?->outcome === self::PENDING);
        if ($stale) {
            self::rebuild($season, false);
            $rows = self::history($season->id);
            $last = $rows->last();
        }
        if ($last === null) {
            return null;
        }

        $pending = $last->outcome === self::PENDING;
        $holderUser = (int) ($pending ? $last->holder_user_id : $last->new_holder_user_id);
        $holderTeam = (int) ($pending ? $last->holder_team_id : $last->new_holder_team_id);
        if (! $holderUser) {
            return null;
        }

        // Od której kolejki trwa obecne panowanie i ile kolejek posiadacz zebrał w sezonie.
        $since = (int) $rows->first()->number;
        foreach ($rows as $row) {
            if (in_array($row->outcome, [self::CAPTURED, self::WALKOVER], true) && (int) $row->new_holder_user_id === $holderUser) {
                $since = (int) $row->number;
            }
        }
        $tally = self::tally($rows, self::bannedIds());

        return [
            'season_id' => (int) $season->id,
            'holder_team_id' => $holderTeam,
            'holder_user_id' => $holderUser,
            'since' => $since,
            'rounds' => $tally['counts'][$holderUser] ?? 0,
            'stake_fixture_id' => $pending && $last->fixture_id ? (int) $last->fixture_id : null,
            'stake_number' => $pending ? (int) $last->number : null,
            'record_user_id' => $tally['record_user_id'],
            'record_rounds' => $tally['record_rounds'],
        ];
    }

    /**
     * Liczy całą historię sezonu od 1. kolejki: rozegrane kolejki dostają wynik, pierwsza nierozegrana losowanie.
     * Zwraca liczbę zapisanych kolejek.
     */
    public static function rebuild(Season $season, bool $flush = true): int
    {
        $lock = Cache::lock('pennant.rebuild.'.$season->id, 60);
        if (! $lock->get()) {
            return 0;
        }

        try {
            $rows = self::replay($season);
            DB::transaction(function () use ($season, $rows): void {
                DB::table('pennant_rounds')->where('season_id', $season->id)->delete();
                foreach (array_chunk($rows, 200) as $chunk) {
                    DB::table('pennant_rounds')->insert($chunk);
                }
            });
        } finally {
            $lock->release();
        }
        Cache::forget(self::CACHE.'.stakes');
        self::$stakes = null;
        self::$days = null;

        if ($flush) {
            self::forget();
        }

        return count($rows);
    }

    /** Czyści stan w pamięci podręcznej i policzone bloki stron (herby z proporcem w tabelach). */
    public static function forget(): void
    {
        Cache::forget(self::CACHE);
        Cache::forget(self::CACHE.'.stakes');
        self::$state = null;
        self::$stakes = null;
        self::$days = null;
        PageCache::flush();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function replay(Season $season): array
    {
        [$holderTeam, $holderUser] = self::initialHolder($season);
        if (! $holderUser) {
            return [];
        }

        $competitions = Competition::where('season_id', $season->id)->get(['id', 'type'])->keyBy('id');
        /** @var array<int, int> $entryTeam wpis w rozgrywkach => miejsce na liście */
        $entryTeam = CompetitionEntry::whereIn('competition_id', $competitions->keys())->pluck('season_team_id', 'id')->map(fn ($v) => (int) $v)->all();
        $teams = SeasonTeam::where('season_id', $season->id)->get(['id', 'user_id'])->keyBy('id');
        $previous = [];
        $rows = [];
        $now = now();

        $matchdays = Matchday::where('season_id', $season->id)->where('is_draft', false)->orderBy('number')->get(['id', 'number', 'status', 'kickoff_at', 'lech_match_id']);
        // Zapisane losowania: rozegrane kolejki zostają przy swoim meczu (zmiana wag czy wzoru nie przepisuje historii),
        // przyszła kolejka tylko przy tym samym kluczu (ten sam mecz Lecha), inaczej losuje się od nowa.
        $stored = DB::table('pennant_rounds')->where('season_id', $season->id)->get()->keyBy('matchday_id');
        $weights = self::weights();
        $lastPlayed = (int) $matchdays->where('status', MatchdayStatus::Played)->max('number');
        $first = true;
        foreach ($matchdays as $matchday) {
            $played = $matchday->status === MatchdayStatus::Played;
            if (! $played && $matchday->number < $lastPlayed) {
                continue; // przełożony mecz: liczy się w swojej kolejności dopiero po rozegraniu
            }
            // Kto grał miejscem w rozegranej kolejce (Ownership), w przyszłej obecny właściciel.
            $owners = $played
                ? TeamScore::where('matchday_id', $matchday->id)->get(['season_team_id', 'user_id'])->unique('season_team_id')->pluck('user_id', 'season_team_id')->all()
                : [];
            $ownerOf = fn (int $teamId): ?int => array_key_exists($teamId, $owners)
                ? ($owners[$teamId] ? (int) $owners[$teamId] : null)
                : (($u = $teams[$teamId]->user_id ?? null) ? (int) $u : null);

            $entries = array_map('intval', array_keys($entryTeam, $holderTeam, true));
            $fixtures = Fixture::whereIn('competition_id', $competitions->keys())
                ->where('round', $matchday->number)
                ->where(fn ($q) => $q->whereIn('home_entry_id', $entries)->orWhereIn('away_entry_id', $entries))
                ->orderBy('id')
                ->get(['id', 'competition_id', 'home_entry_id', 'away_entry_id', 'home_goals', 'away_goals', 'winner_entry_id']);

            // Mecze z człowiekiem (bez wolnego losu i bez botów).
            $candidates = [];
            foreach ($fixtures as $fixture) {
                if ($fixture->away_entry_id === null) {
                    continue;
                }
                $mine = in_array((int) $fixture->home_entry_id, $entries, true);
                $rivalEntry = (int) ($mine ? $fixture->away_entry_id : $fixture->home_entry_id);
                $rivalTeam = $entryTeam[$rivalEntry] ?? null;
                if ($rivalTeam === null || $rivalTeam === $holderTeam || ($rivalUser = $ownerOf($rivalTeam)) === null) {
                    continue;
                }
                $candidates[] = ['fixture' => $fixture, 'mine' => (int) ($mine ? $fixture->home_entry_id : $fixture->away_entry_id), 'rival_entry' => $rivalEntry, 'rival_team' => $rivalTeam, 'rival_user' => $rivalUser];
            }
            // Liga Legend (MolaQ, 27.12.2026): tylko mecz z rywalem bezpośrednio niżej w tabeli (1-2, 4-5, 8-9).
            // Gospodarz to zespół wyżej, pary idą w kolejności 1-2, 2-3, …, (N-1)-N, 1-N (LegendsLeague::pairs),
            // więc bierzemy pierwszy mecz, w którym posiadacz jest gospodarzem (lider: z 2., nie z ostatnim).
            // Ostatni w tabeli nie jest nigdzie gospodarzem: gra o proporzec z liderem (mecz 1-N, ostatni w kolejności).
            $legendIds = [];
            $legendHome = [];
            foreach ($candidates as $i => $c) {
                if (($competitions[$c['fixture']->competition_id]->type ?? null) === CompetitionType::Legends) {
                    $legendIds[$i] = (int) $c['fixture']->id;
                    if ($c['mine'] === (int) $c['fixture']->home_entry_id) {
                        $legendHome[$i] = (int) $c['fixture']->id;
                    }
                }
            }
            if (count($legendIds) > 1) {
                $keep = $legendHome !== [] ? array_search(min($legendHome), $legendHome, true) : array_search(max($legendIds), $legendIds, true);
                foreach (array_keys($legendIds) as $i) {
                    if ($i !== $keep) {
                        unset($candidates[$i]);
                    }
                }
                $candidates = array_values($candidates);
            }
            // 1. kolejka sezonu: mecz ligowy, jeśli posiadacz gra w lidze z człowiekiem.
            if ($first) {
                $league = array_values(array_filter($candidates, fn ($c) => ($competitions[$c['fixture']->competition_id]->type ?? null) === CompetitionType::League));
                if ($league !== []) {
                    $candidates = $league;
                }
            }
            $key = self::drawKey($matchday);
            $pick = null;
            $saved = $stored->get($matchday->id);
            if ($saved !== null && (int) $saved->holder_user_id === $holderUser && ($played || $saved->draw_key === $key)) {
                foreach ($candidates as $candidate) {
                    if ((int) $candidate['fixture']->id === (int) $saved->fixture_id) {
                        $pick = $candidate;
                    }
                }
            }
            if ($pick === null && $candidates !== []) {
                // Losowanie z wagami rozgrywek (panel): puchary europejskie i Liga Legend częściej, żeby proporzec krążył między ligami.
                $weighted = array_map(fn ($c) => max(0, $weights[self::category($competitions[$c['fixture']->competition_id]->type ?? null)] ?? 1), $candidates);
                $total = array_sum($weighted);
                $roll = crc32('pennant|'.$season->id.'|'.$matchday->number.'|'.$holderUser.'|'.$key);
                if ($total <= 0) {
                    $pick = $candidates[$roll % count($candidates)];
                } else {
                    $roll %= $total;
                    foreach ($candidates as $i => $candidate) {
                        $roll -= $weighted[$i];
                        if ($roll < 0) {
                            $pick = $candidate;
                            break;
                        }
                    }
                }
            }

            $first = false;
            $row = [
                'season_id' => $season->id,
                'matchday_id' => $matchday->id,
                'number' => $matchday->number,
                'holder_team_id' => $holderTeam,
                'holder_user_id' => $holderUser,
                'fixture_id' => $pick ? $pick['fixture']->id : null,
                'draw_key' => $key,
                'challenger_team_id' => $pick['rival_team'] ?? null,
                'challenger_user_id' => $pick['rival_user'] ?? null,
                'outcome' => self::PENDING,
                'new_holder_team_id' => null,
                'new_holder_user_id' => null,
                'played_at' => $matchday->kickoff_at,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if (! $played) {
                $rows[] = $row;
                break;
            }

            [$newTeam, $newUser] = [$holderTeam, $holderUser];
            if ($ownerOf($holderTeam) !== $holderUser) {
                // Posiadacz nie grał już tym miejscem: walkower dla rywala albo powrót do poprzedniego posiadacza.
                $row['outcome'] = self::WALKOVER;
                if ($pick) {
                    [$newTeam, $newUser] = [$pick['rival_team'], $pick['rival_user']];
                } else {
                    [$newTeam, $newUser] = [0, 0];
                    foreach (array_reverse($previous) as [$t, $u]) {
                        if ($u !== $holderUser && $ownerOf($t) === $u) {
                            [$newTeam, $newUser] = [$t, $u];
                            break;
                        }
                    }
                    if (! $newUser) {
                        $row['outcome'] = self::REST; // nikt nie może go przejąć: czeka do następnej kolejki
                        [$newTeam, $newUser] = [$holderTeam, $holderUser];
                    }
                }
            } elseif ($pick === null || $pick['fixture']->home_goals === null || $pick['fixture']->away_goals === null) {
                $row['outcome'] = self::REST;
            } elseif ((int) $pick['fixture']->winner_entry_id === $pick['rival_entry']) {
                $row['outcome'] = self::CAPTURED;
                [$newTeam, $newUser] = [$pick['rival_team'], $pick['rival_user']];
            } else {
                $row['outcome'] = self::DEFENDED;
            }

            $row['new_holder_team_id'] = $newTeam;
            $row['new_holder_user_id'] = $newUser;
            $rows[] = $row;

            if ($newUser !== $holderUser) {
                $previous[] = [$holderTeam, $holderUser];
            }
            [$holderTeam, $holderUser] = [$newTeam, $newUser];
        }

        return $rows;
    }

    /** Klucz losowania kolejki: mecz Lecha w tej kolejce (inny mecz po zmianie w kalendarzu = nowe losowanie). */
    private static function drawKey(Matchday $matchday): string
    {
        return $matchday->lech_match_id ? 'l'.$matchday->lech_match_id : 'm'.$matchday->id;
    }

    /** Grupa rozgrywek do wag losowania: league, cup, european, legends. */
    public static function category(?CompetitionType $type): string
    {
        return match (true) {
            $type === CompetitionType::Cup => 'cup',
            $type === CompetitionType::Legends => 'legends',
            $type !== null && $type->isEuropean() => 'european',
            default => 'league',
        };
    }

    /**
     * Wagi losowania meczu o proporzec z panelu (0–5; 0 = te rozgrywki tylko, gdy nie ma innych meczów).
     *
     * @return array{league: int, cup: int, european: int, legends: int}
     */
    public static function weights(): array
    {
        $saved = null;
        try {
            $saved = Schema::hasTable('pennant_settings') ? DB::table('pennant_settings')->where('key', 'weights')->value('value') : null;
        } catch (Throwable) {
        }
        $list = is_string($saved) ? json_decode($saved, true) : null;
        $out = self::DEFAULT_WEIGHTS;
        foreach (array_keys($out) as $k) {
            if (is_array($list) && is_numeric($list[$k] ?? null)) {
                $out[$k] = max(0, min(5, (int) $list[$k]));
            }
        }

        return $out;
    }

    /** @param  array<string, int>  $weights */
    public static function saveWeights(array $weights): void
    {
        $clean = [];
        foreach (array_keys(self::DEFAULT_WEIGHTS) as $k) {
            $clean[$k] = max(0, min(5, (int) ($weights[$k] ?? self::DEFAULT_WEIGHTS[$k])));
        }
        DB::table('pennant_settings')->updateOrInsert(['key' => 'weights'], ['value' => json_encode($clean), 'updated_at' => now(), 'created_at' => now()]);
        // Nowe wagi dotyczą tylko meczu najbliższej kolejki: kasujemy jej losowanie, rozegrane zostają.
        DB::table('pennant_rounds')->where('outcome', self::PENDING)->update(['draw_key' => null]);
        self::forget();
    }

    /** Najbliższa kolejka do rozegrania (pierwsza nierozegrana po ostatniej rozegranej). */
    private static function nextMatchday(Season $season): ?Matchday
    {
        $lastPlayed = (int) Matchday::where('season_id', $season->id)->where('status', MatchdayStatus::Played->value)->max('number');

        return Matchday::where('season_id', $season->id)->where('is_draft', false)->where('number', '>', $lastPlayed)
            ->where('status', '!=', MatchdayStatus::Played->value)->orderBy('number')->first(['id', 'number', 'lech_match_id']);
    }

    /**
     * Posiadacz na start sezonu: ostatni posiadacz z poprzedniego sezonu (jego miejsce w tym sezonie), a bez niego
     * drużyna gracza o id 1 albo pierwsza drużyna gracza na liście.
     *
     * @return array{0: int, 1: int}
     */
    private static function initialHolder(Season $season): array
    {
        $teams = SeasonTeam::where('season_id', $season->id)->whereNotNull('user_id');
        $prevSeason = Season::where('number', '<', $season->number)->orderByDesc('number')->first(['id']);
        $prevUser = $prevSeason ? DB::table('pennant_rounds')->where('season_id', $prevSeason->id)->where('outcome', '!=', self::PENDING)
            ->orderByDesc('number')->value('new_holder_user_id') : null;

        foreach (array_filter([$prevUser, self::FIRST_HOLDER_USER_ID]) as $userId) {
            $team = (clone $teams)->where('user_id', $userId)->first(['id', 'user_id']);
            if ($team) {
                return [(int) $team->id, (int) $team->user_id];
            }
        }
        $team = (clone $teams)->orderBy('position')->first(['id', 'user_id']);

        return $team ? [(int) $team->id, (int) $team->user_id] : [0, 0];
    }

    /**
     * Kolejki z proporcem i rekordzista (trofeum przechodnie) z historii sezonu.
     *
     * @param  Collection<int, \stdClass>  $rows
     * @param  array<int, true>  $banned
     * @return array{counts: array<int, int>, record_user_id: int|null, record_rounds: int}
     */
    private static function tally(Collection $rows, array $banned): array
    {
        $counts = [];
        $record = null;
        $best = 0;
        foreach ($rows as $row) {
            if (! in_array($row->outcome, self::COUNTED, true) || ! $row->new_holder_user_id) {
                continue;
            }
            $user = (int) $row->new_holder_user_id;
            if (isset($banned[$user])) {
                continue;
            }
            $counts[$user] = ($counts[$user] ?? 0) + 1;
            if ($counts[$user] > $best) {
                $best = $counts[$user];
                $record = $user;
            }
        }
        arsort($counts);

        return ['counts' => $counts, 'record_user_id' => $record, 'record_rounds' => $best];
    }

    /** @return array<int, true> */
    private static function bannedIds(): array
    {
        $ids = User::whereHas('roles', fn ($q) => $q->where('name', RoleName::Banned->value))->pluck('id')->map(fn ($id) => (int) $id)->all();

        return array_fill_keys($ids, true);
    }

    /* ------------------------------------------------------------------
     | Mecze o proporzec: karta na stronie głównej i historia na stronie proporca
     * ----------------------------------------------------------------*/

    /**
     * Mecze o proporzec sezonu z drużynami, rozgrywkami i wynikiem, od 1. kolejki (strona „Niebieski proporzec”).
     * Posiadacz zawsze po lewej (holder), pretendent po prawej (rival).
     *
     * @return list<array{number: int, outcome: string, fixture_id: int|null, competition: string, key: string|null,
     *     holder: SeasonTeam|null, rival: SeasonTeam|null, new_holder: SeasonTeam|null, holder_goals: int|null, rival_goals: int|null,
     *     holder_user: int|null, rival_user: int|null, played_at: string|null, decided_by_time: bool}>
     */
    public static function matches(int $seasonId): array
    {
        if (! self::enabled() || ! Schema::hasTable('pennant_rounds')) {
            return [];
        }
        $rows = self::history($seasonId);
        $teamIds = $rows->flatMap(fn ($r) => [$r->holder_team_id, $r->challenger_team_id, $r->new_holder_team_id])->filter()->unique()->values();
        $teams = SeasonTeam::with(['user', 'bot'])->whereIn('id', $teamIds)->get()->keyBy('id');
        $fixtures = Fixture::with(['competition', 'home', 'away'])->whereIn('id', $rows->pluck('fixture_id')->filter()->all())->get()->keyBy('id');

        $out = [];
        foreach ($rows as $row) {
            $fixture = $row->fixture_id ? $fixtures->get((int) $row->fixture_id) : null;
            $competition = $fixture?->competition;
            $competition = $competition instanceof Competition ? $competition : null;
            $goals = [null, null];
            if ($fixture !== null && $fixture->isPlayed()) {
                $home = $fixture->home;
                $holderHome = $home instanceof CompetitionEntry && (int) $home->season_team_id === (int) $row->holder_team_id;
                $goals = $holderHome ? [$fixture->home_goals, $fixture->away_goals] : [$fixture->away_goals, $fixture->home_goals];
            }
            $out[] = [
                'number' => (int) $row->number,
                'outcome' => (string) $row->outcome,
                'fixture_id' => $fixture !== null ? (int) $fixture->id : null,
                'competition' => $competition !== null ? ($competition->name ?: $competition->type->label()) : '',
                'key' => $competition?->trophyKey(),
                'holder' => $row->holder_team_id ? $teams->get((int) $row->holder_team_id) : null,
                'rival' => $row->challenger_team_id ? $teams->get((int) $row->challenger_team_id) : null,
                'new_holder' => $row->new_holder_team_id ? $teams->get((int) $row->new_holder_team_id) : null,
                'holder_goals' => $goals[0],
                'rival_goals' => $goals[1],
                'holder_user' => $row->holder_user_id ? (int) $row->holder_user_id : null,
                'rival_user' => $row->challenger_user_id ? (int) $row->challenger_user_id : null,
                'played_at' => $row->played_at ? (string) $row->played_at : null,
                'decided_by_time' => (bool) $fixture?->decided_by_time,
            ];
        }

        return $out;
    }

    /** Kolejki z proporcem gracza w sezonie do danej kolejki włącznie (grafika po meczu o proporzec). */
    public static function roundsUntil(int $seasonId, int $number, int $userId): int
    {
        return self::history($seasonId)->filter(fn ($row) => (int) $row->number <= $number && in_array($row->outcome, self::COUNTED, true)
            && (int) $row->new_holder_user_id === $userId)->count();
    }

    /**
     * Mecz o proporzec danej kolejki bieżącego sezonu do karty „Pojedynek o proporzec” na stronie głównej, albo null
     * (moduł wyłączony, w tej kolejce nie ma meczu o proporzec).
     *
     * @return array{number: int, outcome: string, fixture_id: int|null, competition: string, key: string|null,
     *     holder: SeasonTeam|null, rival: SeasonTeam|null, new_holder: SeasonTeam|null, holder_goals: int|null, rival_goals: int|null,
     *     holder_user: int|null, rival_user: int|null, played_at: string|null, decided_by_time: bool}|null
     */
    public static function matchOf(Matchday $matchday): ?array
    {
        if (self::state() === null) {
            return null;
        }
        foreach (self::matches((int) $matchday->season_id) as $match) {
            if ($match['number'] === (int) $matchday->number) {
                return $match['fixture_id'] !== null && $match['rival'] !== null ? $match : null;
            }
        }

        return null;
    }

    /* ------------------------------------------------------------------
     | Gablota: trofeum przechodnie i pamiątka
     * ----------------------------------------------------------------*/

    /**
     * Trofea proporca do gabloty gracza (x-trophy-cabinet): trofeum przechodnie (rekordzista bieżącego sezonu,
     * a po zakończonym sezonie na stałe) z liczbą kolejek i pamiątka z liczbą dni z proporcem (także w przerwie
     * między sezonami; u obecnego posiadacza licznik rośnie). Zbanowany nie ma ani jednego, ani drugiego.
     *
     * @return list<array{key: string, label: string, count: int, seasons: list<string>, note?: string, display: int, hint: string, url: string}>
     */
    public static function cabinet(int $userId): array
    {
        if (! self::enabled() || ! Schema::hasTable('pennant_rounds')) {
            return [];
        }
        $banned = self::bannedIds();
        if (isset($banned[$userId])) {
            return [];
        }

        $rows = DB::table('pennant_rounds')->join('seasons', 'seasons.id', '=', 'pennant_rounds.season_id')
            ->orderBy('seasons.number')->orderBy('pennant_rounds.number')
            ->get(['pennant_rounds.*', 'seasons.number as season_number', 'seasons.status as season_status']);
        if ($rows->isEmpty()) {
            return [];
        }
        $names = HallOfFame::trophies();
        $items = [];

        // Trofeum przechodnie: rekordzista każdego sezonu.
        $won = [];
        $current = null;
        foreach ($rows->groupBy('season_id') as $seasonRows) {
            $tally = self::tally($seasonRows, $banned);
            if ($tally['record_user_id'] === $userId) {
                $first = $seasonRows->first();
                $won[] = Roman::toRoman((int) $first->season_number);
                $current = ['rounds' => $tally['record_rounds'], 'active' => $first->season_status === SeasonStatus::Active->value];
            }
        }
        if ($current !== null) {
            $item = ['key' => self::TROPHY, 'label' => $names[self::TROPHY] ?? self::TROPHY, 'count' => count($won), 'seasons' => $won, 'display' => $current['rounds'],
                'hint' => __('Most matchdays with the Blue pennant in a season'), 'url' => route('pennant')];
            if ($current['active']) {
                $item['note'] = trans_choice('Challenge trophy · :count matchday|Challenge trophy · :count matchdays', $current['rounds'], ['count' => $current['rounds']]);
            }
            $items[] = $item;
        }

        // Pamiątka: dni z proporcem ze wszystkich panowań (od meczu zdobycia do meczu utraty albo do dziś).
        $held = self::daysHeld();
        $days = $held['days'][$userId] ?? 0;
        $live = $held['live'] === $userId;
        if ($days > 0 || $live) {
            $item = ['key' => self::KEEPSAKE, 'label' => $names[self::KEEPSAKE] ?? self::KEEPSAKE, 'count' => 1,
                'seasons' => array_values($held['seasons'][$userId] ?? []), 'display' => min(999, $days),
                'hint' => __('One day on the display for every day with the Blue pennant'), 'url' => route('pennant')];
            if ($live) {
                $item['note'] = __('The counter is running');
            }
            $items[] = $item;
        }

        return $items;
    }

    /** @var array{days: array<int, int>, seasons: array<int, array<int, string>>, live: int|null}|null */
    private static ?array $days = null;

    /**
     * Dni z proporcem każdego gracza ze wszystkich sezonów: panowanie trwa od meczu zdobycia do meczu utraty, także
     * w przerwie między sezonami, a obecnemu posiadaczowi liczy się do dziś (live). Zbanowani pominięci.
     *
     * @return array{days: array<int, int>, seasons: array<int, array<int, string>>, live: int|null}
     */
    public static function daysHeld(): array
    {
        if (self::$days !== null) {
            return self::$days;
        }
        $result = ['days' => [], 'seasons' => [], 'live' => null];
        if (! self::enabled() || ! Schema::hasTable('pennant_rounds')) {
            return self::$days = $result;
        }

        $rows = DB::table('pennant_rounds')->join('seasons', 'seasons.id', '=', 'pennant_rounds.season_id')
            ->orderBy('seasons.number')->orderBy('pennant_rounds.number')
            ->get(['pennant_rounds.holder_user_id', 'pennant_rounds.new_holder_user_id', 'pennant_rounds.outcome', 'pennant_rounds.played_at', 'seasons.number as season_number']);
        $holder = null;
        $since = null;
        $close = function (?int $who, ?string $from, ?string $to) use (&$result): void {
            if ($who !== null && $from !== null) {
                $result['days'][$who] = ($result['days'][$who] ?? 0) + max(0, (int) floor((strtotime($to ?? 'now') - strtotime($from)) / 86400));
            }
        };
        $mark = function (?int $who, int $season) use (&$result): void {
            if ($who !== null) {
                $result['seasons'][$who][$season] = Roman::toRoman($season);
            }
        };
        foreach ($rows as $row) {
            $at = $row->played_at ? (string) $row->played_at : null;
            if ((int) $row->holder_user_id !== $holder) {
                $close($holder, $since, $at);
                $holder = (int) $row->holder_user_id;
                $since = $at;
            }
            $mark($holder, (int) $row->season_number);
            if ($row->outcome !== self::PENDING && $row->new_holder_user_id && (int) $row->new_holder_user_id !== $holder) {
                $close($holder, $since, $at);
                $holder = (int) $row->new_holder_user_id;
                $since = $at;
                $mark($holder, (int) $row->season_number);
            }
        }
        $close($holder, $since, null);
        $result['live'] = $holder;
        foreach (array_keys(self::bannedIds()) as $banned) {
            unset($result['days'][$banned], $result['seasons'][$banned]);
            if ($result['live'] === $banned) {
                $result['live'] = null;
            }
        }
        arsort($result['days']);

        return self::$days = $result;
    }

    /**
     * Wyświetlacz siedmiosegmentowy (SVG): niebieskie cyfry LED, wygaszone segmenty ledwo widoczne.
     */
    public static function sevenSegment(int $value, int $digits = 3): string
    {
        $text = str_pad((string) max(0, min((10 ** $digits) - 1, $value)), $digits, ' ', STR_PAD_LEFT);
        $segments = ['0' => 'abcdef', '1' => 'bc', '2' => 'abged', '3' => 'abgcd', '4' => 'fgbc', '5' => 'afgcd', '6' => 'afgedc', '7' => 'abc', '8' => 'abcdefg', '9' => 'abcdfg', ' ' => ''];
        $paths = ['a' => 'M4 1h16l-3 3H7z', 'b' => 'M21 2v16l-3-2.5V5z', 'c' => 'M21 22v16l-3-3V24.5z', 'd' => 'M4 39h16l-3-3H7z', 'e' => 'M3 22v16l3-3V24.5z', 'f' => 'M3 2v16l3-2.5V5z', 'g' => 'M4 20l3-2.5h10l3 2.5-3 2.5H7z'];
        $width = $digits * 24 + ($digits - 1) * 7;
        $out = '';
        foreach (str_split($text) as $i => $char) {
            $lit = $segments[$char] ?? '';
            $out .= '<g transform="translate('.($i * 31).' 0) skewX(-6)">';
            foreach ($paths as $segment => $d) {
                $on = str_contains($lit, $segment);
                $out .= '<path d="'.$d.'" fill="'.($on ? '#38bdf8' : 'rgba(56,189,248,.10)').'"'.($on ? ' filter="url(#pennant-led)"' : '').'/>';
            }
            $out .= '</g>';
        }

        return '<svg viewBox="-3 -1 '.($width + 6).' 42" class="h-full w-auto" aria-hidden="true"><defs><filter id="pennant-led" x="-50%" y="-50%" width="200%" height="200%"><feGaussianBlur stdDeviation=".9" result="b"/><feMerge><feMergeNode in="b"/><feMergeNode in="SourceGraphic"/></feMerge></filter></defs>'.$out.'</svg>';
    }

    /* ------------------------------------------------------------------
     | Barwy i fana
     * ----------------------------------------------------------------*/

    /**
     * Barwy fany z panelu (1–4): 1. i 2. krata, 3. pasy u góry i u dołu, 4. obwódka.
     *
     * @return list<string>
     */
    public static function colors(): array
    {
        if (self::$colors === null) {
            $saved = null;
            try {
                $saved = Schema::hasTable('pennant_settings') ? DB::table('pennant_settings')->where('key', 'colors')->value('value') : null;
            } catch (Throwable) {
            }
            $list = is_string($saved) ? json_decode($saved, true) : null;
            $list = is_array($list) ? array_values(array_filter($list, fn ($c) => is_string($c) && preg_match('/^#[0-9a-f]{6}$/i', $c))) : [];
            self::$colors = $list !== [] ? array_slice($list, 0, 4) : self::DEFAULT_COLORS;
        }

        return self::$colors;
    }

    /** @param  list<string>  $colors */
    public static function saveColors(array $colors): void
    {
        $clean = array_values(array_filter($colors, fn (string $c) => preg_match('/^#[0-9a-f]{6}$/i', $c) === 1));
        DB::table('pennant_settings')->updateOrInsert(['key' => 'colors'], ['value' => json_encode(array_slice($clean, 0, 4)), 'updated_at' => now(), 'created_at' => now()]);
        self::$colors = null;
        self::$svg = [];
        PageCache::flush();
    }

    /**
     * Fana posiadacza przy herbie (naszywka zachodząca na prawy dolny róg). Fala biegnie od krawędzi przypięcia
     * do wolnego końca jak na wietrze (SVG, bez skryptów). Herb mniejszy niż 20 px: fana bez ruchu.
     */
    public static function badge(int $crestSize): string
    {
        $title = e(__('Blue pennant holder'));

        return '<span class="pennant-flag" title="'.$title.'">'.self::flag($crestSize >= 20).'</span>';
    }

    /** Krata do tła meczu o proporzec: zmienne CSS z barwami fany. */
    public static function cssVars(): string
    {
        [$c1, $c2] = self::checker();

        return '--pennant-1:'.$c1.';--pennant-2:'.$c2.';';
    }

    /** @return array{0: string, 1: string} */
    private static function checker(): array
    {
        $colors = self::colors();
        $c1 = $colors[0];

        return [$c1, $colors[1] ?? self::mix($c1, '#ffffff', 0.55)];
    }

    /**
     * SVG fany: siatka 6 × 4 pól odkształcana falą biegnącą. $bold (28.12.2026, fana obok nazwy w tabeli): większa krata
     * 4 × 3 i wyraźniejsze falowanie.
     */
    public static function flag(bool $animate = true, bool $bold = false): string
    {
        $key = ($animate ? 'a' : 's').($bold ? 'b' : '');
        if (isset(self::$svg[$key])) {
            return self::$svg[$key];
        }

        [$c1, $c2] = self::checker();
        $colors = self::colors();
        $band = $colors[2] ?? null;
        $edge = $colors[3] ?? 'rgba(11,47,116,.45)';

        $fw = 60;
        $fh = 40;
        $nx = $bold ? 4 : 6;
        $ny = $bold ? 3 : 4;
        $sub = $bold ? 3 : 1; // odcinki krawędzi pola: przy dużej kracie fala zostaje gładka
        $amp = $bold ? 8.5 : 5.5;
        $frames = $animate ? ($bold ? 12 : 8) : 1;
        $dur = $bold ? '1.5s' : '1.8s';
        $k = 2 * M_PI / ($fw * 0.95);
        $phases = [];
        for ($i = 0; $i <= $frames; $i++) {
            $phases[] = $frames === 1 ? 0.9 : $i / $frames * 2 * M_PI;
        }

        $pt = function (float $x, float $y, float $ph) use ($fw, $fh, $k, $amp): string {
            $t = $x / $fw;
            $e = $t ** 1.15;
            $dy = $amp * $e * sin($k * $x - $ph) + 1.6 * $t * $t;
            $dx = -2.2 * $t * (0.5 + 0.5 * cos($k * $x - $ph));

            return round($x + $dx, 1).' '.round($y + $dy * (0.85 + 0.3 * $y / $fh), 1);
        };
        $quad = function (float $x0, float $y0, float $x1, float $y1, float $ph) use ($pt, $sub): string {
            $top = [];
            $bottom = [];
            for ($s = 0; $s <= $sub; $s++) {
                $top[] = $pt($x0 + ($x1 - $x0) * $s / $sub, $y0, $ph);
                $bottom[] = $pt($x1 - ($x1 - $x0) * $s / $sub, $y1, $ph);
            }

            return 'M'.implode('L', $top).'L'.implode('L', $bottom).'Z';
        };
        $path = function (callable $shape, string $attrs, string $extra = '') use ($phases, $dur, $animate): string {
            $values = array_map($shape, $phases);
            $anim = $animate ? '<animate attributeName="d" dur="'.$dur.'" repeatCount="indefinite" values="'.implode(';', $values).'"/>' : '';

            return '<path d="'.$values[0].'" '.$attrs.'>'.$anim.$extra.'</path>';
        };

        $out = '';
        $cw = $fw / $nx;
        $ch = $fh / $ny;
        for ($i = 0; $i < $nx; $i++) {
            for ($j = 0; $j < $ny; $j++) {
                $out .= $path(fn ($ph) => $quad($i * $cw, $j * $ch, ($i + 1) * $cw, ($j + 1) * $ch, $ph), 'fill="'.(($i + $j) % 2 ? $c2 : $c1).'"');
            }
        }
        if ($band) {
            foreach ([[0, $fh * 0.12], [$fh * 0.88, $fh]] as [$y0, $y1]) {
                for ($i = 0; $i < $nx; $i++) {
                    $out .= $path(fn ($ph) => $quad($i * $cw, $y0, ($i + 1) * $cw, $y1, $ph), 'fill="'.$band.'"');
                }
            }
        }
        // Cieniowanie: pionowe pasy, jaśniej i ciemniej według nachylenia fali.
        $strips = 6;
        for ($s = 0; $s < $strips; $s++) {
            $x0 = $s * $fw / $strips;
            $x1 = ($s + 1) * $fw / $strips;
            $xm = ($x0 + $x1) / 2;
            $slopes = array_map(fn ($ph) => (($xm / $fw) ** 1.15) * cos($k * $xm - $ph), $phases);
            $fills = array_map(fn ($v) => $v > 0 ? '#000' : '#fff', $slopes);
            $ops = array_map(fn ($v) => round(min(0.3, abs($v) * 0.32), 2), $slopes);
            $extra = $animate
                ? '<animate attributeName="fill" dur="'.$dur.'" repeatCount="indefinite" calcMode="discrete" values="'.implode(';', $fills).'"/><animate attributeName="fill-opacity" dur="'.$dur.'" repeatCount="indefinite" values="'.implode(';', $ops).'"/>'
                : '';
            $out .= $path(fn ($ph) => $quad($x0, 0, $x1, $fh, $ph), 'fill="'.$fills[0].'" fill-opacity="'.$ops[0].'"', $extra);
        }
        // Obrys całej fany (krawędzie z punktów kolumn, żeby szły za falą).
        $outline = function (float $ph) use ($pt, $fw, $fh, $nx, $sub): string {
            $top = [];
            $bottom = [];
            for ($i = 0; $i <= $nx * $sub; $i++) {
                $top[] = $pt($i * $fw / ($nx * $sub), 0, $ph);
                $bottom[] = $pt(($nx * $sub - $i) * $fw / ($nx * $sub), $fh, $ph);
            }

            return 'M'.implode('L', $top).'L'.implode('L', $bottom).'Z';
        };
        $out .= $path($outline, 'fill="none" stroke="'.$edge.'" stroke-width="'.(isset($colors[3]) ? '1.6' : '1').'"');

        return self::$svg[$key] = '<svg viewBox="'.($bold ? '-3 -12 66 64' : '-3 -8 66 56').'" overflow="visible" aria-hidden="true">'.$out.'</svg>';
    }

    private static function mix(string $hex, string $to, float $t): string
    {
        $a = sscanf($hex, '#%02x%02x%02x');
        $b = sscanf($to, '#%02x%02x%02x');
        $out = '#';
        foreach ([0, 1, 2] as $i) {
            $out .= str_pad(dechex((int) round($a[$i] + ($b[$i] - $a[$i]) * $t)), 2, '0', STR_PAD_LEFT);
        }

        return $out;
    }
}
