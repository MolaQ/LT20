<?php

namespace App\Support;

use App\Enums\CompetitionType;
use App\Enums\MatchCompetition;
use App\Enums\MatchdayStatus;
use App\Enums\PlayerPosition;
use App\Enums\PlayerStatus;
use App\Models\DesignatedPlayer;
use App\Models\LechPlayer;
use App\Models\Matchday;
use App\Models\User;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Kadra klubu i desygnowanie zawodników (notatka desygnowanie.md). Każdy klub (gracz albo bot) ma całą kadrę Lecha
 * bez niedostępnych, ale dorobek zawodnika liczy się osobno w każdym klubie: tylko z kolejek, w których klub go wystawił.
 *
 * Odpoczynek (R6): zawodnik wystawiony w kolejce odpoczywa w tym klubie przez godziny z raportu meczu (MatchReport, `rest_hours`)
 * liczone od gwizdka tej kolejki, we wszystkich typach rozgrywek. Klub to klucz 'u{id}' albo 'b{id}'.
 */
class Squad
{
    /** SQL: doświadczenie wyboru razy liczba meczów, które się odbyły (Liga Legend do dwóch pojedynków). */
    private const EXPERIENCE_SQL = 'SUM(designated_players.experience * designated_players.matches)';

    /** @var array<int, array<int, array<string, mixed>>> matchday_id => rozliczenie meczu (MatchReport) */
    private static array $reports = [];

    /**
     * Zawodnicy do wyboru: kadra ze statusem „dostępny”, według pozycji i numeru.
     *
     * @return Collection<int, LechPlayer>
     */
    public static function available(): Collection
    {
        return self::sorted(LechPlayer::where('status', PlayerStatus::Available->value)->get());
    }

    /**
     * Zawodnicy Lecha chwilowo niedostępni (kontuzja, wypożyczenie), według pozycji i numeru: przy wyborze składu
     * widać ich wyszarzonych z powodem i datą powrotu.
     *
     * @return Collection<int, LechPlayer>
     */
    public static function unavailable(): Collection
    {
        return self::sorted(LechPlayer::where('status', PlayerStatus::Unavailable->value)->get());
    }

    /**
     * @param  Collection<int, LechPlayer>  $players
     * @return Collection<int, LechPlayer>
     */
    private static function sorted(Collection $players): Collection
    {
        $order = array_flip(PlayerPosition::values());

        return $players
            ->sortBy(fn (LechPlayer $p) => [$order[$p->position->value], $p->number ?? 999, $p->name])
            ->values();
    }

    /**
     * Zdejmuje ze składów zawodników niedostępnych i tych, którzy odeszli (status inny niż „dostępny”), w kolejkach przed gwizdkiem: na pewno nie zagrają,
     * więc zwalniają miejsce w składzie. Rozegranych kolejek nie rusza. Zwraca liczbę zdjętych wyborów.
     */
    public static function dropUnavailable(?int $playerId = null): int
    {
        $players = LechPlayer::where('status', '!=', PlayerStatus::Available->value)
            ->when($playerId !== null, fn ($q) => $q->whereKey($playerId))
            ->pluck('id');

        if ($players->isEmpty()) {
            return 0;
        }

        $matchdays = Matchday::where('status', MatchdayStatus::Planned->value)
            ->where(fn ($q) => $q->whereNull('kickoff_at')->orWhere('kickoff_at', '>', now()))
            ->pluck('id');

        return (int) DesignatedPlayer::whereIn('matchday_id', $matchdays)->whereIn('lech_player_id', $players)->delete();
    }

    /**
     * Zdejmuje ze składów kolejek przed gwizdkiem zawodników, którzy w chwili gwizdka jeszcze odpoczywają (bez zmęczonych,
     * tych z plastrem można wystawić): wybór i tak by się nie liczył, a gracz nie widzi ich na liście do wyboru.
     * Wołane po zapisaniu raportu meczu, bo dopiero raport wyznacza odpoczynek. Gracze dostają push z nazwiskami
     * (Push::droppedResting). Zwraca liczbę zdjętych wyborów.
     */
    public static function dropResting(): int
    {
        $dropped = 0;
        $matchdays = Matchday::where('status', MatchdayStatus::Planned->value)->where('kickoff_at', '>', now())->get();

        foreach ($matchdays as $matchday) {
            $picks = DesignatedPlayer::where('matchday_id', $matchday->id)->get(['id', 'user_id', 'bot_id', 'lech_player_id']);

            if ($picks->isEmpty()) {
                continue;
            }

            $userIds = $picks->pluck('user_id')->filter()->unique()->values()->all();
            $botIds = $picks->pluck('bot_id')->filter()->unique()->values()->all();
            $locks = self::locksForClubs($matchday, $userIds, $botIds);

            $resting = $picks->filter(function (DesignatedPlayer $pick) use ($locks, $matchday) {
                $freeAt = $locks[self::clubKey($pick->user_id, $pick->bot_id)][$pick->lech_player_id] ?? null;

                return $freeAt !== null && ! self::isTired($freeAt, $matchday);
            });

            if ($resting->isNotEmpty()) {
                $dropped += (int) DesignatedPlayer::whereIn('id', $resting->pluck('id'))->delete();
                // Push do graczy (23.12.2026): kto wypadł ze składu, żeby zdążyli wybrać zmiennika (boty bez powiadomień).
                $names = LechPlayer::whereIn('id', $resting->pluck('lech_player_id')->unique())->pluck('name', 'id');
                $byUser = $resting->whereNotNull('user_id')->groupBy('user_id')
                    ->map(fn (Collection $picks) => $picks->pluck('lech_player_id')->unique()->map(fn ($id) => (string) ($names[$id] ?? ''))->filter()->values()->all())
                    ->filter()->all();
                Push::droppedResting($matchday, $byUser);
            }
        }

        return $dropped;
    }

