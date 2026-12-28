<?php

namespace App\Support;

use App\Enums\CompetitionType;
use App\Enums\MatchdayStatus;
use App\Enums\PlayerPosition;
use App\Models\Competition;
use App\Models\CompetitionEntry;
use App\Models\DesignatedPlayer;
use App\Models\Fixture;
use App\Models\Friendly;
use App\Models\Matchday;
use App\Models\QuestionAnswer;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\TeamScore;
use App\Models\Tip;
use App\Models\User;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Podgląd rywali gracza w kolejce (mecze z terminarza z rundą = numer kolejki), z widocznością zależną od etapu:
 *  - typowanie otwarte: każdy widzi, czy rywal typował; premium widzi rozstrzygnięcie typu (Lech / remis / rywal),
 *  - typowanie zamknięte, bez wyników: każdy widzi rozstrzygnięcie typu; premium widzi dokładny typ z czasem zapisu,
 *  - po wpisaniu wyników: pełne szczegóły dla wszystkich (typ, bonusy, wynik).
 * Boty typują dopiero przy przeliczeniu kolejki, więc przed wynikami nie mają typu.
 */
final class Rivals
{
    public const OPEN = 'open';

    public const CLOSED = 'closed';

    public const PLAYED = 'played';

    public static function phase(Matchday $matchday): string
    {
        if ($matchday->status === MatchdayStatus::Played) {
            return self::PLAYED;
        }

        return $matchday->isOpenForTips() ? self::OPEN : self::CLOSED;
    }

    /**
     * Premium widzi też, ilu zawodników rywal wystawił w tym typie rozgrywek (bez nazwisk, tylko człowiek, bo bot
     * wystawia skład przy przeliczeniu) i ilu jego zawodników odpoczywa w tej kolejce (Squad::locks).
     *
     * @return array<int, array{competition: string, rival: string, bot: bool, virtual: bool, tipped: ?bool,
     *   outcome: ?string, tip: ?string, bonus: ?string, score: ?string, players: ?int, resting: ?int}>
     */
    public static function forUser(User $viewer, Matchday $matchday): array
    {
        $phase = self::phase($matchday);
        $premium = Premium::isActive($viewer);

        // Panel rywali jest na każdej stronie zalogowanego gracza i kosztował ~70 zapytań (szybkość, 28.12.2026),
        // więc wynik pamiętamy przez minutę. Etap kolejki i premium są w kluczu, a rozliczenie kolejki czyści
        // wszystkie wpisy (PageCache::flush), więc najwyżej spóźnia się o minutę informacja, czy rywal już wytypował.
        return PageCache::remember(
            'rivals:'.$viewer->id.':'.$matchday->id.':'.$phase.':'.($premium ? 1 : 0),
            fn (): array => self::compute($viewer, $matchday, $phase, $premium),
            self::PANEL_TTL,
        );
    }

    /** Ile sekund pamiętamy panel rywali gracza (forUser). */
    public const PANEL_TTL = 60;

