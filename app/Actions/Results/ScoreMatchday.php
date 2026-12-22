<?php

namespace App\Actions\Results;

use App\Enums\CompetitionType;
use App\Models\BotTip;
use App\Models\Competition;
use App\Models\CompetitionEntry;
use App\Models\Fixture;
use App\Models\Matchday;
use App\Models\SeasonTeam;
use App\Models\TeamScore;
use App\Models\Tip;
use App\Support\Badges;
use App\Support\BulkUpdate;
use App\Support\EuropeanCup;
use App\Support\Friendlies;
use App\Support\GameStars;
use App\Support\LegendsLeague;
use App\Support\PageCache;
use App\Support\PlayerStats;
use App\Support\Questions;
use App\Support\Scoring;
use App\Support\SeasonArchive;
use App\Support\Squad;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Przelicza kolejkę po wpisaniu wyniku meczu Lecha (regulamin, punkty 3, 6, 7, 8):
 *  1. boty dostają losowy typ 0-3 : 0-3 (raz, potem zostaje zapisany) i losowych zawodników (Squad::pickForBots),
 *  2. każdy zespół dostaje dorobek (team_scores) dla każdego typu swoich rozgrywek (score_set),
 *  3. mecze tej kolejki we wszystkich rozgrywkach dostają wynik,
 *  4. w pucharze (i w fazie pucharowej pucharów europejskich) zwycięzca wchodzi na lepsze miejsce pary
 *     w meczu następnej rundy, a remis rozstrzyga wcześniej zapisany typ (mniejszy numer zapisu),
 *  5. w Lidze Legend odpadają zespoły z dwiema porażkami w tej kolejce (LegendsLeague),
 *  6. po ostatniej kolejce grupowej pucharów europejskich powstaje drabinka 1/8 finału (EuropeanCup::drawKnockout),
 *  (sparingi, Support\Friendlies: rozliczane tu tak samo, ale bez wpływu na tabele),
 *  7. kto odpadł z pucharu, pucharu europejskiego albo Ligi Legend, nie dostaje dorobku w zestawie tych rozgrywek
 *     w kolejnych kolejkach. Czy gra, wynika zawsze z eliminated_round, więc przeliczenie kolejki,
 *     które zmieni awans, zmienia też to. Złota Piłka i Złote Rękawice liczą się z team_scores, więc też tego nie widzą.
 * Bonusy ataku i obrony (offense_bonus, defense_bonus): dorobek desygnowanych zawodników (gole, asysty, czyste konto)
 * plus bonus z pytań kolejki (Support\Questions, osobno w question_offense / question_defense; pudło zeruje bonus tylko swojej strony).
 * Można wywołać wielokrotnie: przeliczenie nadpisuje poprzednie wyniki tej kolejki.
 * Runda rozgrywek = numer kolejki.
 */
