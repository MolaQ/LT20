<?php

namespace App\Support;

use App\Enums\PlayerPosition;
use App\Models\LechPlayer;
use App\Models\Matchday;
use App\Models\Season;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Grafiki zawodników do mediów społecznościowych (Panel → Grafiki zawodników, 03.12.2026), w stylu kart kolekcjonerskich.
 * Każdy wiersz to para drużyna + zawodnik Lecha (jak na /stars): ten sam Palma u każdego gracza zbiera inne liczby.
 * Dwa rodzaje grafik, oba z parametrami (zakres, pozycja, kryterium):
 *  - ranking(): najlepsze pary drużyna + zawodnik (np. najskuteczniejsi obrońcy kolejki),
 *  - player(): jeden zawodnik i drużyny, które mają go najlepszego (np. kto ma najbardziej doświadczonego Palmę).
 * Zakres: ostatnia (albo wybrana) rozegrana kolejka (z designated_players), bieżący sezon albo wszystkie sezony (star_stats).
 */
final class PlayerGraphics
{
    /**
     * Kryteria: klucz => kolumna liczb. „scored” (14.12.2026): gole w grze, czyli gole i asysty (w grze asysta też
     * daje drużynie gola).
     */
    public const CRITERIA = ['experience', 'contribution', 'scored', 'goals', 'assists', 'clean_sheets'];

    public const SCOPES = ['matchday', 'season', 'all'];

    /** Miejsca na grafice rankingu (3 karty + lista) i na liście drużyn przy zawodniku. */
    public const RANKING = 9;

    public const OWNERS = 8;

    /** @return array<string, string> kryterium => tytuł grafiki rankingu */
    public static function criteria(): array
    {
        return [
            'experience' => __('Most experienced'),
            'contribution' => __('Most effective'),
            'scored' => __('Most goals in the game'),
            'goals' => __('Best scorers'),
            'assists' => __('Top assisters'),
            'clean_sheets' => __('Clean sheet masters'),
        ];
    }

    /** @return array<string, string> kryterium (i występy) => krótka nazwa liczby (podpis wartości) */
    public static function units(): array
    {
        return [
            'experience' => __('Exp.'),
            'contribution' => __('Contr.'),
            'scored' => __('Game goals'),
            'goals' => __('Goals'),
            'assists' => __('Assists'),
            'clean_sheets' => __('Clean sheets'),
            'fielded' => __('Apps'),
        ];
    }

    /** @return array<string, string> pozycja => liczba mnoga (nadtytuł grafiki) */
    public static function positions(): array
    {
        return [
            PlayerPosition::Goalkeeper->value => __('Goalkeepers'),
            PlayerPosition::Defender->value => __('Defenders'),
            PlayerPosition::Midfielder->value => __('Midfielders'),
            PlayerPosition::Forward->value => __('Forwards'),
        ];
    }

    /** Bieżący sezon, a bez niego sezon kolejki. */
    private static function season(?Matchday $matchday): ?Season
    {
        return Season::current() ?? ($matchday ? Season::find($matchday->season_id) : null);
    }

    /** Podpis zakresu na grafice („Po 5. kolejce”, „Sezon 3”, „Wszystkie sezony”). */
    public static function scopeLabel(string $scope, ?Matchday $matchday): string
    {
        return match ($scope) {
            'matchday' => $matchday ? __('Matchday :n', ['n' => $matchday->number]).($matchday->opponent ? ' · '.$matchday->opponent : '') : '',
            'season' => ($season = self::season($matchday)) ? __('Season :n', ['n' => $season->number]) : __('Season'),
            default => __('All seasons'),
        };
    }

