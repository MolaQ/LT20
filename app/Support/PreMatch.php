<?php

namespace App\Support;

use App\Enums\MatchdayStatus;
use App\Models\Competition;
use App\Models\DesignatedPlayer;
use App\Models\Fixture;
use App\Models\Matchday;
use App\Models\MatchdayQuestion;
use App\Models\QuestionAnswer;
use App\Models\SeasonTeam;
use App\Models\TeamScore;
use App\Models\Tip;

/**
 * Szanse na zwycięstwo przed pierwszym gwizdkiem (03.12.2026, wzór z symulatora ustalony z MolaQ). Każda część osobno:
 *  - typ: wysłany 3 (do zdobycia pełne 3), niewysłany średnia drużyny za typ w tych rozgrywkach,
 *  - skład: ustawiony 0,75 za każdego wybranego (kadra Lecha nieznana) plus jego średni dorobek w klubie w tych
 *    rozgrywkach (gole, asysty, czyste konta na mecz); nieustawiony 6 × 0,75 plus średni dorobek składu drużyny na mecz,
 *  - pytania: średnie punkty drużyny z pytań ataku i obrony, z odpowiedziami czy bez (można odpowiadać do gwizdka),
 *  - runda pucharowa: +1 dla strony z większym doświadczeniem (ustawiony skład albo najlepsza dostępna szóstka).
 * Nowa drużyna (bez meczu w tych rozgrywkach): średnie wszystkich drużyn, za pytanie 0,5.
 *
 * Typowanie trwa do gwizdka, a typ, skład i odpowiedzi rywala są do tej chwili tajne: rywala liczymy zawsze ze średnich
 * i z najlepszej dostępnej szóstki, a własną stronę z tego, co gracz już ustawił. Od gwizdka liczy App\Support\LiveOdds.
 */
final class PreMatch
{
    /** Typ wysłany: przed meczem do zdobycia pełne 3. */
    public const TIP_SENT = 3.0;

    /** Średnie, gdy nikt jeszcze nie grał w tych rozgrywkach. */
    public const LEVEL_TIP = 1.1;

    public const LEVEL_SQUAD = 2.0;

    public const QUESTION = 0.5;

    /** Najbliższa kolejka otwarta do typowania (opublikowana, przed gwizdkiem). */
    public static function matchday(int $seasonId): ?Matchday
    {
        $matchday = Matchday::where('season_id', $seasonId)
            ->where('status', MatchdayStatus::Planned->value)
            ->where('is_draft', false)
            ->whereNotNull('kickoff_at')
            ->where('kickoff_at', '>', now())
            ->orderBy('kickoff_at')
            ->first();

        return $matchday?->isOpenForTips() ? $matchday : null;
    }

    /**
     * Pojedynki zespołu w kolejce z szansami przed meczem (zespół gracza po lewej).
     *
     * @return list<array{key: string, competition: string, tiebreak: bool, own: bool, mine: array<string, mixed>, rival: array<string, mixed>, odds: array{win: int, loss: int}}>
     */
    public static function panels(Matchday $matchday, SeasonTeam $team): array
    {
        $fixtures = Fixture::with(['competition', 'home.seasonTeam', 'away.seasonTeam'])
            ->whereHas('competition', fn ($q) => $q->where('season_id', $matchday->season_id))
            ->where('round', $matchday->number)
            ->whereNotNull('away_entry_id')
            ->where(fn ($q) => $q->whereHas('home', fn ($h) => $h->where('season_team_id', $team->id))
                ->orWhereHas('away', fn ($a) => $a->where('season_team_id', $team->id)))
            ->orderBy('id')
            ->get();

        $panels = [];
        foreach ($fixtures as $fixture) {
            $panel = self::fixture($matchday, $fixture, $team);
            if ($panel !== null) {
                $panels[] = $panel;
            }
        }

        return $panels;
    }