    public static function clubKey(?int $userId, ?int $botId): string
    {
        return $userId !== null ? 'u'.$userId : 'b'.$botId;
    }

    /**
     * Odpoczynek klubu przed kolejką: lech_player_id => chwila (timestamp), od której zawodnik znów jest do wyboru.
     * Zawiera tylko zawodników, którzy w chwili gwizdka tej kolejki jeszcze odpoczywają.
     *
     * @return array<int, int>
     */
    public static function locks(?int $userId, ?int $botId, Matchday $matchday): array
    {
        return self::locksForClubs($matchday, $userId !== null ? [$userId] : [], $botId !== null ? [$botId] : [])[self::clubKey($userId, $botId)] ?? [];
    }

    /**
     * Odpoczynek wielu klubów naraz (np. wszystkich botów przy przeliczeniu kolejki). R6: zawodnik wystawiony w kolejce
     * odpoczywa w tym klubie przez godziny z raportu meczu (`rest_hours`), liczone od gwizdka tej kolejki (koniec typowania),
     * we wszystkich typach rozgrywek i bez względu na sezon. Wybór, który przepadł przez odpoczynek, nie przedłuża go.
     *
     * $from: od kiedy liczyć ładowanie (domyślnie gwizdek tej kolejki; bateria „teraz” podaje bieżącą chwilę).
     *
     * @param  array<int, int>  $userIds
     * @param  array<int, int>  $botIds
     * @return array<string, array<int, int>> klucz klubu => [lech_player_id => wolny od (timestamp)]
     */
    public static function locksForClubs(Matchday $matchday, array $userIds, array $botIds, ?int $from = null): array
    {
        if ($userIds === [] && $botIds === []) {
            return [];
        }

        $kickoff = $matchday->kickoff_at ?? now();
        // Najdłuższe ładowanie z ustawień (stopnie nie muszą rosnąć), razy największy mnożnik zmęczonego zawodnika.
        $longest = (int) ceil(max(array_map(fn (int $step) => Designation::value('rest_hours_'.$step), range(1, 8))) * max(1, ...array_map(fn (int $bars) => self::restFactor($bars), [1, 2, 3])));

        $previous = Matchday::where('id', '!=', $matchday->id)
            ->whereNotNull('kickoff_at')
            ->where('kickoff_at', '<', $kickoff)
            // Okno od chwili odniesienia (20.12.2026): bateria „teraz” przed długą przerwą (np. zimową) musi widzieć
            // ostatni mecz, choć od niego do gwizdka następnej kolejki minie więcej niż najdłuższe ładowanie.
            ->where('kickoff_at', '>=', $kickoff->copy()->setTimestamp(min($from ?? PHP_INT_MAX, $kickoff->getTimestamp()))->subHours($longest))
            ->get(['id', 'season_id', 'number', 'kickoff_at', 'lech_match_id'])
            ->keyBy('id');

        if ($previous->isEmpty()) {
            return [];
        }

        $picks = DesignatedPlayer::whereIn('matchday_id', $previous->keys())
            ->where(fn ($q) => $q->whereIn('user_id', $userIds)->orWhereIn('bot_id', $botIds))
            ->where(fn ($q) => $q->whereNull('counted')->orWhere(fn ($q) => $q->where('counted', true)->where('matches', '>', 0)))
            ->get(['matchday_id', 'user_id', 'bot_id', 'lech_player_id', 'rest_factor']);

        $locks = [];

        foreach ($picks as $pick) {
            $played = $previous[$pick->matchday_id];
            // Zmęczony zawodnik w tamtym meczu: regeneracja razy mnożnik zapisany przy wyborze.
            $hours = (int) round((self::report($played)[$pick->lech_player_id]['rest_hours'] ?? 0) * max(0.1, (float) $pick->rest_factor));
            $freeAt = $played->kickoff_at->getTimestamp() + $hours * 3600;

            if ($hours > 0 && $freeAt > ($from ?? $kickoff->getTimestamp())) {
                $club = self::clubKey($pick->user_id, $pick->bot_id);
                $locks[$club][$pick->lech_player_id] = max($locks[$club][$pick->lech_player_id] ?? 0, $freeAt);
            }
        }

        return $locks;
    }

    /** Godziny odpoczynku za całe i niecałe połowy według bieżących ustawień. */
    public static function restHoursFor(int $full, int $partial): int
    {
        return MatchReport::restHours($full, $partial, Designation::values());
    }

    /** Ile pełnych godzin (w górę) zostało do chwili, od której zawodnik jest znów do wyboru. */
    public static function hoursLeft(int $freeAt, ?int $at = null): int
    {
        return max(0, (int) ceil(($freeAt - ($at ?? now()->getTimestamp())) / 3600));
    }

