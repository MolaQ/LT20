<?php

namespace App\Support;

use App\Models\Competition;
use App\Models\CompetitionEntry;
use App\Models\Fixture;
use App\Models\Matchday;
use App\Models\SeasonTeam;
use App\Models\TeamScore;
use Illuminate\Support\Collection;

/**
 * Statystyki pod tabelą i wynikami na /results (07.12.2026): bloki w barwach rozgrywek, w każdym najlepsza trójka
 * i (gdy jest niżej) zespół zalogowanego gracza z miejscem. Przełącznik: oglądany sezon albo wszystkie sezony.
 *  - 07.12.2026 (2): też poprawne rozstrzygnięcia i bonusy (ofensywny, defensywny, łączny), w pucharach z team_scores,
 *  - sezon: liczone z tabeli po wybranej kolejce (ligi, Liga Legend, podwórkowa) albo z meczów (puchary),
 *  - wszystkie sezony: rekordy zakończonych sezonów z historii rozgrywek (App\Support\CompetitionHistory::records).
 */
final class ResultsStats
{
    /**
     * Bloki oglądanego sezonu.
     *
     * @param  Collection<int, array<string, mixed>>  $table  wiersze App\Support\Standings::for (pusta w pucharach)
     * @return list<array{title: string, icon: string, unit: string, rows: list<array{rank: int, name: string, bot: bool, value: string, mine: bool, crests: list<array<string, mixed>>, pair?: list<array{name: string, bot: bool, crest: array<string, mixed>|null}>}>, me: array{rank: int, name: string, bot: bool, value: string, mine: bool, crests: list<array<string, mixed>>}|null}>
     */
    public static function season(Competition $competition, Collection $table, int $maxRound, ?int $myTeamId): array
    {
        $items = $table->isNotEmpty()
            ? $table->values()->map(fn (array $row, int $i) => $row + ['place' => $i + 1])
                ->filter(fn (array $row) => $row['team'] instanceof SeasonTeam && $row['played'] > 0)
                ->map(fn (array $row) => ['team' => $row['team'], 'place' => $row['place'], 'won' => $row['won'], 'for' => $row['for'], 'against' => $row['against'], 'exact' => $row['exact'],
                    'outcome_hits' => $row['outcome_hits'], 'offense_bonus' => $row['offense_bonus'] ?? 0, 'defense_bonus' => $row['defense_bonus'] ?? 0,
                    'bonus' => $row['bonus'], 'played' => $row['played'],
                    'diff' => $row['for'] - $row['against'], 'drawn' => $row['drawn'] ?? 0, 'lost' => $row['lost'] ?? 0])
                ->values()
            : self::fromFixtures($competition, $maxRound);

        $items = $items->values()->all();
        // Tytuł mówi, co jest liczone (bez jednostek przy liczbach, 09.12.2026).
        $blocks = [
            self::block(__('Most wins'), 'check-badge', $items, 'won', $myTeamId),
            self::block(__('Most goals scored'), 'fire', $items, 'for', $myTeamId),
            self::block(__('Most correct outcomes'), 'check-circle', $items, 'outcome_hits', $myTeamId),
            self::block(__('Most exact tips'), 'sparkles', $items, 'exact', $myTeamId),
            self::block(__('Most offensive bonus points'), 'arrow-trending-up', $items, 'offense_bonus', $myTeamId),
            self::block(__('Most defensive bonus points'), 'shield-check', $items, 'defense_bonus', $myTeamId),
            self::block(__('Most bonus points in total'), 'star', $items, 'bonus', $myTeamId),
            $table->isEmpty()
                ? self::block(__('Most wins on penalties'), 'flag', $items, 'penalties', $myTeamId)
                : self::block(__('Fewest goals conceded'), 'lock-closed', $items, 'against', $myTeamId, false),
            self::biggestWins($competition, $maxRound),
        ];
        $blocks = array_values(array_filter($blocks));

        // Pełne rzędy po trzy kafelki: brakujące miejsca dopełniamy kolejnymi zestawieniami.
        $fillers = [
            fn () => self::block(__('Best goal difference'), 'scale', $items, 'diff', $myTeamId, true, true),
            fn () => $table->isEmpty() ? null : self::block(__('Fewest defeats'), 'hand-thumb-up', $items, 'lost', $myTeamId, false),
            fn () => $table->isEmpty() ? null : self::block(__('Most draws'), 'minus-circle', $items, 'drawn', $myTeamId),
        ];
        foreach ($fillers as $filler) {
            if (count($blocks) % 3 === 0) {
                break;
            }
            if ($block = $filler()) {
                $blocks[] = $block;
            }
        }

        return $blocks;
    }