    /**
     * Jeden pojedynek przed meczem (też okno pojedynku na stronie wyników). Zespół oglądającego po lewej i liczony z tego,
     * co ustawił; gdy ogląda ktoś spoza pojedynku, obie strony ze średnich (gospodarz po lewej).
     *
     * @return array{key: string, competition: string, tiebreak: bool, own: bool, mine: array<string, mixed>, rival: array<string, mixed>, odds: array{win: int, loss: int}}|null
     */
    public static function fixture(Matchday $matchday, Fixture $fixture, ?SeasonTeam $viewer): ?array
    {
        $competition = $fixture->competition;
        $home = LiveTeam::teamOf($fixture, 'home');
        $away = LiveTeam::teamOf($fixture, 'away');
        if (! $competition instanceof Competition || ! $home instanceof SeasonTeam || ! $away instanceof SeasonTeam || ! $matchday->isOpenForTips()) {
            return null;
        }
        $own = $viewer !== null && in_array($viewer->id, [$home->id, $away->id], true);
        [$left, $right] = $own && $away->id === $viewer->id ? [$away, $home] : [$home, $away];
        $set = $competition->type->scoreSet()->value;
        $tiebreak = $competition->type->decidedByTime($fixture->round);

        $mine = self::side($matchday, $left, $set, $own);
        $theirs = self::side($matchday, $right, $set, false);
        if ($tiebreak) {
            $mine['bonus'] = $mine['experience'] > $theirs['experience'] ? 1.0 : 0.0;
            $theirs['bonus'] = $theirs['experience'] > $mine['experience'] ? 1.0 : 0.0;
        }
        $mine['total'] = round($mine['tip'] + $mine['squad'] + $mine['questions'] + $mine['bonus'], 2);
        $theirs['total'] = round($theirs['tip'] + $theirs['squad'] + $theirs['questions'] + $theirs['bonus'], 2);

        return [
            'key' => 'f'.$fixture->id,
            'competition' => $competition->name ?: $competition->type->label(),
            'tiebreak' => $tiebreak,
            'own' => $own,
            'mine' => $mine,
            'rival' => $theirs,
            'odds' => self::odds($mine['total'], $theirs['total']),
        ];
    }

    /**
     * Szansa = moje punkty / (moje + rywala), w procentach razem 100.
     *
     * @return array{win: int, loss: int}
     */
    public static function odds(float $mine, float $theirs): array
    {
        $total = $mine + $theirs;
        $win = $total > 0 ? (int) round($mine / $total * 100) : 50;

        return ['win' => $win, 'loss' => 100 - $win];
    }

    /**
     * Punkty szans jednej strony przed meczem. Własna strona ($own) z tego, co ustawiła; rywal zawsze ze średnich.
     *
     * @return array{name: string, tip: float, tip_sent: bool, squad: float, lineup: int, questions: float, answered: bool, average: bool, experience: float, bonus: float}
     */
    public static function side(Matchday $matchday, SeasonTeam $team, string $set, bool $own): array
    {
        $avg = self::averages($matchday, $team, $set);

        $tipSent = $own && $team->user_id !== null && Tip::where('matchday_id', $matchday->id)->where('user_id', $team->user_id)->exists();

        $picks = $own ? DesignatedPlayer::where('matchday_id', $matchday->id)->where('score_set', $set)
            ->when($team->user_id !== null, fn ($q) => $q->where('user_id', $team->user_id), fn ($q) => $q->whereNull('user_id')->where('bot_id', $team->bot_id))
            ->pluck('lech_player_id')->map(fn ($id) => (int) $id)->values()->all() : [];
        $squad = $picks === []
            ? Designation::value('max_players') * LiveOdds::UNKNOWN + $avg['squad']
            : array_sum(array_map(fn (int $id) => LiveOdds::UNKNOWN + ($avg['players'][$id] ?? 0.0), $picks));

        $answered = $own && $team->user_id !== null && QuestionAnswer::where('user_id', $team->user_id)->where('score_set', $set)
            ->whereIn('matchday_question_id', MatchdayQuestion::where('matchday_id', $matchday->id)->where('score_set', $set)->select('id'))->exists();

        return [
            'name' => (string) $team->name,
            'tip' => $tipSent ? self::TIP_SENT : $avg['tip'],
            'tip_sent' => $tipSent,
            'squad' => round($squad, 2),
            'lineup' => count($picks),
            'questions' => $avg['questions'],
            'answered' => $answered,
            // Bez rozegranego meczu w tych rozgrywkach: średnie wszystkich drużyn.
            'average' => $avg['new'],
            'experience' => self::experience($matchday, $team, $picks),
            'bonus' => 0.0,
        ];
    }