    /**
     * Ładowanie teraz (bateria na ekranie, 18.12.2026): też zawodnicy, którzy naładują się przed gwizdkiem kolejki.
     * O wyborze decyduje stan w chwili gwizdka (locks).
     *
     * @return array<int, int> lech_player_id => pełne naładowanie (timestamp)
     */
    public static function charging(?int $userId, ?int $botId, Matchday $matchday): array
    {
        $from = min(now()->getTimestamp(), ($matchday->kickoff_at ?? now())->getTimestamp());

        return self::locksForClubs($matchday, $userId !== null ? [$userId] : [], $botId !== null ? [$botId] : [], $from)[self::clubKey($userId, $botId)] ?? [];
    }

    /**
     * Kreski baterii przy tylu godzinach do pełnego naładowania (18.12.2026): 4 (naładowany), 3, 2, 1, 0 (pusta,
     * nie do wyboru) albo -1 (kontuzja, nie do wyboru). Progi w ustawieniach desygnowania (battery_*).
     */
    public static function bars(int $hoursLeft): int
    {
        return match (true) {
            $hoursLeft <= 0 => 4,
            $hoursLeft <= Designation::value('battery_bar_3') => 3,
            $hoursLeft <= Designation::value('battery_bar_2') => 2,
            $hoursLeft <= Designation::value('battery_bar_1') => 1,
            $hoursLeft <= Designation::value('battery_empty') => 0,
            default => -1,
        };
    }

    /** Godziny do pełnego naładowania w chwili gwizdka kolejki (w górę). */
    public static function hoursLeftAtKickoff(int $freeAt, Matchday $matchday): int
    {
        return max(0, (int) ceil(($freeAt - ($matchday->kickoff_at ?? now())->getTimestamp()) / 3600));
    }

    /** Kreski baterii w chwili gwizdka kolejki (to one decydują, czy zawodnik zagra, i o mnożniku regeneracji). */
    public static function barsAtKickoff(?int $freeAt, Matchday $matchday): int
    {
        return $freeAt === null ? 4 : self::bars(self::hoursLeftAtKickoff($freeAt, $matchday));
    }

    /** Mnożnik regeneracji po meczu według kresek w chwili gwizdka (4 kreski: 1). */
    public static function restFactor(int $bars): float
    {
        return $bars >= 1 && $bars <= 3 ? max(1.0, Designation::number('battery_factor_'.$bars)) : 1.0;
    }

    /**
     * Mnożnik regeneracji po meczu kolejki (rozliczenie i prognoza): kreski w chwili gwizdka, w Lidze Legend (dwa pojedynki)
     * battery_legends_factor, w sparingu battery_friendly_factor (lżejsza regeneracja niż w innych rozgrywkach) i bez
     * mnożnika za kreski (19.12.2026).
     */
    public static function matchRestFactor(?int $freeAt, Matchday $matchday, string $set, bool $friendly = false): float
    {
        $tired = $freeAt !== null && self::isTired($freeAt, $matchday);

        return round(($tired && ! $friendly ? self::restFactor(self::barsAtKickoff($freeAt, $matchday)) : 1)
            * ($friendly ? min(1, max(0.1, Designation::number('battery_friendly_factor'))) : ($set === CompetitionType::Legends->value ? max(1, Designation::number('battery_legends_factor')) : 1)), 2);
    }

    /**
     * Prognoza kondycji (23.12.2026, zegary czasu gry przy składzie): bateria zawodnika na gwizdek następnej kolejki
     * (self::forecastAt, albo w chwili $at), jeśli w kolejce $matchday zagra czas gry o kroku $step (rest_hours_{n}:
     * 1 = część połowy, 2 = połowa, 4 = cały mecz, 6 = mecz i pół dogrywki, 8 = mecz z całą dogrywką). Te same reguły
     * co rozliczenie (pickValues): mnożnik za kreski w chwili gwizdka, Liga Legend, sparing ($friendly).
     * Wynik jak self::battery, plus playable_at (od kiedy znów może zagrać: pierwsza kreska; null = może od razu)
     * i free_at (pełna regeneracja; null = już zregenerowany).
     *
     * @return array{bars: int, hours: int, next: int, selectable_at: int|null, at: int, playable_at: int|null, free_at: int|null}
     */
    public static function forecast(?int $freeAt, Matchday $matchday, string $set, int $step, bool $friendly = false, ?int $at = null): array
    {
        $at ??= self::forecastAt($matchday)['at'];
        $kickoff = ($matchday->kickoff_at ?? now())->getTimestamp();
        $hours = $step >= 1 && $step <= 8
            ? (int) round(Designation::value('rest_hours_'.$step) * self::matchRestFactor($freeAt, $matchday, $set, $friendly))
            : 0;
        // Jak w locksForClubs: liczy się najpóźniejsza pełna regeneracja ze wszystkich meczów.
        $after = max($freeAt ?? 0, $hours > 0 ? $kickoff + $hours * 3600 : 0);
        $free = $after > $at ? $after : null;
        $playable = $after - Designation::value('battery_bar_1') * 3600;

        return self::battery($free, $at) + ['playable_at' => $playable > $kickoff ? $playable : null, 'free_at' => $free];
    }

    /**
     * Chwila prognozy kondycji: gwizdek następnej kolejki (najbliższy po tej, także w kolejnym sezonie), a bez niej
     * gwizdek tej kolejki + 72 h.
     *
     * @return array{at: int, matchday: Matchday|null}
     */
    public static function forecastAt(Matchday $matchday): array
    {
        $kickoff = $matchday->kickoff_at ?? now();
        $next = Matchday::where('id', '!=', $matchday->id)
            ->where('is_draft', false)
            ->whereNotNull('kickoff_at')
            ->where('kickoff_at', '>', $kickoff)
            ->orderBy('kickoff_at')
            ->first();

        return ['at' => $next?->kickoff_at?->getTimestamp() ?? $kickoff->getTimestamp() + 72 * 3600, 'matchday' => $next];
    }