    /**
     * @return array<int, array{competition: string, rival: string, bot: bool, virtual: bool, tipped: ?bool,
     *   outcome: ?string, tip: ?string, bonus: ?string, score: ?string, players: ?int, resting: ?int}>
     */
    private static function compute(User $viewer, Matchday $matchday, string $phase, bool $premium): array
    {
        $team = SeasonTeam::where('season_id', $matchday->season_id)->where('user_id', $viewer->id)->first();

        if (! $team) {
            return [];
        }

        $round = $matchday->number;

        $competitions = Competition::where('season_id', $matchday->season_id)->get()->keyBy('id');
        $mine = CompetitionEntry::whereIn('competition_id', $competitions->keys())
            ->where('season_team_id', $team->id)
            ->where(fn ($q) => $q->whereNull('eliminated_round')->orWhere('eliminated_round', '>=', $round))
            ->pluck('id');

        $fixtures = Fixture::with(['home.seasonTeam.user:id,name,team_name', 'home.seasonTeam.bot:id,name', 'away.seasonTeam.user:id,name,team_name', 'away.seasonTeam.bot:id,name'])
            ->where('round', $round)
            ->whereIn('competition_id', $competitions->keys())
            ->where(fn ($q) => $q->whereIn('home_entry_id', $mine)->orWhereIn('away_entry_id', $mine))
            ->get();

        if ($fixtures->isEmpty()) {
            return [];
        }

        $rivalUsers = $fixtures->map(fn ($f) => ($mine->contains($f->home_entry_id) ? $f->away : $f->home)?->seasonTeam?->user_id)->filter()->unique();
        $tips = Tip::where('matchday_id', $matchday->id)->whereIn('user_id', $rivalUsers)->get()->keyBy('user_id');
        // Po wynikach tylko wiersze rywali, a nie wszystkich ~1000 zespołów kolejki.
        $rivalEntryIds = $fixtures->map(fn (Fixture $f) => $mine->contains($f->home_entry_id) ? $f->away_entry_id : $f->home_entry_id)->filter()->unique()->values();
        $scores = $phase === self::PLAYED && $rivalEntryIds->isNotEmpty()
            ? TeamScore::where('matchday_id', $matchday->id)
                ->whereIn('season_team_id', CompetitionEntry::whereIn('id', $rivalEntryIds)->select('season_team_id'))
                ->get()->groupBy('season_team_id')
            : collect();

        $out = [];
        foreach ($fixtures as $fixture) {
            $competition = $competitions[$fixture->competition_id];
            $rivalEntry = $mine->contains($fixture->home_entry_id) ? $fixture->away : $fixture->home;
            $rival = $rivalEntry?->seasonTeam;
            $set = $competition->type->scoreSet()->value;

            $row = [
                'competition' => $competition->name ?: $competition->type->label(),
                'type' => $competition->type,
                'trophy' => $competition->trophyKey(),
                'fixture_id' => $fixture->id,
                'rival' => $rival?->name ?? Fixture::virtualOpponent(),
                'bot' => (bool) $rival?->is_bot,
                'virtual' => $rival === null,
                'tipped' => null, 'outcome' => null, 'tip' => null,
                'bonus' => null, 'score' => $fixture->isPlayed() ? $fixture->score() : null,
                // Bilans bezpośredni to dodatek premium.
                'h2h' => $rival && $premium ? self::headToHead($viewer, $rival) : null,
                'players' => $rival && $premium && ! $rival->is_bot
                    ? DesignatedPlayer::where('matchday_id', $matchday->id)->where('score_set', $set)->where('user_id', $rival->user_id)->count()
                    : null,
                'resting' => $rival && $premium ? count(Squad::locks($rival->user_id, $rival->bot_id, $matchday)) : null,
                'questions' => $rival && ! $rival->is_bot ? self::questions($rival->user_id, $matchday, $set, $phase, $premium) : null,
            ];

            if ($rival && ! $rival->is_bot) {
                $tip = $tips->get($rival->user_id);

                $row['tipped'] = $tip !== null;

                if ($tip && ($phase === self::PLAYED || ($phase === self::CLOSED && $premium))) {
                    $row['tip'] = $tip->score($matchday->is_home);
                } elseif ($tip && ($phase === self::CLOSED || $premium)) {
                    $row['outcome'] = self::outcome($tip, $matchday);
                }
            }

            // Po wynikach: typ i bonusy z rozliczenia (także boty).
            if ($rival && $phase === self::PLAYED) {
                $score = $scores->get($rival->id)?->first(fn ($s) => $s->score_set->value === $set);
                if ($score) {
                    $row['tipped'] = $score->has_tip;
                    $row['tip'] = $score->has_tip ? $matchday->orderScore($score->tip_lech, $score->tip_opponent) : null;
                    $row['bonus'] = (string) __('Attack :offense, defence :defense', ['offense' => $score->offense_bonus, 'defense' => $score->defense_bonus]);
                }
            }

            $out[] = $row;
        }

        return $out;
    }