    /**
     * Rekordy wszystkich zakończonych sezonów tych rozgrywek (najlepsza trójka, bez zespołu gracza).
     *
     * @return list<array{title: string, icon: string, unit: string, rows: list<array{rank: int, name: string, bot: bool, value: string, mine: bool, crests: list<array<string, mixed>>}>, me: null}>
     */
    public static function allSeasons(Competition $competition): array
    {
        $key = $competition->trophyKey();
        if (! array_key_exists($key, CompetitionColors::labels())) {
            return [];
        }

        return array_values(array_map(fn (array $record) => [
            'title' => $record['title'],
            'icon' => $record['icon'],
            'unit' => '',
            'rows' => array_map(fn (array $row, int $i) => [
                'rank' => $i + 1,
                'name' => $row['team']['name'].($row['season'] ? ' · '.$row['season'] : ''),
                'bot' => (bool) $row['team']['bot'],
                'value' => $row['value'],
                'mine' => false,
                'crests' => [],
            ], $record['rows'], array_keys($record['rows'])),
            'me' => null,
        ], CompetitionHistory::records($key)));
    }

    /**
     * Puchary: wygrane i gole każdego zespołu z rozegranych meczów do wybranej rundy.
     *
     * @return Collection<int, array{team: SeasonTeam, diff: int, won: int, for: int, against: int, exact: int, outcome_hits: int, offense_bonus: int, defense_bonus: int, bonus: int, penalties: int, played: int}>
     */
    private static function fromFixtures(Competition $competition, int $maxRound): Collection
    {
        $teams = CompetitionEntry::where('competition_id', $competition->id)
            ->with(['seasonTeam.user:id,name,team_name', 'seasonTeam.bot:id,name'])->get()->keyBy('id')
            ->map(fn (CompetitionEntry $e) => $e->seasonTeam);

        $rows = [];
        $fixtures = Fixture::where('competition_id', $competition->id)->where('round', '<=', max(1, $maxRound))
            ->whereNotNull('home_goals')->toBase()->get(['round', 'home_entry_id', 'away_entry_id', 'home_goals', 'away_goals', 'winner_entry_id', 'decided_by_time']);
        // Dorobek kolejki (trafienia i bonusy) z rozliczonych typów w typie rozgrywek pucharu, jak w tabeli lig.
        $matchdayIds = Matchday::where('season_id', $competition->season_id)->pluck('id', 'number');
        $scores = TeamScore::whereIn('matchday_id', $matchdayIds->values())
            ->whereIn('season_team_id', CompetitionEntry::where('competition_id', $competition->id)->pluck('season_team_id'))
            ->where('score_set', $competition->type->scoreSet()->value)
            ->toBase()->get(['matchday_id', 'season_team_id', 'exact_hit', 'outcome_hit', 'offense_bonus', 'defense_bonus'])
            ->keyBy(fn ($s) => $s->matchday_id.'-'.$s->season_team_id);
        foreach ($fixtures as $f) {
            foreach ([[$f->home_entry_id, $f->home_goals, $f->away_goals], [$f->away_entry_id, $f->away_goals, $f->home_goals]] as [$entry, $for, $against]) {
                $team = $entry ? ($teams[$entry] ?? null) : null;
                if (! $team instanceof SeasonTeam) {
                    continue;
                }
                $rows[$entry] ??= ['team' => $team, 'diff' => 0, 'won' => 0, 'for' => 0, 'against' => 0, 'exact' => 0, 'outcome_hits' => 0, 'offense_bonus' => 0, 'defense_bonus' => 0, 'bonus' => 0, 'penalties' => 0, 'played' => 0];
                if ($score = $scores->get(($matchdayIds[$f->round] ?? 0).'-'.$team->id)) {
                    $rows[$entry]['exact'] += (int) $score->exact_hit;
                    $rows[$entry]['outcome_hits'] += (int) $score->outcome_hit;
                    $rows[$entry]['offense_bonus'] += (int) $score->offense_bonus;
                    $rows[$entry]['defense_bonus'] += (int) $score->defense_bonus;
                    $rows[$entry]['bonus'] += (int) $score->offense_bonus + (int) $score->defense_bonus;
                }
                $won = $f->winner_entry_id !== null ? (int) $f->winner_entry_id === (int) $entry : $for > $against;
                $rows[$entry]['won'] += (int) $won;
                // Awans po karnych: remis rozstrzygnięty na korzyść tego zespołu (decided_by_time: najpierw doświadczenie składu, potem czas typu).
                $rows[$entry]['penalties'] += (int) ($won && $f->decided_by_time);
                $rows[$entry]['for'] += (int) $for;
                $rows[$entry]['against'] += (int) $against;
                $rows[$entry]['diff'] += (int) $for - (int) $against;
                $rows[$entry]['played']++;
            }
        }

        return collect(array_values($rows));
    }

