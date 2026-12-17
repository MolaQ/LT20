<?php

namespace App\Support;

use App\Enums\MatchdayStatus;
use App\Enums\PlayerPosition;
use App\Models\Competition;
use App\Models\DesignatedPlayer;
use App\Models\Fixture;
use App\Models\Friendly;
use App\Models\Matchday;
use App\Models\MatchdayQuestion;
use App\Models\QuestionAnswer;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\TeamScore;
use App\Models\Tip;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * „Moja drużyna gra” (03.12.2026): wszystkie pojedynki zespołu gracza w kolejce na jednej stronie, po panelu na rozgrywki
 * (i sparing). Na żywo liczby i zakresy z App\Support\LiveScore, po przeliczeniu kolejki wyniki zapisane w team_scores.
 * Przy każdej stronie pojedynku rozpiska, skąd są punkty: typ (co trafiony), każdy wystawiony zawodnik (gol, asysta,
 * czyste konto, samo doświadczenie, odpoczynek) i każde pytanie (trafione, czeka, pudło, które zeruje bonus strony).
 *
 * Link w menu „Więcej”: w trakcie meczu „{drużyna} gra” z kropką na żywo, potem „{drużyna}: ostatnie spotkania”.
 */
final class LiveTeam
{
    /**
     * Link do strony w menu „Więcej” (null: gracz bez zespołu w sezonie albo jeszcze żadnej kolejki).
     *
     * @return array{label: string, url: string, live: bool}|null
     */
    public static function link(?User $user): ?array
    {
        if ($user === null) {
            return null;
        }
        $season = Season::current();
        $team = $season ? SeasonTeam::where('season_id', $season->id)->where('user_id', $user->id)->first() : null;
        if ($season === null || $team === null) {
            return null;
        }
        if (LiveScore::current($season->id) !== null) {
            return ['label' => __(':team is playing', ['team' => $team->name]), 'url' => route('my-live'), 'live' => true];
        }
        if (! Matchday::where('season_id', $season->id)->where('status', MatchdayStatus::Played->value)->exists() && PreMatch::matchday($season->id) === null) {
            return null;
        }

        return ['label' => __(':team: recent games', ['team' => $team->name]), 'url' => route('my-live'), 'live' => false];
    }

    /**
     * Strona drużyny: kolejka na żywo albo ostatnia przeliczona, nazwa zespołu i panele pojedynków.
     *
     * @return array{live: bool, matchday: Matchday, team: string, panels: list<array<string, mixed>>, snapshot: array<string, mixed>|null, upcoming: array{matchday: Matchday}|null}|null
     */
    public static function view(User $user): ?array
    {
        $season = Season::current();
        $team = $season ? SeasonTeam::where('season_id', $season->id)->where('user_id', $user->id)->first() : null;
        if ($season === null || $team === null) {
            return null;
        }

        $matchday = LiveScore::current($season->id);
        if ($matchday !== null) {
            $snapshot = LiveScore::snapshot($matchday);
            $panels = self::withOdds($matchday, self::livePanels($matchday, $team, $snapshot), $snapshot);

            return ['live' => true, 'matchday' => $matchday, 'team' => $team->name, 'panels' => $panels, 'snapshot' => $snapshot, 'upcoming' => null];
        }

        // Najbliższa kolejka otwarta do typowania: wtedy ostatnia pokazuje same wyniki (szanse przed meczem są tylko w oknie pojedynku).
        $next = PreMatch::matchday($season->id);
        $upcoming = $next ? ['matchday' => $next] : null;

        $matchday = Matchday::where('season_id', $season->id)->where('status', MatchdayStatus::Played->value)->orderByDesc('number')->first();
        if ($matchday === null) {
            return $next ? ['live' => false, 'matchday' => $next, 'team' => $team->name, 'panels' => [], 'snapshot' => null, 'upcoming' => $upcoming] : null;
        }

        $panels = self::finalPanels($matchday, $team);
        foreach ($panels as $i => $panel) {
            $panels[$i]['history'] = LiveOdds::history($matchday, self::historyKey($panel));
        }

        return ['live' => false, 'matchday' => $matchday, 'team' => $team->name, 'panels' => $panels, 'snapshot' => null, 'upcoming' => $upcoming];
    }