    /**
     * Szczegóły jednego meczu terminarza (okno na stronie wyników) z tą samą widocznością co podgląd rywali:
     * przed zamknięciem typowania i przed wynikami widać tylko to, co pozwala etap i premium oglądającego,
     * a po wynikach pełne rozliczenie obu stron (typ, punkty za typ, bonusy, wynik ofensywny i bramki).
     *
     * @return array{phase: string, premium: bool, played: bool, score: ?string, by_time: bool, sides: array<int, array<string, mixed>>}
     */
    public static function fixture(Fixture $fixture, ?Matchday $matchday, ?User $viewer): array
    {
        $fixture->loadMissing(['competition', 'home.seasonTeam.user:id,name,team_name', 'home.seasonTeam.bot:id,name', 'away.seasonTeam.user:id,name,team_name', 'away.seasonTeam.bot:id,name']);

        $phase = $matchday ? self::phase($matchday) : self::OPEN;
        $premium = $viewer !== null && Premium::isActive($viewer);
        $set = $fixture->competition->type->scoreSet();
        $teams = [$fixture->home?->seasonTeam, $fixture->away?->seasonTeam];
        $users = collect($teams)->filter()->pluck('user_id')->filter();

        $tips = $matchday ? Tip::where('matchday_id', $matchday->id)->whereIn('user_id', $users)->get()->keyBy('user_id') : collect();

        $scores = $matchday && $phase === self::PLAYED
            ? TeamScore::where('matchday_id', $matchday->id)->where('score_set', $set->value)
                ->whereIn('season_team_id', collect($teams)->filter()->pluck('id'))->get()->keyBy('season_team_id')
            : collect();

        $sides = [];
        foreach ($teams as $index => $team) {
            $goals = $index === 0 ? $fixture->home_goals : $fixture->away_goals;
            $side = [
                'name' => $team?->name ?? ($index === 1 && $fixture->isBye() ? Fixture::virtualOpponent() : __('Seat :number', ['number' => $index === 0 ? $fixture->home_seat : $fixture->away_seat])),
                'owner' => $team?->user?->name,
                // Profil zespołu gracza albo bota.
                'profile' => $team?->profileUrl(),
                'user_id' => $team?->user_id,
                'season_team_id' => $team?->id,
                // Aktualne tytuły (miniatury trofeów w nagłówku okna, App\Support\Champions).
                'trophies' => Champions::of($team),
                // Herb drużyny (App\Support\Crests), gdy moduł herbów jest włączony.
                'crest' => Crests::enabled() ? Crests::of($team) : null,
                'bot' => (bool) $team?->is_bot,
                'virtual' => $index === 1 && $fixture->isBye(),
                'goals' => $goals,
                'winner' => $fixture->winner_entry_id !== null && (int) $fixture->winner_entry_id === (int) ($index === 0 ? $fixture->home_entry_id : $fixture->away_entry_id),
                'tipped' => null, 'outcome' => null, 'tip' => null, 'tipped_at' => null, 'tip_order' => null, 'score' => null,
            ];

            if ($team && ! $team->is_bot) {
                $tip = $tips->get($team->user_id);
                $side['tipped'] = $tip !== null;

                if ($tip && ($phase === self::PLAYED || ($phase === self::CLOSED && $premium))) {
                    $side['tip'] = $tip->score($matchday?->is_home);
                    $side['tipped_at'] = $tip->saved_at;
                    $side['tip_order'] = $tip->save_order;
                } elseif ($tip && $matchday && ($phase === self::CLOSED || $premium)) {
                    $side['outcome'] = self::outcome($tip, $matchday);
                }
            }

            // Po wynikach pełne rozliczenie (także boty).
            if ($team && ($score = $scores->get($team->id))) {
                $side['tipped'] = $score->has_tip;
                $side['tip'] = $score->has_tip ? $matchday->orderScore($score->tip_lech, $score->tip_opponent) : null;
                $side['tipped_at'] = $score->tipped_at;
                $side['tip_order'] = $score->tip_order;
                $side['score'] = $score;
            }

            $side['lineup'] = $team && $matchday ? self::lineup($team, $side['score'], $matchday, $set, $phase, $premium) : null;
            $side['questions'] = $team && $matchday && ! $team->is_bot ? self::questions($team->user_id, $matchday, $set->value, $phase, $premium) : null;

            $sides[] = $side;
        }

        return [
            'phase' => $phase,
            'premium' => $premium,
            'played' => $fixture->isPlayed(),
            'score' => $fixture->isPlayed() ? $fixture->score() : null,
            'by_time' => $fixture->isPlayed() && (bool) $fixture->decided_by_time,
            'sides' => $sides,
        ];
    }