    /**
     * Pary drużyna + zawodnik posortowane po kryterium (tylko z wartością większą od zera).
     *
     * @return list<array{user_id: int, club: string, player_id: int, name: string, number: ?int, position: PlayerPosition, academy: bool, fielded: int, goals: int, assists: int, clean_sheets: int, contribution: float, experience: float, value: float}>
     */
    public static function rows(string $scope, ?Matchday $matchday, string $by, ?string $position = null, ?int $playerId = null, int $limit = self::RANKING): array
    {
        $by = in_array($by, self::CRITERIA, true) ? $by : 'experience';

        if ($scope === 'matchday') {
            if (! $matchday) {
                return [];
            }
            $query = DB::table('designated_players as dp')
                ->join('lech_players as lp', 'lp.id', '=', 'dp.lech_player_id')
                ->join('users as u', 'u.id', '=', 'dp.user_id')
                ->where('dp.matchday_id', $matchday->id)
                ->where('dp.counted', true)
                ->where('dp.matches', '>', 0)
                ->groupBy('dp.user_id', 'dp.lech_player_id', 'lp.name', 'lp.number', 'lp.position', 'lp.is_academy', 'u.team_name', 'u.name')
                ->selectRaw("dp.user_id, dp.lech_player_id as player_id, lp.name, lp.number, lp.position, lp.is_academy,
                    COALESCE(NULLIF(u.team_name, ''), u.name) as club,
                    SUM(dp.matches) as fielded, SUM(dp.goals * dp.matches) as goals, SUM(dp.assists * dp.matches) as assists,
                    SUM((dp.goals + dp.assists) * dp.matches) as scored,
                    SUM(CASE WHEN dp.clean_sheet = 1 THEN dp.matches ELSE 0 END) as clean_sheets,
                    SUM((dp.attack + dp.defense) * dp.matches) as contribution, SUM(dp.experience * dp.matches) as experience")
                ->when($position, fn ($q) => $q->where('lp.position', $position))
                ->when($playerId, fn ($q) => $q->where('dp.lech_player_id', $playerId));

            $rows = DB::query()->fromSub($query, 'x')->where($by, '>', 0)
                ->orderByDesc($by)->orderByDesc('experience')->orderByDesc('contribution')->orderBy('club')
                ->limit($limit)->get();
        } else {
            $seasonId = $scope === 'season' ? self::season($matchday)?->id : null;
            // Gole w grze nie mają własnej kolumny: gole + asysty.
            $column = $by === 'scored' ? '(s.goals + s.assists)' : 's.'.$by;
            $rows = GameStars::query($seasonId)
                ->selectRaw('(s.goals + s.assists) as scored')
                ->when($position, fn ($q) => $q->where('s.position', $position))
                ->when($playerId, fn ($q) => $q->where('s.lech_player_id', $playerId))
                ->whereRaw($column.' > 0')
                // Remisy jak na /stars i stronie zawodnika: doświadczenie, % wygranych, dorobek, mniej występów.
                ->orderByRaw($column.' desc')->orderByDesc('s.experience')
                ->orderByRaw('CASE WHEN s.win_pct IS NULL THEN 1 ELSE 0 END')->orderByDesc('s.win_pct')
                ->orderByDesc('s.contribution')->orderBy('s.fielded')->orderBy('club')
                ->limit($limit)->get();
        }

        return array_values($rows->map(fn (object $r): array => [
            'user_id' => (int) $r->user_id,
            'club' => (string) $r->club,
            'player_id' => (int) $r->player_id,
            'name' => (string) $r->name,
            'number' => $r->number !== null ? (int) $r->number : null,
            'position' => PlayerPosition::from((string) $r->position),
            'academy' => (bool) $r->is_academy,
            'fielded' => (int) $r->fielded,
            'goals' => (int) $r->goals,
            'assists' => (int) $r->assists,
            'scored' => (int) $r->goals + (int) $r->assists,
            'clean_sheets' => (int) $r->clean_sheets,
            'contribution' => (float) $r->contribution,
            'experience' => (float) $r->experience,
            'value' => (float) $r->{$by},
        ])->all());
    }

    /**
     * Drużyny z największą sumą kryterium wszystkich swoich zawodników Lecha (07.12.2026, np. łączne doświadczenie kadry).
     *
     * @return list<array{user_id: int, club: string, players: int, fielded: int, value: float}>
     */
    public static function teams(string $scope, ?Matchday $matchday, string $by, ?string $position = null, int $limit = self::RANKING): array
    {
        $by = in_array($by, self::CRITERIA, true) ? $by : 'experience';

        if ($scope === 'matchday') {
            if (! $matchday) {
                return [];
            }
            $sum = match ($by) {
                'goals' => 'SUM(dp.goals * dp.matches)',
                'scored' => 'SUM((dp.goals + dp.assists) * dp.matches)',
                'assists' => 'SUM(dp.assists * dp.matches)',
                'clean_sheets' => 'SUM(CASE WHEN dp.clean_sheet = 1 THEN dp.matches ELSE 0 END)',
                'contribution' => 'SUM((dp.attack + dp.defense) * dp.matches)',
                default => 'SUM(dp.experience * dp.matches)',
            };
            $query = DB::table('designated_players as dp')
                ->join('lech_players as lp', 'lp.id', '=', 'dp.lech_player_id')
                ->join('users as u', 'u.id', '=', 'dp.user_id')
                ->where('dp.matchday_id', $matchday->id)->where('dp.counted', true)->where('dp.matches', '>', 0)
                ->when($position, fn ($q) => $q->where('lp.position', $position))
                ->groupBy('dp.user_id', 'u.team_name', 'u.name')
                ->selectRaw("dp.user_id, COALESCE(NULLIF(u.team_name, ''), u.name) as club, COUNT(DISTINCT dp.lech_player_id) as players,
                    SUM(dp.matches) as fielded, {$sum} as value, SUM(dp.experience * dp.matches) as experience");
        } else {
            $seasonId = $scope === 'season' ? self::season($matchday)?->id : null;
            $query = DB::table('star_stats as s')
                ->join('users as u', 'u.id', '=', 's.user_id')
                ->where('s.season_id', $seasonId ?? 0)
                ->when($position, fn ($q) => $q->where('s.position', $position))
                ->groupBy('s.user_id', 'u.team_name', 'u.name')
                ->selectRaw("s.user_id, COALESCE(NULLIF(u.team_name, ''), u.name) as club, COUNT(DISTINCT s.lech_player_id) as players,
                    SUM(s.fielded) as fielded, ".($by === 'scored' ? 'SUM(s.goals + s.assists)' : "SUM(s.{$by})").' as value, SUM(s.experience) as experience');
        }

        // Remisy: większe doświadczenie, mniej występów (lepiej wykorzystani zawodnicy), nazwa drużyny.
        $rows = DB::query()->fromSub($query, 'x')->where('value', '>', 0)
            ->orderByDesc('value')->orderByDesc('experience')->orderBy('fielded')->orderBy('club')
            ->limit($limit)->get();

        return array_values($rows->map(fn (object $r): array => [
            'user_id' => (int) $r->user_id,
            'club' => (string) $r->club,
            'players' => (int) $r->players,
            'fielded' => (int) $r->fielded,
            'value' => (float) $r->value,
        ])->all());
    }

    /** Ile drużyn miało zawodnika w zakresie (z jakąkolwiek liczbą, nie tylko z kryterium). */
    public static function owners(string $scope, ?Matchday $matchday, int $playerId): int
    {
        if ($scope === 'matchday') {
            return $matchday ? DB::table('designated_players')->where('matchday_id', $matchday->id)->where('lech_player_id', $playerId)
                ->where('counted', true)->where('matches', '>', 0)->whereNotNull('user_id')->distinct()->count('user_id') : 0;
        }
        $seasonId = $scope === 'season' ? self::season($matchday)?->id : null;

        return DB::table('star_stats')->where('season_id', $seasonId ?? 0)->where('lech_player_id', $playerId)->distinct()->count('user_id');
    }

    /**
     * Zawodnicy, którzy w kolejce (albo w sezonie, we wszystkich sezonach: $scope) wypadli najlepiej (po kryterium,
     * najlepsza para drużyna + zawodnik), bez powtórzeń.
     *
     * @return list<int> id zawodników
     */
    public static function standouts(?Matchday $matchday, string $by, int $count, string $scope = 'matchday'): array
    {
        $ids = [];
        foreach (self::rows($scope, $matchday, $by, null, null, 60) as $row) {
            if (! in_array($row['player_id'], $ids, true)) {
                $ids[] = $row['player_id'];
            }
            if (count($ids) >= $count) {
                break;
            }
        }

        return $ids;
    }

    /** Liczba do grafiki: całe bez przecinka, ułamki z przecinkiem (11,5). */
    public static function format(float $value): string
    {
        return ClubStats::format($value);
    }

    /** Adres strony zawodnika „Gdzie gra najlepiej?” (/stars/77-luis-palma). */
    public static function url(int $id, string $name): string
    {
        return route('stars.player', $id.'-'.Str::slug($name));
    }

    /** Zawodnik do wyboru w panelu. */
    public static function player(int $id): ?LechPlayer
    {
        return $id > 0 ? LechPlayer::find($id) : null;
    }
}