    /**
     * Czy w meczu Lecha tej kolejki może być dogrywka (zegary 105' i 120' w prognozie, 23.12.2026). Bez pola w kalendarzu:
     * Puchar Polski zawsze, puchary europejskie od lutego do sierpnia (eliminacje i fazy pucharowe), a od września do
     * stycznia nie (faza ligowa). Liga i sparingi nie.
     */
    public static function extraTimePossible(Matchday $matchday): bool
    {
        $competition = MatchCompetition::tryFrom((string) $matchday->competition);

        return match ($competition) {
            MatchCompetition::PolishCup => true,
            MatchCompetition::ChampionsLeague, MatchCompetition::EuropaLeague, MatchCompetition::ConferenceLeague => in_array((int) ($matchday->kickoff_at ?? now())->format('n'), [2, 3, 4, 5, 6, 7, 8], true),
            default => false,
        };
    }

    /**
     * Zmęczony zawodnik: w chwili gwizdka ma 1-3 kreski. Można go wystawić i gra normalnie, ale regeneracja po tym meczu
     * trwa dłużej (restFactor). Pusta bateria i kontuzja: nie do wyboru.
     */
    public static function isTired(int $freeAt, Matchday $matchday): bool
    {
        $bars = self::barsAtKickoff($freeAt, $matchday);

        return $bars >= 1 && $bars <= 3;
    }

    /**
     * Zawodnicy klubu, których nie można wystawić w kolejce (regeneracja bez zmęczonych): id => wolny od.
     *
     * @return array<int, int>
     */
    public static function blocked(?int $userId, ?int $botId, Matchday $matchday): array
    {
        return array_filter(self::locks($userId, $botId, $matchday), fn (int $freeAt) => ! self::isTired($freeAt, $matchday));
    }

    /**
     * Rozliczenie meczu kolejki z raportu meczu Lecha (pamięć podręczna na czas żądania).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function report(Matchday $matchday): array
    {
        return self::$reports[$matchday->id] ??= MatchReport::forMatch($matchday->lech_match_id);
    }

    /** Po zmianie raportu meczu albo w testach. */
    public static function forget(): void
    {
        self::$reports = [];
    }

    /**
     * Wybory klubu w kolejce: typ rozgrywek (wartość) => lista id zawodników.
     *
     * @return array<string, array<int, int>>
     */
    public static function picks(?int $userId, ?int $botId, Matchday $matchday): array
    {
        return DesignatedPlayer::where('matchday_id', $matchday->id)
            ->where($userId !== null ? 'user_id' : 'bot_id', $userId ?? $botId)
            ->orderBy('id')
            ->get(['score_set', 'lech_player_id'])
            ->groupBy(fn (DesignatedPlayer $p) => $p->score_set->value)
            ->map(fn ($group) => $group->pluck('lech_player_id')->all())
            ->all();
    }

    /**
     * Gracz wystawia zawodnika w typie rozgrywek, przenosi go z innego typu albo zdejmuje (klik w tym samym typie).
     * Zasady: typowanie otwarte, gracz gra w tym typie rozgrywek, zawodnik dostępny i nie odpoczywa,
     * w kolejce tylko w jednym typie (przeniesienie zmienia typ), najwyżej max_players w typie.
     *
     * @return string 'added' | 'moved' | 'removed'
     *
     * @throws DomainException
     */
    public static function toggle(User $user, Matchday $matchday, CompetitionType $set, int $playerId): string
    {
        if (! $matchday->isOpenForTips() || ! $matchday->isFilled()) {
            throw new DomainException(__('The line-up can be changed only until kickoff.'));
        }

        if (! Players::canPlay($user)) {
            throw new DomainException(__('You cannot play now.'));
        }

        $existing = DesignatedPlayer::where('matchday_id', $matchday->id)->where('user_id', $user->id)
            ->where('lech_player_id', $playerId)->first();

        if ($existing && $existing->score_set === $set) {
            $existing->delete();

            return 'removed';
        }

        if (! in_array($set, PlayerCompetitions::types($user->id, $matchday->season_id, $matchday->number), true)) {
            throw new DomainException(__('You do not play in these competitions.'));
        }

        if (! self::available()->contains('id', $playerId)) {
            throw new DomainException(__('This player is unavailable.'));
        }

        if ($freeAt = self::blocked($user->id, null, $matchday)[$playerId] ?? 0) {
            throw new DomainException(__('This player rests until :date.', ['date' => Carbon::createFromTimestamp($freeAt, config('app.timezone'))->format('d.m, H:i')]));
        }

        $max = Designation::value('max_players');
        $count = DesignatedPlayer::where('matchday_id', $matchday->id)->where('user_id', $user->id)->where('score_set', $set->value)->count();

        if ($count >= $max) {
            throw new DomainException(__('You can field at most :count players here.', ['count' => $max]));
        }

        if ($existing) {
            $existing->update(['score_set' => $set->value]);

            return 'moved';
        }

        DesignatedPlayer::create([
            'matchday_id' => $matchday->id,
            'user_id' => $user->id,
            'score_set' => $set->value,
            'lech_player_id' => $playerId,
        ]);

        return 'added';
    }