    /**
     * Wystawieni zawodnicy strony meczu (desygnowanie, Support\Squad) z widocznością jak typ:
     * przed gwizdkiem wszyscy widzą liczbę, premium pozycje; po gwizdku wszyscy widzą pozycje (B O P N), premium nazwiska;
     * po rozliczeniu nazwiska widzą wszyscy.
     * Bot wystawia skład przy przeliczeniu kolejki, więc przed wynikami nic nie pokazujemy.
     *
     * @return array{count: int, positions: array<string, int>|null, names: array<int, array{id: int, label: string, position: string, name: string, tone: string|null, points: int|null}>|null}|null
     */
    private static function lineup(SeasonTeam $team, ?TeamScore $score, Matchday $matchday, CompetitionType $set, string $phase, bool $premium): ?array
    {
        $userId = $score ? $score->user_id : $team->user_id;
        $botId = $score ? $score->bot_id : $team->bot_id;

        if ($userId === null && $phase !== self::PLAYED) {
            return null;
        }

        $picks = DesignatedPlayer::with('player')->where('matchday_id', $matchday->id)->where('score_set', $set->value)
            ->where($userId !== null ? 'user_id' : 'bot_id', $userId ?? $botId)
            ->get()->filter(fn (DesignatedPlayer $d) => $d->player !== null)
            ->sortBy(fn (DesignatedPlayer $d) => array_search($d->player?->position->value, PlayerPosition::values(), true));
        $players = $picks->map(fn (DesignatedPlayer $d) => $d->player)->filter();

        $positions = [];
        foreach (PlayerPosition::cases() as $position) {
            $positions[$position->short()] = $players->where('position', $position)->count();
        }

        $showPositions = $phase !== self::OPEN || $premium;
        // Po rozliczeniu kolejki skład to już historia meczu: nazwiska widzą wszyscy.
        $showNames = $phase === self::PLAYED || ($phase !== self::OPEN && $premium);

        return [
            'count' => $players->count(),
            'positions' => $showPositions ? $positions : null,
            // Po rozliczeniu: 'attack' = punkty ataku dla nas (gol, asysta), 'defense' = punkty obrony (czyste konto).
            'names' => $showNames ? $picks->map(fn (DesignatedPlayer $d) => [
                'id' => $d->lech_player_id,
                'label' => $d->player?->position->short().' '.$d->player?->name,
                'position' => (string) $d->player?->position->short(),
                'name' => (string) $d->player?->name,
                'tone' => $phase !== self::PLAYED ? null : ((int) $d->attack > 0 ? 'attack' : ((int) $d->defense > 0 ? 'defense' : null)),
                // Po rozliczeniu: punkty zawodnika dla drużyny (atak + obrona), jak na stronie „Na żywo”.
                'points' => $phase === self::PLAYED ? (int) $d->attack + (int) $d->defense : null,
            ])->values()->all() : null,
        ];
    }

    /**
     * Pytania kolejki rywala w zestawie rozgrywek: wszyscy widzą, na ile pytań odpowiedział, premium (i wszyscy
     * po wynikach) także ile wybrał ataków (miecze) i obron (tarcze), ale nie przy których pytaniach.
     * Po wynikach dochodzi pełna lista (items): pytanie, odpowiedź gracza, strona bonusu i rozstrzygnięcie
     * (hit, miss, void, pending, none), a attack_missed / defense_missed mówią, że pudło wyzerowało bonus tej strony.
     * Brak pytań w zestawie albo brak gracza (bot, wolny los) = null.
     *
     * @return array{total: int, answered: int, attack: int|null, defense: int|null, items?: list<array{text: string, answer: bool|null, side: string|null, correct: bool|null, result: string}>, attack_missed?: bool, defense_missed?: bool}|null
     */
    private static function questions(?int $userId, Matchday $matchday, string $set, string $phase, bool $premium): ?array
    {
        if ($userId === null) {
            return null;
        }

        $questions = Questions::for($matchday, $set);

        if ($questions->isEmpty()) {
            return null;
        }

        $answers = QuestionAnswer::whereIn('matchday_question_id', $questions->pluck('id'))->where('user_id', $userId)->get()->keyBy('matchday_question_id');
        $sides = $answers->pluck('side');
        $split = $premium || $phase === self::PLAYED;

        $info = [
            'total' => $questions->count(),
            'answered' => $answers->count(),
            'attack' => $split ? $sides->filter(fn ($side) => $side === 'attack')->count() : null,
            'defense' => $split ? $sides->filter(fn ($side) => $side === 'defense')->count() : null,
        ];

        if ($phase !== self::PLAYED) {
            return $info;
        }

        // Po wynikach: odpowiedzi przy pytaniach i to, czy weszły (te same zasady co Questions::bonus).
        $bonus = Questions::bonus($questions, $answers);
        $items = [];
        foreach ($questions as $question) {
            $answer = $answers->get($question->id);
            $result = match (true) {
                $answer === null => 'none',
                $question->voided => 'void',
                $question->correct === null => 'pending',
                $answer->answer === $question->correct => 'hit',
                default => 'miss',
            };
            $items[] = [
                'text' => $question->text,
                'answer' => $answer?->answer,
                'side' => $answer ? ($answer->side === 'defense' ? 'defense' : 'attack') : null,
                'correct' => $question->voided ? null : $question->correct,
                'result' => $result,
            ];
        }

        return $info + ['items' => $items, 'attack_missed' => $bonus['attack_missed'], 'defense_missed' => $bonus['defense_missed']];
    }