    /**
     * Najlepsza trójka według liczby (przy remisie mniej meczów, potem nazwa) i zespół gracza, gdy jest niżej.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array{title: string, icon: string, unit: string, rows: list<array{rank: int, name: string, bot: bool, value: string, mine: bool, crests: list<array<string, mixed>>}>, me: array{rank: int, name: string, bot: bool, value: string, mine: bool, crests: list<array<string, mixed>>}|null}|null
     */
    private static function block(string $title, string $icon, array $items, string $key, ?int $myTeamId, bool $desc = true, bool $signed = false): ?array
    {
        $ranked = collect($items)->filter(fn ($row) => ! $desc || $row[$key] > 0)
            // Remis: wyższe miejsce w tabeli (rozgrywki z tabelą), potem mniej meczów i nazwa.
            ->sort(fn ($a, $b) => ($desc ? $b[$key] <=> $a[$key] : $a[$key] <=> $b[$key])
                ?: (($a['place'] ?? 0) <=> ($b['place'] ?? 0))
                ?: ($desc ? $a['played'] <=> $b['played'] : $b['played'] <=> $a['played'])
                ?: strcmp((string) $a['team']->name, (string) $b['team']->name))
            ->values();
        if ($ranked->isEmpty()) {
            return null;
        }

        $crests = Crests::enabled();
        $line = fn (array $row, int $i) => [
            'rank' => $i + 1,
            'name' => (string) $row['team']->name,
            'bot' => $row['team']->user_id === null,
            'value' => ($signed && $row[$key] > 0 ? '+' : '').$row[$key],
            'mine' => $myTeamId !== null && $row['team']->id === $myTeamId,
            'crests' => $crests ? array_filter([Crests::of($row['team'])]) : [],
        ];
        $rows = array_values($ranked->take(3)->map($line)->all());
        $mine = $myTeamId ? $ranked->search(fn ($row) => $row['team']->id === $myTeamId) : false;

        return ['title' => $title, 'icon' => $icon, 'unit' => '', 'rows' => $rows, 'me' => $mine !== false && $mine >= 3 ? $line($ranked[$mine], $mine) : null];
    }

    /**
     * Najwyższe zwycięstwa (różnica bramek, potem więcej strzelonych): trzy mecze.
     *
     * @return array{title: string, icon: string, unit: string, rows: list<array{rank: int, name: string, bot: bool, value: string, mine: bool, crests: list<array<string, mixed>>, pair?: list<array{name: string, bot: bool, crest: array<string, mixed>|null}>}>, me: null}|null
     */
    private static function biggestWins(Competition $competition, int $maxRound): ?array
    {
        $fixtures = Fixture::where('competition_id', $competition->id)->where('round', '<=', max(1, $maxRound))
            ->whereNotNull('home_goals')->whereColumn('home_goals', '!=', 'away_goals')
            ->whereNotNull('home_entry_id')->whereNotNull('away_entry_id')
            // Kolumny goli są bez znaku (MySQL: odejmowanie poza zakresem przy ujemnym wyniku), więc różnica przez CASE.
            ->orderByRaw('(CASE WHEN home_goals > away_goals THEN home_goals - away_goals ELSE away_goals - home_goals END) DESC')->orderByRaw('(CASE WHEN home_goals > away_goals THEN home_goals ELSE away_goals END) DESC')->orderBy('id')
            ->with(['home.seasonTeam.user:id,name,team_name', 'home.seasonTeam.bot:id,name', 'away.seasonTeam.user:id,name,team_name', 'away.seasonTeam.bot:id,name'])
            ->limit(3)->get();
        if ($fixtures->isEmpty()) {
            return null;
        }

        return [
            'title' => (string) __('Biggest wins'),
            'icon' => 'bolt',
            'unit' => '',
            'rows' => array_values($fixtures->values()->map(function (Fixture $f, int $i): array {
                $homeWon = $f->home_goals > $f->away_goals;
                $team = fn (mixed $entry): string => $entry instanceof CompetitionEntry && $entry->seasonTeam instanceof SeasonTeam ? (string) $entry->seasonTeam->name : '';
                $crest = fn (mixed $entry): ?array => Crests::enabled() && $entry instanceof CompetitionEntry ? Crests::of($entry->seasonTeam) : null;

                return [
                    'rank' => $i + 1,
                    'name' => trim($team($homeWon ? $f->home : $f->away).' – '.$team($homeWon ? $f->away : $f->home), ' –'),
                    'bot' => false,
                    'value' => max($f->home_goals, $f->away_goals).':'.min($f->home_goals, $f->away_goals),
                    'mine' => false,
                    'crests' => array_values(array_filter([$crest($homeWon ? $f->home : $f->away), $crest($homeWon ? $f->away : $f->home)])),
                    // Dwie linie w karcie: zwycięzca (pogrubiony) nad pokonanym, każdy ze swoim herbem.
                    'pair' => [
                        ['name' => $team($homeWon ? $f->home : $f->away), 'bot' => self::isBot($homeWon ? $f->home : $f->away), 'crest' => $crest($homeWon ? $f->home : $f->away)],
                        ['name' => $team($homeWon ? $f->away : $f->home), 'bot' => self::isBot($homeWon ? $f->away : $f->home), 'crest' => $crest($homeWon ? $f->away : $f->home)],
                    ],
                ];
            })->all()),
            'me' => null,
        ];
    }

    private static function isBot(mixed $entry): bool
    {
        return $entry instanceof CompetitionEntry && $entry->seasonTeam instanceof SeasonTeam && (bool) $entry->seasonTeam->is_bot;
    }
}