    /**
     * Panele na żywo: pojedynki zespołu w rozgrywkach kolejki i sparingi, zespół gracza zawsze po lewej.
     *
     * @param  array<string, mixed>  $snapshot
     * @return list<array<string, mixed>>
     */
    private static function livePanels(Matchday $matchday, SeasonTeam $team, array $snapshot): array
    {
        $club = Squad::clubKey($team->user_id, $team->bot_id);
        /** @var array<int, array<string, mixed>> $fixtures */
        $fixtures = $snapshot['fixtures'] ?? [];
        /** @var array<string, array<string, mixed>> $sides */
        $sides = $snapshot['sides'] ?? [];
        [$lech, $opponent] = $snapshot['score'];
        $final = ($snapshot['phase'] ?? '') === 'full_time';

        $mine = array_filter($fixtures, fn (array $f) => str_starts_with((string) $f['home_key'], $club.'|') || str_starts_with((string) ($f['away_key'] ?? ''), $club.'|'));
        $models = Fixture::with(self::teamRelations())->whereIn('id', array_keys($mine))->get()->keyBy('id');

        $panels = [];
        foreach ($mine as $id => $fx) {
            $model = $models->get($id);
            $panel = $model instanceof Fixture ? self::livePanel($matchday, $model, $fx, $sides, [(int) $lech, (int) $opponent], $final) : null;
            if ($panel !== null) {
                $panels[] = self::teamOf($model, 'home')?->id === $team->id ? $panel : self::swap($panel);
            }
        }

        foreach ($snapshot['friendlies'] ?? [] as $id => $fx) {
            if (! str_starts_with((string) $fx['home_key'], $club.'|') && ! str_starts_with((string) $fx['away_key'], $club.'|')) {
                continue;
            }
            $friendly = Friendly::with(['challenger:id,name,team_name', 'opponent:id,name,team_name'])->find($id);
            if (! $friendly instanceof Friendly) {
                continue;
            }
            $panel = [
                'key' => 's'.$id,
                'kind' => 'friendly',
                'competition' => __('Friendly'),
                'trophy' => null,
                'tiebreak' => false,
                'fixture' => $fx,
                'home' => self::side($matchday, self::userTeam($friendly->challenger, $matchday), (string) $friendly->challenger_set, $sides[$fx['home_key']] ?? null, [$lech, $opponent], $final),
                'away' => self::side($matchday, $friendly->opponent_bot_id !== null
                    ? SeasonTeam::where('season_id', $matchday->season_id)->where('bot_id', $friendly->opponent_bot_id)->first()
                    : self::userTeam($friendly->opponent, $matchday), (string) $friendly->opponent_set, $sides[$fx['away_key']] ?? null, [$lech, $opponent], $final),
            ];
            // Sparingi bez pytań (13.12.2026): odpowiedzi z zestawu sparingu (np. automatu) nie pokazujemy.
            $panel['home']['questions'] = $panel['away']['questions'] = ['attack' => [], 'defense' => []];
            $panels[] = $friendly->challenger_id === $team->user_id ? $panel : self::swap($panel);
        }

        return $panels;
    }