    /**
     * Cofnięcie powołań (21.12.2026): gracz zdejmuje wszystkich wystawionych w kolejce albo tylko w jednym typie rozgrywek.
     * Zasady jak przy zdejmowaniu klikiem: tylko do gwizdka. Zwraca zdjętych (typ rozgrywek => id zawodników),
     * żeby można ich było przywrócić (restore).
     *
     * @return array<string, array<int, int>>
     *
     * @throws DomainException
     */
    public static function recall(User $user, Matchday $matchday, ?CompetitionType $set = null): array
    {
        if (! $matchday->isOpenForTips() || ! $matchday->isFilled()) {
            throw new DomainException(__('The line-up can be changed only until kickoff.'));
        }

        $query = DesignatedPlayer::where('matchday_id', $matchday->id)->where('user_id', $user->id)
            ->when($set, fn ($q) => $q->where('score_set', $set->value));

        $removed = $query->clone()->orderBy('id')->get(['score_set', 'lech_player_id'])
            ->groupBy(fn (DesignatedPlayer $p) => $p->score_set->value)
            ->map(fn ($group) => $group->pluck('lech_player_id')->all())
            ->all();

        $query->delete();

        return $removed;
    }

    /**
     * Przywraca powołania cofnięte przez recall: zawodnik wraca do swoich rozgrywek, jeśli wciąż jest do wystawienia
     * (nie gra już w innych rozgrywkach, jest miejsce, nie odpoczywa). Zwraca, ilu wróciło.
     *
     * @param  array<string, array<int, int>>  $picks  typ rozgrywek => id zawodników
     */
    public static function restore(User $user, Matchday $matchday, array $picks): int
    {
        $taken = array_merge([], ...array_values(self::picks($user->id, null, $matchday)));
        $restored = 0;

        foreach ($picks as $setValue => $ids) {
            $set = CompetitionType::tryFrom((string) $setValue);
            if (! $set) {
                continue;
            }

            foreach ($ids as $playerId) {
                if (in_array((int) $playerId, $taken, true)) {
                    continue;
                }

                try {
                    self::toggle($user, $matchday, $set, (int) $playerId);
                    $restored++;
                } catch (DomainException) {
                    // Zawodnik już nie do wystawienia (pełny skład, odpoczynek, typowanie zamknięte): zostaje poza składem.
                }
            }
        }

        return $restored;
    }