class ScoreMatchday
{
    /**
     * @return array{teams: int, fixtures: int, eliminated: int}
     *
     * @throws DomainException
     */
    public function handle(Matchday $matchday): array
    {
        if ($matchday->lech_goals === null || $matchday->opponent_goals === null) {
            throw new DomainException(__('Enter the result of the Lech match first.'));
        }

        return DB::transaction(function () use ($matchday): array {
            // Policzone bloki stron (tabele, mistrzowie) do odświeżenia po zatwierdzeniu zmian.
            PageCache::flush();
            // Gotowe dane sezonu (season_archives) do policzenia od nowa.
            SeasonArchive::forget($matchday->season_id);
            // Gwiazdy gry: gotowe sumy zawodników sezonu po zatwierdzeniu wyników.
            DB::afterCommit(fn () => GameStars::rebuild($matchday->season_id));
            // Statystyki sezonu gracza liczone od razu (zamiast przy pierwszym wejściu na /tips).
            DB::afterCommit(fn () => PlayerStats::warm($matchday->season_id));
            // Odznaki graczy (po Gwiazdach gry, bo „Łowca talentów” liczy gole z ich sum).
            DB::afterCommit(fn () => Badges::rebuild($matchday));

            $kickoff = ($matchday->kickoff_at ?? now())->format('Y-m-d H:i:s.u');

            $teams = SeasonTeam::where('season_id', $matchday->season_id)->get(['id', 'user_id', 'bot_id']);

            // Kto grał miejscem w tej kolejce. Przy ponownym przeliczeniu zostaje właściciel z pierwszego rozliczenia
            // (gracz, który wskoczył za bota później, nie przejmuje tej kolejki), App\Support\Ownership.
            // Typ też bierzemy od tamtego właściciela (tylko w pamięci, bez zapisu miejsca).
            $owners = TeamScore::where('matchday_id', $matchday->id)->get(['season_team_id', 'user_id', 'bot_id'])->keyBy('season_team_id');
            foreach ($teams as $team) {
                if ($owner = $owners->get($team->id)) {
                    $team->user_id = $owner->user_id;
                    $team->bot_id = $owner->bot_id;
                }
            }

            // Rozgrywki sezonu i to, w których typach rozgrywek (score_set) gra każdy zespół.
            $competitions = Competition::where('season_id', $matchday->season_id)->get()->keyBy('id');
            // Puchary i Liga Legend: przeliczenie kolejki cofa odpadnięcia z tej kolejki (liczymy je od nowa niżej).
            $legends = $competitions->first(fn ($c) => $c->type === CompetitionType::Legends);
            $knockout = $competitions->filter(fn ($c) => $c->type->isEuropean() || in_array($c->type, [CompetitionType::Cup, CompetitionType::Legends], true));
            CompetitionEntry::whereIn('competition_id', $knockout->keys())
                ->where('eliminated_round', '>=', $matchday->number)
                ->update(['eliminated_round' => null]);

            $entries = CompetitionEntry::whereIn('competition_id', $competitions->keys())
                ->get(['id', 'competition_id', 'season_team_id', 'seed', 'eliminated_round'])
                ->keyBy('id');

            $setsOfTeam = [];
            foreach ($entries as $entry) {
                if ($entry->eliminated_round !== null && $entry->eliminated_round < $matchday->number) {
                    continue; // odpadł z Ligi Legend we wcześniejszej kolejce
                }

                $set = $competitions[$entry->competition_id]->type->scoreSet()->value;
                $setsOfTeam[$entry->season_team_id][$set] = true;
            }

            $botTips = $this->botTips($matchday, $teams->whereNull('user_id')->pluck('id')->all());

            // Boty wystawiają zawodników w swoich typach rozgrywek (losowo, z blokadami, Support\Squad).
            $setsOfBot = [];
            foreach ($teams as $team) {
                if ($team->user_id === null && $team->bot_id !== null && isset($setsOfTeam[$team->id])) {
                    $setsOfBot[$team->bot_id] = array_keys($setsOfTeam[$team->id]);
                }
            }
            // Sparingi botów z graczami z puli (Support\FriendlyPairing): bot wystawia skład także w typie sparingu.
            foreach (Friendlies::botSets($matchday) as $botId => $sets) {
                $setsOfBot[$botId] = array_values(array_unique([...($setsOfBot[$botId] ?? []), ...$sets]));
            }
            Squad::pickForBots($matchday, $setsOfBot);

            // Ile meczów każdy klub rozegrał w kolejce w każdym typie rozgrywek (Liga Legend do dwóch pojedynków, przy dwóch
            // zespołach jeden, przy jednym żaden): dorobek wystawionych zawodników liczy się tylko z meczów, które się odbyły.
            $teamsById = $teams->keyBy('id');
            $matchesOf = [];
            // Mecze kolejki pobrane raz: tu do liczenia meczów klubów, niżej do wyników (22.12.2026).
            $fixtures = Fixture::whereIn('competition_id', $competitions->keys())
                ->where('round', $matchday->number)
                ->whereNotNull('home_entry_id')
                ->get();
            foreach ($fixtures as $roundFixture) {
                if ($roundFixture->away_entry_id === null && ! $roundFixture->isBye()) {
                    continue; // puchar: rywal jeszcze nieznany
                }

                $set = $competitions[$roundFixture->competition_id]->type->scoreSet()->value;
                foreach ([$roundFixture->home_entry_id, $roundFixture->away_entry_id] as $entryId) {
                    $team = $entryId !== null && isset($entries[$entryId]) ? $teamsById->get($entries[$entryId]->season_team_id) : null;
                    if ($team !== null) {
                        $club = Squad::clubKey($team->user_id, $team->bot_id);
                        $matchesOf[$club][$set] = ($matchesOf[$club][$set] ?? 0) + 1;
                    }
                }
            }

            // Sparingi: każdy gracz rozgrywa w swoim wolnym typie rozgrywek jeden mecz (Support\Friendlies).
            $friendlySets = Friendlies::matchesOf($matchday);
            foreach ($friendlySets as $club => $sets) {
                foreach ($sets as $set => $count) {
                    $matchesOf[$club][$set] = ($matchesOf[$club][$set] ?? 0) + $count;
                }
            }

            // Dorobek wystawionych zawodników z raportu meczu: klub => typ rozgrywek => sumy (Support\Squad::settle).
            $lineups = Squad::settle($matchday, $matchesOf, $friendlySets);
            $humanTips = Tip::where('matchday_id', $matchday->id)->get()->keyBy('user_id');
            // Bonus z pytań kolejki: user_id => typ rozgrywek => atak / obrona (boty nie odpowiadają na pytania).
            $questionBonus = Questions::bonusesFor($matchday);

            // --- Dorobek zespołów ---
            $scores = [];
            $rows = [];
            $now = now();

            foreach ($teams as $team) {
                $tip = $team->user_id ? $humanTips->get($team->user_id) : $botTips[$team->id] ?? null;
                $tipResult = $tip
                    ? Scoring::tip($tip->lech_goals, $tip->opponent_goals, $matchday->lech_goals, $matchday->opponent_goals)
                    : ['points' => 0, 'outcome' => false, 'diff' => false, 'exact' => false];

                // Bot i brak typu: czas typu = godzina meczu, bez numeru zapisu (za wszystkimi typami ludzi).
                $tippedAt = $tip instanceof Tip ? $tip->saved_at->format('Y-m-d H:i:s.u') : $kickoff;
                $tipOrder = $tip instanceof Tip ? $tip->save_order : null;

                foreach (array_keys($setsOfTeam[$team->id] ?? []) as $set) {
                    // Atak (gole i asysty) i obrona (czyste konta) wystawionych zawodników.
                    $lineup = $lineups[Squad::clubKey($team->user_id, $team->bot_id)][$set] ?? [];
                    // Pytania: odpowiedzi gracza w tym typie rozgrywek (każdy typ ma własne).
                    $questions = $team->user_id ? ($questionBonus[$team->user_id][$set] ?? null) : null;
                    $questionOffense = $questions['attack'] ?? 0;
                    $questionDefense = $questions['defense'] ?? 0;
                    $offense = ($lineup['attack'] ?? 0) + $questionOffense;
                    $defense = ($lineup['defense'] ?? 0) + $questionDefense;

                    $row = [
                        'matchday_id' => $matchday->id,
                        'season_team_id' => $team->id,
                        'user_id' => $team->user_id,
                        'bot_id' => $team->bot_id,
                        'score_set' => $set,
                        'has_tip' => $tip !== null,
                        'tip_lech' => $tip?->lech_goals,
                        'tip_opponent' => $tip?->opponent_goals,
                        'tipped_at' => $tippedAt,
                        'tip_order' => $tipOrder,
                        'tip_points' => $tipResult['points'],
                        'outcome_hit' => $tipResult['outcome'],
                        'diff_hit' => $tipResult['diff'],
                        'exact_hit' => $tipResult['exact'],
                        'offense_bonus' => $offense,
                        'defense_bonus' => $defense,
                        'question_offense' => $questionOffense,
                        'question_defense' => $questionDefense,
                        'offense' => $tipResult['points'] + $offense,
                        'own_goals' => $lineup['own_goals'] ?? 0,
                        'experience' => $lineup['experience'] ?? 0,
                        'yellow_cards' => $lineup['yellow'] ?? 0,
                        'red_cards' => $lineup['red'] ?? 0,
                        'card_points' => $lineup['card_points'] ?? 0,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];

                    $rows[] = $row;
                    $scores[$team->id][$set] = $row;
                }
            }

            TeamScore::where('matchday_id', $matchday->id)->delete();
            foreach (array_chunk($rows, 500) as $chunk) {
                TeamScore::insert($chunk);
            }

            // --- Mecze kolejki ---
            // Wyniki, awanse do następnej rundy i odpadnięcia zbieramy w pamięci i zapisujemy hurtem po pętli
            // (BulkUpdate, 22.12.2026), zamiast kilku zapytań na każdy mecz.
            $fixtureUpdates = [];
            $losers = [];
            $nextSeats = $this->nextRoundSeats($competitions, $matchday->number);

            $scored = 0;

            foreach ($fixtures as $fixture) {
                $away = null;
                $competition = $competitions[$fixture->competition_id];
                $set = $competition->type->scoreSet()->value;
                $home = $scores[$entries[$fixture->home_entry_id]->season_team_id][$set] ?? null;

                if ($fixture->isBye()) {
                    // Wirtualny rywal (Lech Poznań): bramki Lecha z prawdziwego meczu (plus samobóje gracza) minus defensywa gracza.
                    $homeGoals = $home['offense'] ?? 0;
                    $awayGoals = Scoring::goals($matchday->lech_goals + ($home['own_goals'] ?? 0), $home['defense_bonus'] ?? 0);
                } elseif ($fixture->away_entry_id !== null) {
                    // Samobój wystawionego zawodnika = punkt ataku dla rywala (R8).
                    $away = $scores[$entries[$fixture->away_entry_id]->season_team_id][$set] ?? null;
                    $homeGoals = Scoring::goals(($home['offense'] ?? 0) + ($away['own_goals'] ?? 0), $away['defense_bonus'] ?? 0);
                    $awayGoals = Scoring::goals(($away['offense'] ?? 0) + ($home['own_goals'] ?? 0), $home['defense_bonus'] ?? 0);
                } else {
                    continue; // puchar: rywal jeszcze nieznany
                }

                $winner = null;
                $byTime = false;

                if ($homeGoals > $awayGoals) {
                    $winner = $fixture->home_entry_id;
                } elseif ($awayGoals > $homeGoals) {
                    $winner = $fixture->away_entry_id;
                } elseif ($competition->type->decidedByTime($fixture->round)) {
                    // Remis w pucharze („po karnych”): najpierw doświadczenie wystawionych zawodników, potem czas zapisu typu.
                    $byTime = true;
                    $homeExp = round((float) ($home['experience'] ?? 0), 1);
                    $awayExp = round((float) ($away['experience'] ?? 0), 1);
                    $homeWins = $homeExp !== $awayExp
                        ? $homeExp > $awayExp
                        : Scoring::homeWinsOnTime($home['tip_order'] ?? null, $away['tip_order'] ?? null);
                    $winner = $homeWins ? $fixture->home_entry_id : $fixture->away_entry_id;
                }

                $fixtureUpdates[$fixture->id] = [
                    ...($fixtureUpdates[$fixture->id] ?? []),
                    'home_goals' => $homeGoals,
                    'away_goals' => $awayGoals,
                    'winner_entry_id' => $winner,
                    'decided_by_time' => $byTime,
                ];

                if ($competition->type->decidedByTime($fixture->round) && $winner !== null) {
                    // Puchar: zwycięzca zajmuje lepsze miejsce pary (mniejszy numer miejsca) w meczu następnej rundy.
                    $seat = min($fixture->home_seat, $fixture->away_seat);
                    if ($next = $nextSeats[$fixture->competition_id][$seat] ?? null) {
                        [$nextId, $column] = $next;
                        $fixtureUpdates[$nextId] = [...($fixtureUpdates[$nextId] ?? []), $column => $winner];
                    }

                    // Przegrany odpada z pucharu po tej rundzie.
                    $losers[] = $winner === $fixture->home_entry_id ? $fixture->away_entry_id : $fixture->home_entry_id;
                }

                $scored++;
            }

            BulkUpdate::byId('fixtures', $fixtureUpdates);
            foreach (array_chunk(array_values(array_filter($losers)), 500) as $chunk) {
                CompetitionEntry::whereKey($chunk)->update(['eliminated_round' => $matchday->number]);
            }

            // Sparingi kolejki: wynik jak pojedynek ligowy, bez wpływu na tabele.
            Friendlies::settle($matchday, $lineups, $humanTips);

            $eliminated = $legends ? LegendsLeague::eliminate($legends, $matchday->number) : 0;

            // Puchary europejskie: po ostatniej kolejce grupowej drabinka 1/8 finału, miejsca 5-6 odpadają.
            if ($matchday->number === EuropeanCup::GROUP_ROUNDS) {
                foreach ($competitions->filter(fn ($c) => $c->type->isEuropean()) as $european) {
                    EuropeanCup::drawKnockout($european);
                }
            }

            return ['teams' => count($scores), 'fixtures' => $scored, 'eliminated' => $eliminated];
        });
    }