    /**
     * Panele po przeliczeniu kolejki: wyniki meczów z bazy, rozpiska z team_scores i zapisanych wyborów zawodników.
     *
     * @return list<array<string, mixed>>
     */
    private static function finalPanels(Matchday $matchday, SeasonTeam $team): array
    {
        $fixtures = Fixture::with(self::teamRelations())
            ->whereHas('competition', fn ($q) => $q->where('season_id', $matchday->season_id))
            ->where('round', $matchday->number)
            ->whereNotNull('home_goals')
            ->where(fn ($q) => $q->whereHas('home', fn ($h) => $h->where('season_team_id', $team->id))
                ->orWhereHas('away', fn ($a) => $a->where('season_team_id', $team->id)))
            ->get();
        $scores = TeamScore::where('matchday_id', $matchday->id)->get()->groupBy('season_team_id');

        $panels = [];
        foreach ($fixtures as $model) {
            $panel = self::finalPanel($matchday, $model, $scores);
            if ($panel !== null) {
                $panels[] = self::teamOf($model, 'home')?->id === $team->id ? $panel : self::swap($panel);
            }
        }

        return $panels;
    }

    /**
     * Jeden pojedynek z dowolnej kolejki (okno pojedynku na stronie wyników): na żywo z szansami albo po przeliczeniu.
     * Zespół oglądającego po lewej, gdy gra w tym meczu, inaczej gospodarz.
     *
     * @return array{live: bool, matchday: Matchday, panel: array<string, mixed>, snapshot: array<string, mixed>|null}|null
     */
    public static function fixtureView(Fixture $fixture, ?User $user): ?array
    {
        $fixture->loadMissing(self::teamRelations());
        $competition = $fixture->competition;
        if (! $competition instanceof Competition) {
            return null;
        }
        $matchday = Matchday::where('season_id', $competition->season_id)->where('number', $fixture->round)->first();
        if ($matchday === null) {
            return null;
        }
        $mine = $user !== null && (self::teamOf($fixture, 'away')?->user_id === $user->id);

        if (LiveScore::isLive($matchday)) {
            $snapshot = LiveScore::snapshot($matchday);
            $fx = $snapshot['fixtures'][$fixture->id] ?? null;
            /** @var array<string, array<string, mixed>> $sides */
            $sides = $snapshot['sides'] ?? [];
            $score = [(int) $snapshot['score'][0], (int) $snapshot['score'][1]];
            $panel = is_array($fx) ? self::livePanel($matchday, $fixture, $fx, $sides, $score, ($snapshot['phase'] ?? '') === 'full_time') : null;
            if ($panel === null) {
                return null;
            }
            $panel = $mine ? self::swap($panel) : $panel;
            $panels = self::withOdds($matchday, [$panel], $snapshot);

            return ['live' => true, 'matchday' => $matchday, 'panel' => $panels[0], 'snapshot' => $snapshot];
        }

        if ($fixture->home_goals === null) {
            return null;
        }
        $panel = self::finalPanel($matchday, $fixture, TeamScore::where('matchday_id', $matchday->id)->get()->groupBy('season_team_id'));
        if ($panel === null) {
            return null;
        }
        $panel = $mine ? self::swap($panel) : $panel;
        $panel['history'] = LiveOdds::history($matchday, self::historyKey($panel));

        return ['live' => false, 'matchday' => $matchday, 'panel' => $panel, 'snapshot' => null];
    }

    /**
     * Szanse i historia szans dla paneli na żywo (historia osobno dla każdej strony patrzenia). Każdy punkt historii
     * ma opis, co się zmieniło w pojedynku (gol, pytanie, zawodnicy, typ).
     *
     * @param  list<array<string, mixed>>  $panels
     * @param  array<string, mixed>  $snapshot
     * @return list<array<string, mixed>>
     */
    private static function withOdds(Matchday $matchday, array $panels, array $snapshot): array
    {
        $score = [(int) $snapshot['score'][0], (int) $snapshot['score'][1]];
        $phase = (string) $snapshot['phase'];
        $label = $matchday->resultLine($score[0], $score[1]).' · '.LiveScore::phaseLabel($phase);
        foreach ($panels as $i => $panel) {
            $odds = LiveOdds::duel($matchday, $panel, $score, $phase);
            $panels[$i]['odds'] = $odds;
            $panels[$i]['history'] = LiveOdds::track($matchday, self::historyKey($panel), $odds, $label, self::state($panel),
                fn (array $before, array $after) => self::describe($panel, $before, $after));
        }

        return $panels;
    }