    /**
     * Średnie drużyny w tych rozgrywkach w sezonie: za typ, dorobek składu na mecz, pytania i dorobek każdego zawodnika
     * w klubie na mecz. Nowa drużyna: średnie wszystkich drużyn (za pytanie 0,5).
     *
     * @return array{tip: float, squad: float, questions: float, players: array<int, float>, new: bool}
     */
    public static function averages(Matchday $matchday, SeasonTeam $team, string $set): array
    {
        $scores = TeamScore::query()
            ->join('matchdays', 'matchdays.id', '=', 'team_scores.matchday_id')
            ->where('matchdays.season_id', $matchday->season_id)
            ->where('team_scores.score_set', $set)
            ->where('team_scores.matchday_id', '!=', $matchday->id)
            ->select('team_scores.*')
            ->get();
        $own = $scores->where('season_team_id', $team->id);
        $new = $own->isEmpty();
        $rows = $new ? $scores : $own;
        $squad = fn (TeamScore $r) => ($r->offense_bonus - $r->question_offense) + ($r->defense_bonus - $r->question_defense);

        $players = DesignatedPlayer::query()
            ->where('counted', true)
            ->where('score_set', $set)
            ->where('matchday_id', '!=', $matchday->id)
            ->where($team->user_id !== null ? 'user_id' : 'bot_id', $team->user_id ?? $team->bot_id)
            ->groupBy('lech_player_id')
            ->selectRaw('lech_player_id, AVG(attack + defense) as output')
            ->get()
            ->mapWithKeys(fn ($row) => [(int) $row->lech_player_id => round((float) $row->getAttribute('output'), 2)])
            ->all();

        return [
            'tip' => $rows->isEmpty() ? self::LEVEL_TIP : round((float) $rows->avg('tip_points'), 2),
            'squad' => $rows->isEmpty() ? self::LEVEL_SQUAD : round((float) $rows->avg($squad), 2),
            'questions' => $new ? Questions::PER_SET * self::QUESTION : round((float) $own->avg(fn (TeamScore $r) => $r->question_offense + $r->question_defense), 2),
            'players' => $players,
            'new' => $new,
        ];
    }

    /**
     * Doświadczenie w klubie przed kolejką: ustawionego składu, a bez niego najlepszej dostępnej szóstki
     * (bez odpoczywających).
     *
     * @param  array<int, int>  $picks
     */
    public static function experience(Matchday $matchday, SeasonTeam $team, array $picks): float
    {
        $userIds = $team->user_id !== null ? [$team->user_id] : [];
        $botIds = $team->user_id === null && $team->bot_id !== null ? [$team->bot_id] : [];
        $bank = Squad::experienceBefore($matchday, $userIds, $botIds)[Squad::clubKey($team->user_id, $team->bot_id)] ?? [];

        if ($picks === []) {
            $locks = Squad::locks($team->user_id, $team->bot_id, $matchday);
            $free = Squad::available()->pluck('id')->map(fn ($id) => (int) $id)->reject(fn (int $id) => isset($locks[$id]));
            $picks = $free->sortByDesc(fn (int $id) => $bank[$id] ?? 0.0)->take(Designation::value('max_players'))->values()->all();
        }

        return round(array_sum(array_map(fn (int $id) => (float) ($bank[$id] ?? 0.0), $picks)), 1);
    }
}