    /**
     * Losowe typy botów tej kolejki (tworzone raz, przy pierwszym przeliczeniu).
     *
     * @param  array<int, int>  $botTeamIds
     * @return array<int, BotTip> season_team_id => typ
     */
    public function botTips(Matchday $matchday, array $botTeamIds): array
    {
        $existing = BotTip::where('matchday_id', $matchday->id)->get()->keyBy('season_team_id');
        $now = now();
        $rows = [];

        foreach ($botTeamIds as $teamId) {
            if (! $existing->has($teamId)) {
                $rows[] = [
                    'matchday_id' => $matchday->id,
                    'season_team_id' => $teamId,
                    'lech_goals' => random_int(0, BotTip::MAX_GOALS),
                    'opponent_goals' => random_int(0, BotTip::MAX_GOALS),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            BotTip::insert($chunk);
        }

        return BotTip::where('matchday_id', $matchday->id)->get()->keyBy('season_team_id')->all();
    }

    /**
     * Mecze następnej rundy w rozgrywkach rozstrzyganych do skutku (puchar, faza pucharowa pucharów europejskich),
     * wczytane raz na całą kolejkę: id rozgrywek => numer miejsca => [id meczu, kolumna zespołu].
     * Miejsce gospodarza ma pierwszeństwo przed miejscem gościa (tak jak dotąd). Brak wpisu = finał.
     *
     * @param  Collection<int, Competition>  $competitions
     * @return array<int, array<int, array{0: int, 1: string}>>
     */
    private function nextRoundSeats(Collection $competitions, int $round): array
    {
        $ids = $competitions->filter(fn (Competition $c) => $c->type->decidedByTime($round))->keys();

        if ($ids->isEmpty()) {
            return [];
        }

        $next = Fixture::whereIn('competition_id', $ids)->where('round', $round + 1)->get(['id', 'competition_id', 'home_seat', 'away_seat']);
        $seats = [];
        foreach ($next as $fixture) {
            if ($fixture->away_seat !== null) {
                $seats[$fixture->competition_id][$fixture->away_seat] ??= [$fixture->id, 'away_entry_id'];
            }
        }
        foreach ($next as $fixture) {
            if ($fixture->home_seat !== null) {
                $seats[$fixture->competition_id][$fixture->home_seat] = [$fixture->id, 'home_entry_id'];
            }
        }

        return $seats;
    }
}