    /**
     * Po zmianie w protokole albo w pytaniach (LiveScore::touch): punkt historii szans dla każdego pojedynku z ludźmi
     * w kolejce, od razu, a nie dopiero przy otwarciu strony. Dzięki temu każda zmiana ma swój punkt na wykresie.
     */
    public static function trackAll(int $matchdayId): void
    {
        $matchday = Matchday::find($matchdayId);
        if (! $matchday instanceof Matchday || ! LiveScore::isLive($matchday)) {
            return;
        }
        $snapshot = LiveScore::snapshot($matchday);
        /** @var array<int, array<string, mixed>> $fixtures */
        $fixtures = $snapshot['fixtures'] ?? [];
        /** @var array<string, array<string, mixed>> $sides */
        $sides = $snapshot['sides'] ?? [];
        $score = [(int) $snapshot['score'][0], (int) $snapshot['score'][1]];
        $final = ($snapshot['phase'] ?? '') === 'full_time';
        $models = Fixture::with(self::teamRelations())->whereIn('id', array_keys($fixtures))->get()->keyBy('id');

        $panels = [];
        foreach ($fixtures as $id => $fx) {
            $model = $models->get($id);
            if (! $model instanceof Fixture || (self::teamOf($model, 'home')?->user_id === null && self::teamOf($model, 'away')?->user_id === null)) {
                continue;
            }
            $panel = self::livePanel($matchday, $model, $fx, $sides, $score, $final);
            if ($panel !== null) {
                $panels[] = $panel;
                $panels[] = self::swap($panel);
            }
        }
        self::withOdds($matchday, $panels, $snapshot);
    }

    /**
     * Stan pojedynku do historii: gole i składniki obu stron.
     *
     * @param  array<string, mixed>  $panel
     * @return array<string, mixed>
     */
    private static function state(array $panel): array
    {
        $side = function (string $key) use ($panel): array {
            $n = $panel[$key]['numbers'] ?? [];

            return [
                'goals' => (int) ($panel['fixture'][$key]['now'] ?? 0),
                'tip' => (int) ($n['tip']['now'] ?? 0),
                'players' => (int) ($n['players']['now'] ?? 0),
                'clean' => (int) ($n['clean']['now'] ?? 0),
                'qa' => [(int) ($n['qa']['hits'] ?? 0), (string) ($n['qa']['state'] ?? '')],
                'qd' => [(int) ($n['qd']['hits'] ?? 0), (string) ($n['qd']['state'] ?? '')],
            ];
        };

        return ['home' => $side('home'), 'away' => $side('away')];
    }