    /**
     * Boty wystawiają w każdym swoim typie rozgrywek od bot_players_min do bot_players_max dostępnych zawodników
     * bez blokady (R7). Losowanie jest stałe dla kolejki i bota, więc ponowne przeliczenie daje ten sam skład.
     *
     * @param  array<int, array<int, string>>  $setsOfBot  bot_id => typy rozgrywek (wartości), w których gra
     */
    public static function pickForBots(Matchday $matchday, array $setsOfBot): void
    {
        DesignatedPlayer::where('matchday_id', $matchday->id)->whereNotNull('bot_id')->delete();

        if ($setsOfBot === []) {
            return;
        }

        $squad = self::available()->pluck('id')->all();
        $locks = self::locksForClubs($matchday, [], array_keys($setsOfBot));
        $min = max(0, Designation::value('bot_players_min'));
        $max = max($min, Designation::value('bot_players_max'));
        $now = now();
        $rows = [];

        foreach ($setsOfBot as $botId => $sets) {
            $random = new Randomizer(new Mt19937(crc32($matchday->id.'-'.$botId)));
            $free = array_values(array_diff($squad, array_keys($locks[self::clubKey(null, $botId)] ?? [])));
            $free = $free === [] ? [] : $random->shuffleArray($free);

            foreach ($sets as $set) {
                $count = min(count($free), $random->getInt($min, $max));

                foreach (array_splice($free, 0, $count) as $playerId) {
                    $rows[] = [
                        'matchday_id' => $matchday->id,
                        'bot_id' => $botId,
                        'score_set' => $set,
                        'lech_player_id' => $playerId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DesignatedPlayer::insert($chunk);
        }
    }

    /**
     * Rozliczenie wystawionych zawodników kolejki (przy przeliczeniu, ScoreMatchday): zapisuje dorobek każdego wyboru
     * i zwraca sumy klubu w typie rozgrywek. Wybór zawodnika z blokadą przepada (counted = false).
     * Doświadczenie do remisów = doświadczenie wystawionych zawodników zebrane w klubie (cała kariera) z tym meczem.
     * Dorobek liczy się tylko z meczów, które się odbyły: $matches = klucz klubu => typ rozgrywek => liczba meczów w kolejce
     * (Liga Legend 0-2). Wybór w typie bez meczu nie daje nic (ani doświadczenia, ani odpoczynku).
     * Sparingi ($friendlies = klucz klubu => typ rozgrywek sparingu, 11.12.2026): gole, asysty, czyste konta i kartki
     * liczą się do sum (wynik sparingu), ale zawodnikowi zostają tylko doświadczenie i odpoczynek, bez wpisu do historii.
     *
     * @param  array<string, array<string, int>>  $matches
     * @param  array<string, array<string, int>>  $friendlies
     * @return array<string, array<string, array{attack: int, defense: int, own_goals: int, experience: float, yellow: int, red: int, card_points: int}>>
     */
    public static function settle(Matchday $matchday, array $matches = [], array $friendlies = []): array
    {
        self::forget();
        $report = self::report($matchday);
        $picks = DesignatedPlayer::with('player:id,position,is_academy')->where('matchday_id', $matchday->id)->get();

        if ($picks->isEmpty()) {
            return [];
        }

        $userIds = $picks->pluck('user_id')->filter()->unique()->values()->all();
        $botIds = $picks->pluck('bot_id')->filter()->unique()->values()->all();
        $locks = self::locksForClubs($matchday, $userIds, $botIds);
        $before = self::experienceBefore($matchday, $userIds, $botIds);
        $cleanGk = Designation::value('clean_sheet_goalkeeper');
        $cleanDf = Designation::value('clean_sheet_defender');
        $totals = [];
        // Dorobek wyborów do zapisu jednym zapytaniem na paczkę (BulkUpdate, 22.12.2026) zamiast UPDATE dla każdego wyboru.
        $updates = [];

        foreach ($picks as $pick) {
            $club = self::clubKey($pick->user_id, $pick->bot_id);
            $freeAt = $locks[$club][$pick->lech_player_id] ?? null;
            $locked = $freeAt !== null && ! self::isTired($freeAt, $matchday);
            $set = $pick->score_set->value;
            $values = self::pickValues($pick, $report, $freeAt, $matchday, $cleanGk, $cleanDf, isset($friendlies[$club][$set]));
            $values['matches'] = $matches[$club][$set] ?? 0;
            $stored = isset($friendlies[$club][$set])
                ? ['goals' => 0, 'assists' => 0, 'own_goals' => 0, 'clean_sheet' => null, 'yellow' => 0, 'red' => false, 'attack' => 0, 'defense' => 0] + $values
                : $values;
            $updates[$pick->id] = $stored;

            $total = $totals[$club][$set] ?? ['attack' => 0, 'defense' => 0, 'own_goals' => 0, 'experience' => 0.0, 'yellow' => 0, 'red' => 0, 'card_points' => 0];

            if (! $locked && $values['matches'] > 0) {
                $total['attack'] += $values['attack'];
                $total['defense'] += $values['defense'];
                $total['own_goals'] += $values['own_goals'];
                $total['experience'] += ($before[$club][$pick->lech_player_id] ?? 0) + $values['experience'];
                $total['yellow'] += $values['yellow'];
                $total['red'] += (int) $values['red'];
                $total['card_points'] += AwardRace::cardPoints((int) $values['yellow'], (bool) $values['red']);
            }
            $totals[$club][$set] = $total;
        }

        BulkUpdate::byId('designated_players', $updates);

        return $totals;
    }

    /**
     * Dorobek jednego wyboru z raportu meczu, bez zapisu (rozliczenie i podgląd na żywo, App\Support\LiveScore).
     * Wybór zawodnika z blokadą przepada (counted = false), zmęczony gra normalnie, ale dłużej odpoczywa.
     *
     * @param  array<int, array<string, mixed>>  $report  raport meczu (self::report)
     * @return array{counted: bool, play_time: float|int, goals: int, assists: int, own_goals: int, clean_sheet: mixed, yellow: int, red: bool, attack: int, defense: int, experience: float, rest_hours: int, rest_factor: float|int}
     */
    public static function pickValues(DesignatedPlayer $pick, array $report, ?int $freeAt, Matchday $matchday, ?int $cleanGk = null, ?int $cleanDf = null, bool $friendly = false): array
    {
        $cleanGk ??= Designation::value('clean_sheet_goalkeeper');
        $cleanDf ??= Designation::value('clean_sheet_defender');
        // Zmęczony (koniec regeneracji blisko): gra normalnie, ale następna regeneracja trwa dłużej.
        $tired = $freeAt !== null && self::isTired($freeAt, $matchday);
        $locked = $freeAt !== null && ! $tired;
        $factor = self::matchRestFactor($freeAt, $matchday, $pick->score_set->value, $friendly);
        $r = $report[$pick->lech_player_id] ?? null;
        // W kadrze meczowej (jedenastka albo ławka): doświadczenie za powołanie i kartki; zagrał: reszta dorobku.
        $inSquad = ! $locked && $r !== null;
        $played = $inSquad && $r['played'];
        $goalkeeper = $pick->player?->position === PlayerPosition::Goalkeeper;

        return [
            'counted' => ! $locked,
            'play_time' => $played ? (float) $r['play_time'] : 0,
            'goals' => $played ? (int) $r['goals'] : 0,
            'assists' => $played ? (int) $r['assists'] : 0,
            'own_goals' => $played ? (int) $r['own_goals'] : 0,
            'clean_sheet' => $played ? $r['clean_sheet'] : null,
            'yellow' => $inSquad ? (int) $r['yellow'] : 0,
            'red' => $inSquad && $r['red'],
            'attack' => $played ? (int) $r['goals'] + (int) $r['assists'] : 0,
            'defense' => $played && $r['clean_sheet'] === true ? ($goalkeeper ? $cleanGk : $cleanDf) : 0,
            // Wystawiony przez klub, a nieobecny w kadrze meczowej Lecha: samo wystawienie daje premię jak ławka (0,5).
            // Wychowanek: doświadczenie z protokołu jest już podwojone, tu podwajamy samą premię za wystawienie.
            'experience' => (float) ($inSquad ? $r['experience'] : ($locked ? 0 : Designation::number('exp_sub') * ($pick->player?->is_academy ? MatchReport::ACADEMY_EXPERIENCE : 1))),
            'rest_hours' => $played ? (int) round($r['rest_hours'] * $factor) : 0,
            'rest_factor' => $factor,
        ];
    }

    /**
     * Najwięcej meczów klubu w kolejce w typie rozgrywek: Liga Legend dwa pojedynki, reszta jeden. Ile się faktycznie
     * odbyło, zapisuje settle w designated_players.matches.
     */
    public static function appearances(CompetitionType|string $set): int
    {
        $value = $set instanceof CompetitionType ? $set->value : $set;

        return $value === CompetitionType::Legends->value ? 2 : 1;
    }

    /**
     * Doświadczenie zawodników w klubie (bieżący pobyt w Lechu, rozliczone kolejki): do kolejności i podglądu w wyborze składu.
     *
     * @return array<int, float> lech_player_id => doświadczenie
     */
    public static function clubExperience(?int $userId, ?int $botId): array
    {
        if ($userId === null && $botId === null) {
            return [];
        }

        return DesignatedPlayer::query()
            ->join('matchdays', 'matchdays.id', '=', 'designated_players.matchday_id')
            ->where('designated_players.counted', true)
            ->where($userId !== null ? 'designated_players.user_id' : 'designated_players.bot_id', $userId ?? $botId)
            // Po odejściu z Lecha i powrocie zawodnik zbiera doświadczenie od zera (Departures).
            ->tap(fn ($q) => Departures::currentStint($q))
            ->groupBy('designated_players.lech_player_id')
            ->selectRaw('designated_players.lech_player_id, '.self::EXPERIENCE_SQL.' as total')
            ->get()
            ->mapWithKeys(fn ($row) => [(int) $row->lech_player_id => round((float) $row->getAttribute('total'), 1)])
            ->all();
    }

    /** Ile ostatnich kolejek liczy się do formy w klubie gracza (płomień przy wyborze składu). */
    public const CLUB_FORM_MATCHDAYS = 10;

    /**
     * Forma w klubie (18.12.2026): doświadczenie zawodników zebrane w klubie z ostatnich CLUB_FORM_MATCHDAYS kolejek
     * (po gwizdku, rozliczone). Automaty dalej używają formy w Lechu (MatchReport::formTotals).
     *
     * @return array<int, float> lech_player_id => forma
     */
    public static function clubForm(?int $userId, ?int $botId): array
    {
        if ($userId === null && $botId === null) {
            return [];
        }

        $recent = Matchday::whereNotNull('kickoff_at')->where('kickoff_at', '<=', now())
            ->orderByDesc('kickoff_at')->limit(self::CLUB_FORM_MATCHDAYS)->pluck('id');

        return DesignatedPlayer::query()
            ->where('designated_players.counted', true)
            ->whereIn('designated_players.matchday_id', $recent)
            ->where($userId !== null ? 'user_id' : 'bot_id', $userId ?? $botId)
            ->groupBy('lech_player_id')
            ->selectRaw('lech_player_id, '.self::EXPERIENCE_SQL.' as total')
            ->get()
            ->mapWithKeys(fn ($row) => [(int) $row->lech_player_id => round((float) $row->getAttribute('total'), 1)])
            ->all();
    }

    /**
     * Bateria kondycji teraz (18.12.2026): kreski (4 niebieska, 3 zielona, 2 żółta, 1 pomarańczowa, 0 pusta czerwona,
     * -1 kontuzja), godziny do pełnego naładowania i chwila, od której znów jest do wyboru (1 kreska).
     *
     * @return array{bars: int, hours: int, next: int, selectable_at: int|null, at: int}
     */
    public static function battery(?int $freeAt, ?int $at = null): array
    {
        // Chwila odniesienia (19.12.2026): teraz, a dla kolejki, której gwizdek już był, stan z chwili gwizdka.
        $at ??= now()->getTimestamp();

        if ($freeAt === null) {
            return ['bars' => 4, 'hours' => 0, 'next' => 0, 'selectable_at' => null, 'at' => $at];
        }

        $hours = self::hoursLeft($freeAt, $at);
        $bars = self::bars($hours);
        // Próg następnej kreski: tyle godzin ładowania zostaje, gdy bateria dostaje kolejną kreskę.
        $threshold = match ($bars) {
            4, 3 => 0,
            2 => Designation::value('battery_bar_3'),
            1 => Designation::value('battery_bar_2'),
            0 => Designation::value('battery_bar_1'),
            default => Designation::value('battery_empty'),
        };

        return ['bars' => $bars, 'hours' => $hours, 'next' => max(0, $hours - $threshold), 'selectable_at' => $freeAt - Designation::value('battery_bar_1') * 3600, 'at' => $at];
    }

    /** Dymek baterii: kreski, godziny do pełnego naładowania i do następnej kreski. */
    /**
     * Kolejne stany baterii aż do pełnej (dymek po przytrzymaniu zawodnika): kreski => chwila osiągnięcia (timestamp).
     *
     * @param  array{bars: int, hours: int, next: int, selectable_at: int|null, at: int}  $battery
     * @return array<int, int>
     */
    public static function batterySchedule(array $battery): array
    {
        $thresholds = [0 => Designation::value('battery_empty'), 1 => Designation::value('battery_bar_1'), 2 => Designation::value('battery_bar_2'), 3 => Designation::value('battery_bar_3'), 4 => 0];
        $schedule = [];
        foreach ($thresholds as $bars => $hours) {
            if ($bars > $battery['bars']) {
                $schedule[$bars] = $battery['at'] + max(1, $battery['hours'] - $hours) * 3600;
            }
        }

        return $schedule;
    }

    /**
     * @param  array{bars: int, hours: int, next: int, selectable_at: int|null, at: int}  $battery
     */
    public static function batteryTitle(array $battery): string
    {
        if ($battery['bars'] >= 4) {
            return __('Fitness :bars/4: fully charged', ['bars' => 4]);
        }

        $next = max(1, $battery['next']);
        $at = fn (int $hours): string => Carbon::createFromTimestamp($battery['at'] + $hours * 3600, config('app.timezone'))->format('d.m, H:i');

        return __('Fitness :bars/4. Next bar: :next_at (in :next h). Full battery: :full_at.', [
            'bars' => max(0, $battery['bars']),
            'next' => $next,
            'next_at' => $at($next),
            'full_at' => $at($battery['hours']),
        ]);
    }

    /**
     * Doświadczenie zawodników zebrane w klubach przed tą kolejką (wszystkie sezony, mecze z wcześniejszym gwizdkiem,
     * od ostatniego powrotu do Lecha, Departures::currentStint).
     *
     * @param  array<int, int>  $userIds
     * @param  array<int, int>  $botIds
     * @return array<string, array<int, float>> klucz klubu => [lech_player_id => doświadczenie]
     */
    public static function experienceBefore(Matchday $matchday, array $userIds, array $botIds): array
    {
        $rows = DesignatedPlayer::query()
            ->join('matchdays', 'matchdays.id', '=', 'designated_players.matchday_id')
            ->where('designated_players.counted', true)
            ->where('designated_players.matchday_id', '!=', $matchday->id)
            ->where('matchdays.kickoff_at', '<', $matchday->kickoff_at ?? now())
            ->where(fn ($q) => $q->whereIn('designated_players.user_id', $userIds)->orWhereIn('designated_players.bot_id', $botIds))
            // Odejście z Lecha zeruje doświadczenie w klubach: liczy się tylko pobyt trwający w chwili gwizdka (Departures).
            ->tap(fn ($q) => Departures::currentStint($q, $matchday->kickoff_at ?? now()))
            ->groupBy('designated_players.user_id', 'designated_players.bot_id', 'designated_players.lech_player_id')
            ->selectRaw('designated_players.user_id, designated_players.bot_id, designated_players.lech_player_id, '.self::EXPERIENCE_SQL.' as total')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[self::clubKey($row->user_id, $row->bot_id)][(int) $row->lech_player_id] = (float) $row->getAttribute('total');
        }

        return $out;
    }

    /** Barwy baterii (18.12.2026): kreski => kolor (niebieska, zielona, żółta, pomarańczowa, czerwona, szara). */
    public const BATTERY_COLORS = [4 => '#2563eb', 3 => '#16a34a', 2 => '#eab308', 1 => '#f97316', 0 => '#dc2626', -1 => '#71717a'];

    /** Klasy plakietki godzin ładowania w kolorze baterii przy tylu godzinach (klasy w buildzie: @source w app.css). */
    public static function lockColor(int $hours): string
    {
        return match (self::bars($hours)) {
            4 => 'bg-blue-600 text-white',
            3 => 'bg-green-600 text-white',
            2 => 'bg-yellow-400 text-zinc-900',
            1 => 'bg-orange-500 text-white',
            0 => 'bg-red-600 text-white',
            default => 'bg-zinc-500 text-white',
        };
    }

    /** Styl plakietki „dostępny od / pełna bateria”: kolor baterii przy tylu godzinach do pełnego naładowania. */
    /** Nazwa stanu kondycji (19.12.2026): optymalna, dobra, średnia, słaba, bez sił, długa regeneracja. */
    public static function fitnessName(int $bars): string
    {
        return match (max(-1, min(4, $bars))) {
            4 => __('Fitness: optimal'),
            3 => __('Fitness: good'),
            2 => __('Fitness: average'),
            1 => __('Fitness: weak'),
            0 => __('Fitness: exhausted'),
            default => __('Fitness: long recovery'),
        };
    }

    /**
     * Następny stan kondycji zawodnika w regeneracji (19.12.2026): kreski i chwila ich osiągnięcia. Bez sił i długa
     * regeneracja: od kiedy znów może zagrać (1 kreska).
     *
     * @param  array{bars: int, hours: int, next: int, selectable_at: int|null, at: int}  $battery
     * @return array{bars: int, at: int}
     */
    public static function nextState(array $battery): array
    {
        $bars = $battery['bars'] <= 0 ? 1 : min(4, $battery['bars'] + 1);

        return ['bars' => $bars, 'at' => self::batterySchedule($battery)[$bars] ?? $battery['at'] + 3600];
    }

    /** Plakietka w kolorze stanu baterii (kreski), np. następnego stanu zawodnika w regeneracji (19.12.2026). */
    public static function barsStyle(int $bars): string
    {
        $bars = max(-1, min(4, $bars));
        $ink = $bars === 2 ? '#18181b' : '#ffffff';

        return 'background-color: '.self::BATTERY_COLORS[$bars]."; color: {$ink};";
    }

    public static function lockStyle(int $hours): string
    {
        $color = self::BATTERY_COLORS[self::bars($hours)];
        $ink = self::bars($hours) === 2 ? '#18181b' : '#ffffff';

        return "background-color: {$color}; color: {$ink};";
    }
}