    /**
     * Bilans bezpośredni z rywalem (człowiek albo bot) ze wszystkich sezonów i rozgrywek, razem ze sparingami
     * (13.12.2026, oznaczone 'friendly'), oraz historia spotkań od ostatniego do pierwszego.
     *
     * @return array{won: int, drawn: int, lost: int, meetings: array<int, array{season: string, competition: string, round: int, score: string, outcome: string, friendly: bool, color: string}>}
     */
    public static function headToHead(User $viewer, SeasonTeam $rival): array
    {
        // Liczą się tylko kolejki, w których oba miejsca zajmowali ci właściciele (gracz za bota nie przejmuje meczów bota):
        // strony meczu z team_scores kolejki, całość w SQL (16.10.2026).
        // Wpisy rozgrywek obu stron zawężają mecze (indeksy home/away_entry_id), właściciela kolejki sprawdza team_scores.
        $mine = self::ownerEntryIds($viewer->id, null);
        $theirs = self::ownerEntryIds($rival->user_id, $rival->bot_id);
        $filter = fn (QueryBuilder $q) => $rival->user_id ? $q->where('rs.user_id', $rival->user_id) : $q->whereNull('rs.user_id')->where('rs.bot_id', $rival->bot_id);

        $items = $mine === [] || $theirs === [] ? [] : self::fixtureMeetings($viewer->id, $mine, $theirs, $filter);
        $friendlies = Friendly::with('matchday')->where('status', Friendly::ACCEPTED)->whereNotNull('settled_at')
            ->where(fn ($q) => $rival->user_id
                ? $q->where(fn ($w) => $w->where('challenger_id', $viewer->id)->where('opponent_id', $rival->user_id))
                    ->orWhere(fn ($w) => $w->where('challenger_id', $rival->user_id)->where('opponent_id', $viewer->id))
                : $q->where('challenger_id', $viewer->id)->where('opponent_bot_id', $rival->bot_id))
            ->get();
        $items = [...$items, ...self::friendlyMeetings($viewer->id, $friendlies)];

        return self::summary($items);
    }

    /**
     * Wpisy rozgrywek zespołów właściciela (wszystkie sezony), raz na żądanie: panel rywali liczy bilans z każdym rywalem
     * osobno i za każdym razem potrzebował wpisów oglądającego (28.12.2026).
     *
     * @return list<int>
     */
    private static function ownerEntryIds(?int $userId, ?int $botId): array
    {
        return once(fn (): array => array_values(CompetitionEntry::whereIn('season_team_id', PlayerStats::ownerTeamIds($userId, $botId))
            ->pluck('id')->map(fn ($id) => (int) $id)->all()));
    }