    /**
     * Co się zmieniło w pojedynku między dwoma punktami historii (najważniejsze najpierw, najwyżej dwie rzeczy).
     *
     * @param  array<string, mixed>  $panel
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private static function describe(array $panel, array $before, array $after): ?string
    {
        $home = (string) $panel['home']['name'];
        $away = (string) $panel['away']['name'];
        $b = fn (string $side, string $key) => $before[$side][$key] ?? null;
        $a = fn (string $side, string $key) => $after[$side][$key] ?? null;
        $parts = [];
        if ($b('home', 'goals') !== $a('home', 'goals') || $b('away', 'goals') !== $a('away', 'goals')) {
            $parts[] = __(':home :score :away', ['home' => $home, 'score' => $a('home', 'goals').':'.$a('away', 'goals'), 'away' => $away]);
        }
        foreach (['home' => $home, 'away' => $away] as $side => $team) {
            $texts = [
                'qa' => [__(':team: a miss in attack', ['team' => $team]), __(':team: an attack question went in', ['team' => $team])],
                'qd' => [__(':team: a miss in defence', ['team' => $team]), __(':team: a defence question went in', ['team' => $team])],
            ];
            foreach ($texts as $key => [$miss, $hit]) {
                [$hitsBefore, $stateBefore] = $b($side, $key) ?? [0, ''];
                [$hitsAfter, $stateAfter] = $a($side, $key) ?? [0, ''];
                if ($stateAfter === 'lost' && $stateBefore !== 'lost') {
                    $parts[] = $miss;
                } elseif ($hitsAfter > $hitsBefore) {
                    $parts[] = $hit;
                }
            }
            if ((int) $a($side, 'players') > (int) $b($side, 'players')) {
                $parts[] = __(':team: +:n from players', ['team' => $team, 'n' => (int) $a($side, 'players') - (int) $b($side, 'players')]);
            }
            if ((int) $a($side, 'clean') < (int) $b($side, 'clean')) {
                $parts[] = __(':team: clean sheet lost', ['team' => $team]);
            }
            if ($a($side, 'tip') !== $b($side, 'tip')) {
                $parts[] = __(':team: :n for the tip', ['team' => $team, 'n' => (int) $a($side, 'tip')]);
            }
        }

        return $parts === [] ? null : implode(' · ', array_slice($parts, 0, 2));
    }

    /** @param  array<string, mixed>  $panel */
    private static function historyKey(array $panel): string
    {
        return $panel['key'].'.'.($panel['home']['team_id'] ?? 0);
    }

    /**
     * Panel meczu na żywo (gospodarz po lewej).
     *
     * @param  array<string, mixed>  $fx
     * @param  array<string, array<string, mixed>>  $sides
     * @param  array{0: int, 1: int}  $score
     * @return array<string, mixed>|null
     */
    private static function livePanel(Matchday $matchday, Fixture $model, array $fx, array $sides, array $score, bool $final): ?array
    {
        if (! $model->competition instanceof Competition) {
            return null;
        }
        $set = $model->competition->type->scoreSet()->value;
        $home = self::teamOf($model, 'home');
        $away = self::teamOf($model, 'away');

        return [
            'key' => 'f'.$model->id,
            'kind' => 'fixture',
            'competition' => $model->competition->name ?: $model->competition->type->label(),
            'trophy' => CompetitionColors::keyOf($model->competition),
            'tiebreak' => $model->competition->type->decidedByTime($model->round),
            'fixture' => $fx,
            'home' => self::side($matchday, $home, $set, $sides[$fx['home_key']] ?? null, $score, $final),
            'away' => $fx['away_key'] ? self::side($matchday, $away, $set, $sides[$fx['away_key']] ?? null, $score, $final) : self::virtual($score[0], $score[1]),
        ];
    }

    /**
     * Panel przeliczonego meczu (gospodarz po lewej).
     *
     * @param  Collection<int|string, \Illuminate\Database\Eloquent\Collection<int, TeamScore>>  $scores
     * @return array<string, mixed>|null
     */
    private static function finalPanel(Matchday $matchday, Fixture $model, $scores): ?array
    {
        if (! $model->competition instanceof Competition) {
            return null;
        }
        $score = [(int) $matchday->lech_goals, (int) $matchday->opponent_goals];
        $set = $model->competition->type->scoreSet()->value;
        $home = self::teamOf($model, 'home');
        $away = self::teamOf($model, 'away');
        $homeGoals = (int) $model->home_goals;
        $awayGoals = (int) $model->away_goals;

        return [
            'key' => 'f'.$model->id,
            'kind' => 'fixture',
            'competition' => $model->competition->name ?: $model->competition->type->label(),
            'trophy' => CompetitionColors::keyOf($model->competition),
            'tiebreak' => $model->competition->type->decidedByTime($model->round),
            'fixture' => [
                'home' => ['now' => $homeGoals, 'min' => $homeGoals, 'max' => $homeGoals],
                'away' => ['now' => $awayGoals, 'min' => $awayGoals, 'max' => $awayGoals],
                'worst' => [$homeGoals, $awayGoals],
                'best' => [$homeGoals, $awayGoals],
                'decided' => true,
                'winner' => $model->winner_entry_id === null ? null : ($model->winner_entry_id === $model->home_entry_id ? 'home' : 'away'),
                'by_time' => (bool) $model->decided_by_time,
            ],
            'home' => self::side($matchday, $home, $set, self::fromScore($home ? $scores->get($home->id)?->firstWhere('score_set.value', $set) : null), $score, true),
            'away' => $model->isBye() ? self::virtual($score[0], $score[1]) : self::side($matchday, $away, $set, self::fromScore($away ? $scores->get($away->id)?->firstWhere('score_set.value', $set) : null), $score, true),
        ];
    }

    /**
     * Strona pojedynku z nazwą, liczbami (LiveScore::side albo z team_scores) i rozpiską składu oraz pytań.
     *
     * @param  array<string, mixed>|null  $numbers
     * @param  array{0: int, 1: int}  $score
     * @return array<string, mixed>
     */
    private static function side(Matchday $matchday, ?SeasonTeam $team, string $set, ?array $numbers, array $score, bool $final): array
    {
        $players = $team ? self::players($matchday, $team->user_id, $team->bot_id, $set, $final) : [];
        $tip = $numbers['tip_score'] ?? null;
        $hits = is_array($tip) ? Scoring::tip((int) $tip[0], (int) $tip[1], $score[0], $score[1]) : null;

        return [
            'team_id' => $team?->id,
            // Właściciel zespołu: konfetti po dokładnym wyniku tylko u niego (resources/js/celebrate.js).
            'user_id' => $team?->user_id,
            'name' => $team->name ?? '',
            'bot' => $team !== null && $team->user_id === null,
            // Herb zespołu w nagłówku karty strony (partials/live-side-card); null, gdy moduł herbów wyłączony.
            'crest' => $team !== null && Crests::enabled() ? Crests::of($team) : null,
            'numbers' => $numbers,
            'tip_hits' => $hits,
            'players' => $players,
            // Doświadczenie wystawionych zawodników w klubie razem z tym meczem (remis w pucharze).
            'experience' => round(array_sum(array_map(fn (array $p) => $p['status'] === 'resting' ? 0.0 : $p['bank'] + $p['experience'], $players)), 1),
            // Numer zapisu typu (remis w pucharze przy równym doświadczeniu: wcześniejszy typ wygrywa).
            'tip_order' => $team?->user_id ? Tip::where('matchday_id', $matchday->id)->where('user_id', $team->user_id)->value('save_order') : null,
            'questions' => $team?->user_id ? self::questions($matchday, $team->user_id, $set) : ['attack' => [], 'defense' => []],
        ];
    }

    /**
     * Wirtualny rywal w lidze z nieparzystą liczbą zespołów: Lech Poznań z golami prawdziwego meczu.
     *
     * @return array<string, mixed>
     */
    private static function virtual(int $lech, int $opponent): array
    {
        return ['team_id' => null, 'name' => Fixture::virtualOpponent(), 'bot' => false, 'virtual' => true, 'numbers' => null, 'tip_hits' => null, 'players' => [], 'experience' => 0.0,
            'questions' => ['attack' => [], 'defense' => []], 'lech' => [$lech, $opponent]];
    }