    /**
     * Rachunki do wyrównania (13.12.2026): rywale (user_id), z którymi gracz przegrał ostatnie spotkanie albo ma ujemny
     * bilans, we wszystkich rozgrywkach i sparingach. user_id => powód do plakietki („rewanż za 1:3 w Pucharze Polski”).
     *
     * @param  array<int, int>  $rivalIds
     * @return array<int, string>
     */
    public static function grudges(int $viewerId, array $rivalIds): array
    {
        if ($rivalIds === []) {
            return [];
        }
        $mine = CompetitionEntry::whereIn('season_team_id', PlayerStats::ownerTeamIds($viewerId, null))->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $items = $mine === [] ? [] : self::fixtureMeetings($viewerId, $mine, null, fn (QueryBuilder $q) => $q->whereIn('rs.user_id', $rivalIds));
        $friendlies = Friendly::with('matchday')->where('status', Friendly::ACCEPTED)->whereNotNull('settled_at')
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('challenger_id', $viewerId)->whereIn('opponent_id', $rivalIds))
                ->orWhere(fn ($w) => $w->whereIn('challenger_id', $rivalIds)->where('opponent_id', $viewerId)))
            ->get();
        $items = [...$items, ...self::friendlyMeetings($viewerId, $friendlies)];

        $byRival = [];
        foreach ($items as $item) {
            $byRival[$item['rival']][] = $item;
        }

        $out = [];
        foreach ($byRival as $rivalId => $list) {
            $h2h = self::summary($list);
            $last = $h2h['meetings'][0];
            if ($last['outcome'] === 'L') {
                $out[$rivalId] = __('revenge for :score (:competition)', ['score' => $last['score'], 'competition' => $last['competition']]);
            } elseif ($h2h['lost'] > $h2h['won']) {
                $out[$rivalId] = __('record :won–:drawn–:lost', ['won' => $h2h['won'], 'drawn' => $h2h['drawn'], 'lost' => $h2h['lost']]);
            }
        }

        return $out;
    }

    /**
     * Mecze o stawkę widza (z rywalami z $filter na team_scores rs) jako spotkania do bilansu.
     *
     * @param  array<int, int>  $mine
     * @param  array<int, int>|null  $theirs  wpisy rozgrywek rywala (null: dowolni rywale z $filter)
     * @param  \Closure(QueryBuilder): mixed  $filter
     * @return list<array<string, mixed>>
     */
    private static function fixtureMeetings(int $viewerId, array $mine, ?array $theirs, \Closure $filter): array
    {
        $rows = DB::query()->fromSub(
            self::h2hSide($viewerId, $filter, $mine, $theirs, 'home_entry_id', 'away_entry_id', 'rs.user_id as rival, c.id as cid, c.season_id, c.name as competition_name, c.type as competition_type, f.round, f.id as fid,
                f.home_goals as mine, f.away_goals as theirs, f.decided_by_time,
                CASE WHEN f.winner_entry_id IS NULL THEN 0 WHEN f.winner_entry_id = f.home_entry_id THEN 1 ELSE -1 END as tb, se.number as sn')
                ->unionAll(self::h2hSide($viewerId, $filter, $mine, $theirs, 'away_entry_id', 'home_entry_id', 'rs.user_id as rival, c.id as cid, c.season_id, c.name as competition_name, c.type as competition_type, f.round, f.id as fid,
                f.away_goals as mine, f.home_goals as theirs, f.decided_by_time,
                CASE WHEN f.winner_entry_id IS NULL THEN 0 WHEN f.winner_entry_id = f.away_entry_id THEN 1 ELSE -1 END as tb, se.number as sn')),
            'x')
            ->get();

        $seasons = Season::whereIn('id', $rows->pluck('season_id')->unique())->get()->keyBy('id');
        $competitions = Competition::whereIn('id', $rows->pluck('cid')->unique())->get()->keyBy('id');
        $out = [];
        foreach ($rows as $row) {
            $for = (int) $row->mine;
            $against = (int) $row->theirs;
            // Remis rozstrzygnięty czasem typu (puchar) liczymy jako wygraną albo porażkę.
            $outcome = $for === $against && (int) $row->tb !== 0
                ? ((int) $row->tb > 0 ? 'W' : 'L')
                : ($for > $against ? 'W' : ($for === $against ? 'D' : 'L'));
            $out[] = [
                'rival' => (int) $row->rival,
                'sort' => [(int) $row->sn, (int) $row->round, 0, (int) $row->fid],
                'season' => (string) $seasons->get((int) $row->season_id)?->roman_number,
                'competition' => $row->competition_name ?: (CompetitionType::tryFrom((string) $row->competition_type)?->label() ?? ''),
                'round' => (int) $row->round,
                'score' => $for.':'.$against.($row->decided_by_time ? ' '.__('(pen.)') : ''),
                'outcome' => $outcome,
                'friendly' => false,
                'color' => $competitions->get((int) $row->cid)?->trophyKey() ?? 'league_1',
            ];
        }

        return $out;
    }

    /**
     * Rozliczone sparingi widza jako spotkania do bilansu.
     *
     * @param  iterable<int, Friendly>  $friendlies
     * @return list<array<string, mixed>>
     */
    private static function friendlyMeetings(int $viewerId, iterable $friendlies): array
    {
        $out = [];
        $seasons = [];
        foreach ($friendlies as $friendly) {
            $matchday = $friendly->matchday;
            $season = $matchday ? ($seasons[$matchday->season_id] ??= Season::find($matchday->season_id)) : null;
            [$for, $against] = $friendly->scoreFor($viewerId) ?? [0, 0];
            $out[] = [
                'rival' => (int) ($friendly->challenger_id === $viewerId ? $friendly->opponent_id : $friendly->challenger_id),
                'sort' => [(int) $season?->number, (int) $matchday?->number, 1, (int) $friendly->id],
                'season' => (string) $season?->roman_number,
                'competition' => __('Friendly'),
                'round' => (int) $matchday?->number,
                'score' => $for.':'.$against,
                'outcome' => $for > $against ? 'W' : ($for === $against ? 'D' : 'L'),
                'friendly' => true,
                'color' => Friendlies::COLORS,
            ];
        }

        return $out;
    }

    /**
     * Bilans ze spotkań, od ostatniego do pierwszego.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{won: int, drawn: int, lost: int, meetings: array<int, array{season: string, competition: string, round: int, score: string, outcome: string, friendly: bool, color: string}>}
     */
    private static function summary(array $items): array
    {
        usort($items, fn (array $a, array $b) => $b['sort'] <=> $a['sort']);
        $out = ['won' => 0, 'drawn' => 0, 'lost' => 0, 'meetings' => []];
        foreach ($items as $item) {
            $out[['W' => 'won', 'D' => 'drawn', 'L' => 'lost'][$item['outcome']]]++;
            $out['meetings'][] = [
                'season' => (string) $item['season'],
                'competition' => (string) $item['competition'],
                'round' => (int) $item['round'],
                'score' => (string) $item['score'],
                'outcome' => (string) $item['outcome'],
                'friendly' => (bool) $item['friendly'],
                'color' => (string) $item['color'],
            ];
        }

        return $out;
    }

    /**
     * Mecze widza z rywalem jedną stroną (widz gospodarzem albo gościem).
     *
     * @param  \Closure(QueryBuilder): mixed  $rivalFilter  zawężenie strony rywala (team_scores rs)
     * @param  array<int, int>  $mineIds  wpisy rozgrywek widza
     * @param  array<int, int>|null  $theirIds  wpisy rozgrywek rywala (null: bez zawężenia)
     * @param  literal-string  $select
     */
    private static function h2hSide(int $viewerId, \Closure $rivalFilter, array $mineIds, ?array $theirIds, string $mine, string $theirs, string $select): QueryBuilder
    {
        $query = DB::table('fixtures as f')
            ->join('competitions as c', 'c.id', '=', 'f.competition_id')
            ->join('seasons as se', 'se.id', '=', 'c.season_id')
            ->join('matchdays as fm', fn (JoinClause $j) => $j->on('fm.season_id', '=', 'c.season_id')->on('fm.number', '=', 'f.round'))
            ->join('competition_entries as me', 'me.id', '=', 'f.'.$mine)
            ->join('competition_entries as re', 're.id', '=', 'f.'.$theirs)
            ->join('team_scores as ms', fn (JoinClause $j) => $j->on('ms.matchday_id', '=', 'fm.id')
                ->on('ms.season_team_id', '=', 'me.season_team_id')
                ->on('ms.score_set', '=', DB::raw(GameStars::SCORE_SET_SQL)))
            ->join('team_scores as rs', fn (JoinClause $j) => $j->on('rs.matchday_id', '=', 'fm.id')
                ->on('rs.season_team_id', '=', 're.season_team_id')
                ->on('rs.score_set', '=', DB::raw(GameStars::SCORE_SET_SQL)))
            ->whereIn('f.'.$mine, $mineIds)
            ->when($theirIds !== null, fn ($q) => $q->whereIn('f.'.$theirs, $theirIds))
            ->whereNotNull('f.home_goals')
            ->where('ms.user_id', $viewerId);
        $rivalFilter($query);

        return $query->selectRaw($select);
    }

    /** Rozstrzygnięcie z perspektywy Lecha. */
    /** Rozstrzygnięcie typu do kafelka: „Lech”, „Remis” albo nazwa rywala Lecha. */
    private static function outcome(Tip $tip, Matchday $matchday): string
    {
        return match (true) {
            $tip->lech_goals > $tip->opponent_goals => 'Lech',
            $tip->lech_goals < $tip->opponent_goals => $matchday->opponent ?: __('Rival'),
            default => __('Draw'),
        };
    }
}