    /**
     * Liczby strony z zapisanego wyniku zespołu (wszystko pewne).
     *
     * @return array<string, mixed>|null
     */
    private static function fromScore(?TeamScore $row): ?array
    {
        if (! $row instanceof TeamScore) {
            return null;
        }
        $sure = fn (int $v, string $state = 'sure') => ['now' => $v, 'min' => $v, 'max' => $v, 'state' => $v > 0 ? $state : 'none'];
        $players = $row->offense_bonus - $row->question_offense;
        $clean = $row->defense_bonus - $row->question_defense;

        return [
            'has_tip' => $row->has_tip,
            'tip_score' => $row->has_tip ? [(int) $row->tip_lech, (int) $row->tip_opponent] : null,
            'tip' => $sure($row->tip_points),
            'players' => $sure($players),
            'qa' => $sure($row->question_offense) + ['hits' => $row->question_offense, 'open' => 0],
            'clean' => $sure($clean),
            'qd' => $sure($row->question_defense) + ['hits' => $row->question_defense, 'open' => 0],
            'attack' => $sure($row->offense),
            'defense' => $sure($row->defense_bonus),
            'own_goals' => $row->own_goals,
        ];
    }

    /**
     * Wystawieni zawodnicy klubu w typie rozgrywek: stan i wkład każdego (na żywo z protokołu, po przeliczeniu z zapisu).
     *
     * @return list<array{id: int, name: string, position: string, status: string, goals: int, assists: int, own_goals: int, clean: bool|null, attack: int, defense: int, experience: float, bank: float, on: int, off: int|null}>
     */
    public static function players(Matchday $matchday, ?int $userId, ?int $botId, string $set, bool $final): array
    {
        $picks = DesignatedPlayer::with('player:id,name,position,is_academy')
            ->where('matchday_id', $matchday->id)
            ->where('score_set', $set)
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId), fn ($q) => $q->whereNull('user_id')->where('bot_id', $botId))
            ->get();
        if ($picks->isEmpty()) {
            return [];
        }

        $settled = $matchday->status === MatchdayStatus::Played && $picks->every(fn (DesignatedPlayer $p) => $p->counted !== null);
        $report = Squad::report($matchday);
        // Kadra meczowa Lecha jeszcze niewpisana: nie wiadomo, kto zagra.
        $unknown = ! $settled && $report === [];
        // Doświadczenie zawodników zebrane w klubie przed tą kolejką (remis w pucharze liczy je razem z tym meczem).
        $bank = Squad::experienceBefore($matchday, $userId ? [$userId] : [], $botId && ! $userId ? [$botId] : [])[Squad::clubKey($userId, $botId)] ?? [];
        $locks = $settled ? [] : (Squad::locksForClubs($matchday, $userId ? [$userId] : [], $botId && ! $userId ? [$botId] : [])[Squad::clubKey($userId, $botId)] ?? []);

        $out = [];
        foreach ($picks as $pick) {
            if ($settled) {
                $v = [
                    'counted' => (bool) $pick->counted, 'goals' => $pick->goals, 'assists' => $pick->assists, 'own_goals' => $pick->own_goals,
                    'clean_sheet' => $pick->clean_sheet, 'attack' => $pick->attack, 'defense' => $pick->defense, 'experience' => $pick->experience,
                    'played' => $pick->play_time > 0,
                ];
            } else {
                $v = Squad::pickValues($pick, $report, $locks[$pick->lech_player_id] ?? null, $matchday);
                $v['played'] = $v['play_time'] > 0 || ($report[$pick->lech_player_id]['played'] ?? false);
            }
            $inSquad = isset($report[$pick->lech_player_id]);
            $status = match (true) {
                ! $v['counted'] => 'resting',
                $unknown => 'unknown',
                $v['played'] => 'played',
                $inSquad => 'bench',
                default => 'absent',
            };
            $out[] = [
                'id' => (int) $pick->lech_player_id,
                'name' => (string) $pick->player?->name,
                'position' => $pick->player?->position instanceof PlayerPosition ? $pick->player->position->value : '',
                'status' => $status,
                'goals' => (int) $v['goals'],
                'assists' => (int) $v['assists'],
                'own_goals' => (int) $v['own_goals'],
                'clean' => $v['clean_sheet'] === null ? null : (bool) $v['clean_sheet'],
                'attack' => (int) $v['attack'],
                'defense' => (int) $v['defense'],
                'experience' => round((float) $v['experience'], 1),
                'bank' => $v['counted'] ? round((float) ($bank[$pick->lech_player_id] ?? 0), 1) : 0.0,
                // Czas gry jak w protokole (zegar): punkt wejścia (-1 = nie wszedł) i zejścia.
                'on' => isset($report[$pick->lech_player_id]['on']) ? (int) $report[$pick->lech_player_id]['on'] : -1,
                'off' => isset($report[$pick->lech_player_id]['off']) ? (int) $report[$pick->lech_player_id]['off'] : null,
            ];
        }
        // Najpierw ci, którzy dają punkty, potem grający, ławka, poza kadrą i odpoczywający.
        $order = ['played' => 0, 'unknown' => 1, 'bench' => 2, 'absent' => 3, 'resting' => 4];
        usort($out, fn ($a, $b) => [-($a['attack'] + $a['defense']), $order[$a['status']]] <=> [-($b['attack'] + $b['defense']), $order[$b['status']]]);

        return $out;
    }

    /**
     * Pytania zestawu z odpowiedzią gracza, po stronach: trafione, czekające, pudło (zeruje bonus strony), unieważnione.
     *
     * @return array{attack: list<array{id: int, text: string, answer: bool, status: string}>, defense: list<array{id: int, text: string, answer: bool, status: string}>}
     */
    public static function questions(Matchday $matchday, int $userId, string $set): array
    {
        $questions = MatchdayQuestion::where('matchday_id', $matchday->id)->where('score_set', $set)->orderBy('position')->get();
        $answers = QuestionAnswer::where('user_id', $userId)->where('score_set', $set)->whereIn('matchday_question_id', $questions->pluck('id'))
            ->get()->keyBy('matchday_question_id');

        $out = ['attack' => [], 'defense' => []];
        foreach ($questions as $question) {
            $answer = $answers->get($question->id);
            if (! $answer instanceof QuestionAnswer) {
                continue;
            }
            $side = $answer->side === 'defense' ? 'defense' : 'attack';
            $out[$side][] = [
                'id' => $question->id,
                'text' => (string) $question->text,
                'answer' => (bool) $answer->answer,
                'status' => match (true) {
                    (bool) $question->voided => 'void',
                    $question->correct === null => 'open',
                    (bool) $answer->answer === (bool) $question->correct => 'hit',
                    default => 'miss',
                },
            ];
        }

        return $out;
    }

    /** @return list<string> */
    private static function teamRelations(): array
    {
        return ['competition', 'home.seasonTeam.user:id,name,team_name', 'home.seasonTeam.bot:id,name', 'away.seasonTeam.user:id,name,team_name', 'away.seasonTeam.bot:id,name'];
    }

    public static function teamOf(Fixture $fixture, string $side): ?SeasonTeam
    {
        $team = $fixture->{$side}?->seasonTeam;

        return $team instanceof SeasonTeam ? $team : null;
    }

    private static function userTeam(?User $user, Matchday $matchday): ?SeasonTeam
    {
        return $user ? SeasonTeam::where('season_id', $matchday->season_id)->where('user_id', $user->id)->first() : null;
    }

    /**
     * Zamiana stron, żeby zespół gracza był po lewej (najgorszy wynik gospodarza to odwrócony najlepszy gościa).
     *
     * @param  array<string, mixed>  $panel
     * @return array<string, mixed>
     */
    private static function swap(array $panel): array
    {
        $fx = $panel['fixture'];
        $winner = $fx['winner'] ?? null;
        $panel['fixture'] = ['home' => $fx['away'], 'away' => $fx['home'], 'worst' => array_reverse($fx['best']), 'best' => array_reverse($fx['worst']),
            'winner' => $winner === null ? null : ($winner === 'home' ? 'away' : 'home')] + $fx;
        [$panel['home'], $panel['away']] = [$panel['away'], $panel['home']];

        return $panel;
    }
}
