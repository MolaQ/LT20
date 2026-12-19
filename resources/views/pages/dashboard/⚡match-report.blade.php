<?php

use App\Actions\Results\SaveMatchdayResult;
use App\Enums\MatchdayStatus;
use App\Enums\Permission;
use App\Enums\PlayerPosition;
use App\Enums\PlayerStatus;
use App\Models\LechMatch;
use App\Models\LechPlayer;
use App\Models\MatchAppearance;
use App\Models\MatchEvent;
use App\Models\Matchday;
use App\Models\MatchdayQuestion;
use App\Support\LiveScore;
use App\Support\MatchReport;
use App\Support\Questions;
use App\Support\TipRules;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Wynik i raport meczu Lecha (desygnowanie zawodników), wszystko klikane, pod telefon:
 *  - 1/3: tablica wyniku jak w /tips (+ / −, szybkie wyniki), dogrywka z golami, seria karnych (informacyjnie),
 *    przy kolejce przeliczenie wyników,
 *  - 2/3: kadra w czterech kolumnach (B, O, P, N) według doświadczenia ze wszystkich raportów; klik dodaje zawodnika
 *    w kolejności trenera: pierwsze 11 do wyjściowej jedenastki, kolejni na ławkę (także ci, którzy nie weszli),
 *  - pod spodem 1/4: protokół meczu jak w relacjach na żywo (gol z asystą, kartka, zmiana, samobój; czas tylko przy zmianie,
 *    drugiej żółtej i czerwonej, punkty osi MatchReport::OFF_LABELS), 3/4: tabela zbiorcza liczona z protokołu
 *    (czas gry, gole, asysty, samobóje, kartki, czyste konto, połowy, odpoczynek, doświadczenie; MatchReport::store).
 *
 * Telefon (poniżej lg): wynik zawsze na górze, a pod nim zakładki Zdarzenia / Skład / Etap / Pytania (Alpine, tab);
 * na komputerze wszystko widać naraz jak dotąd. Pusty skład można wziąć z poprzedniego meczu Lecha (copyPreviousLineup).
 *
 * Kolejka: wynik zapisuje SaveMatchdayResult (przeliczona kolejka przelicza się od razu), zmiany raportu po przycisku
 * „Przelicz ponownie”. Mecz archiwalny z kalendarza (matchdayId = 0): wynik tylko w raporcie.
 * Uwaga: nie nazywaj własności "slots" ani "rows" – Livewire rezerwuje część nazw.
 */
new class extends Component {
    #[Locked]
    public int $lechMatchId = 0;

    #[Locked]
    public int $matchdayId = 0;

    /** Wyjściowa jedenastka. */
    public const STARTERS = 11;

    /** Przeliczenie kolejki w tle trwa (pasek postępu, wire:poll). */
    public bool $recalcRunning = false;

    /** Nowy wpis protokołu: rodzaj (MatchReport::EVENTS), zawodnik, drugi zawodnik (asysta, wchodzący), kartka, czas. */
    public string $eventType = MatchReport::EVENT_GOAL;

    public ?int $eventPlayer = null;

    public ?int $eventOther = null;

    public string $eventCard = 'yellow';

    public ?int $eventSlot = null;

    /** Gol w serii rzutów karnych (MatchReport::SHOOTOUT): bez asysty, liczy się do dorobku i doświadczenia. */
    public bool $eventShootout = false;

    /* ==================================================================
     | DANE
     * ================================================================*/

    #[Computed]
    public function lechMatch(): ?LechMatch
    {
        return LechMatch::find($this->lechMatchId);
    }

    #[Computed]
    public function matchday(): ?Matchday
    {
        return $this->matchdayId ? Matchday::find($this->matchdayId) : null;
    }

    #[Computed]
    public function editable(): bool
    {
        if (!$this->lechMatch || !auth()->user()?->can(Permission::SeasonEdit->value)) {
            return false;
        }

        return !$this->matchday || SaveMatchdayResult::canEdit($this->matchday);
    }

    /**
     * Skład meczu (13.12.2026): składy są znane ok. godzinę przed meczem, więc jedenastkę i ławkę można wpisać
     * także przed gwizdkiem. Wynik, protokół i etap meczu dalej dopiero po rozpoczęciu (editable).
     */
    #[Computed]
    public function lineupEditable(): bool
    {
        if (!$this->lechMatch || !auth()->user()?->can(Permission::SeasonEdit->value)) {
            return false;
        }

        return !$this->matchday || SaveMatchdayResult::canEdit($this->matchday, lineup: true);
    }

    /** Występy w kolejności dodania, klucz = id zawodnika. */
    #[Computed]
    public function appearances()
    {
        return MatchAppearance::where('lech_match_id', $this->lechMatchId)->orderBy('id')->get()->keyBy('lech_player_id');
    }

    /** Protokół meczu w kolejności wpisu. */
    #[Computed]
    public function events()
    {
        return MatchEvent::with(['player:id,name,number', 'other:id,name,number'])->where('lech_match_id', $this->lechMatchId)->orderBy('id')->get();
    }

    /** Doświadczenie zawodników ze wszystkich raportów (kolejność w kolumnach). */
    #[Computed]
    public function totals(): array
    {
        return MatchReport::totalExperience();
    }

    /**
     * Kadra do wyboru według pozycji: dostępni i ci, którzy już są w raporcie, od największego doświadczenia.
     *
     * @return array<string, \Illuminate\Support\Collection<int, LechPlayer>>
     */
    #[Computed]
    public function columns(): array
    {
        $inReport = $this->appearances->keys()->all();
        $totals = $this->totals;
        $players = LechPlayer::query()
            ->where(fn($q) => $q->where('status', PlayerStatus::Available->value)->orWhereIn('id', $inReport))
            ->get()
            ->sortBy(fn(LechPlayer $p) => [-($totals[$p->id] ?? 0), $p->number ?? 999, $p->name]);

        $columns = [];
        foreach (PlayerPosition::cases() as $position) {
            $columns[$position->value] = $players->where('position', $position)->values();
        }

        return $columns;
    }

    /** @return array<int, LechPlayer> */
    #[Computed]
    public function playersById(): array
    {
        return collect($this->columns)->flatten()->keyBy('id')->all();
    }

    /** @return array<int, string> */
    #[Computed]
    public function warnings(): array
    {
        $list = [];
        $starters = $this->appearances->where('started', true)->count();

        if ($this->appearances->isNotEmpty() && $starters !== $this::STARTERS) {
            $list[] = __('The starting eleven has :count players.', ['count' => $starters]);
        }

        return $list;
    }

    /* ==================================================================
     | WYNIK
     * ================================================================*/

    /**
     * + / − przy wyniku: 'lech' i 'opponent' (po 90 minutach), 'et_lech' i 'et_opponent' (gole w dogrywce),
     * 'pen_lech' i 'pen_opponent' (seria rzutów karnych).
     */
    public function bump(string $side, int $delta): void
    {
        $match = $this->lechMatch;
        if (!$this->guard() || !$match) {
            return;
        }

        $step = $delta > 0 ? 1 : -1;
        $clamp = fn(?int $v) => max(0, min(TipRules::MAX_GOALS, (int) $v + $step));

        match ($side) {
            'lech' => $this->saveScore($clamp($match->lech_goals), (int) $match->opponent_goals),
            'opponent' => $this->saveScore((int) $match->lech_goals, $clamp($match->opponent_goals)),
            'et_lech' => $match->update(['et_lech_goals' => $clamp($match->et_lech_goals)]),
            'et_opponent' => $match->update(['et_opponent_goals' => $clamp($match->et_opponent_goals)]),
            'pen_lech' => $match->update(['pen_lech_goals' => $clamp($match->pen_lech_goals)]),
            'pen_opponent' => $match->update(['pen_opponent_goals' => $clamp($match->pen_opponent_goals)]),
            default => null,
        };

        $this->afterReport();
    }

    /** Szybki wynik jednym kliknięciem (np. 2:1). */
    public function pick(int $lech, int $opponent): void
    {
        if (!$this->guard()) {
            return;
        }

        $this->saveScore(max(0, min(TipRules::MAX_GOALS, $lech)), max(0, min(TipRules::MAX_GOALS, $opponent)));
        $this->afterReport();
    }

    /**
     * Wynik po 90 minutach: przy kolejce przez SaveMatchdayResult (kopiuje go do meczu, przeliczona kolejka przelicza się od razu),
     * mecz archiwalny tylko w kalendarzu.
     */
    private function saveScore(int $lech, int $opponent): void
    {
        if (!$this->matchday) {
            $this->lechMatch->update(['lech_goals' => $lech, 'opponent_goals' => $opponent]);

            return;
        }

        $action = app(SaveMatchdayResult::class);

        try {
            $action->saveScore($this->matchday, $lech, $opponent);

            if ($this->matchday->fresh()->status === MatchdayStatus::Played) {
                // Przeliczona kolejka przelicza się od razu, w tle z paskiem postępu.
                unset($this->matchday);
                $this->startRecalc();
            }
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', variant: 'danger', text: $e->getMessage());
        }

        $this->dispatch('match-report-saved');
    }

    /** Dogrywka: kto grał do końca 90 minut, gra do końca dogrywki (i odwrotnie po wyłączeniu). */
    /** Kolejka bez relacji na żywo (08.12.2026): bez Studia, paska NA ŻYWO i tabel na żywo, wyniki dopiero po przeliczeniu. */
    public function toggleLive(): void
    {
        abort_unless(auth()->user()?->can(Permission::SeasonEdit->value), 403);
        if (!$this->matchday) {
            return;
        }
        $this->matchday->update(['live_disabled' => !$this->matchday->live_disabled]);
        LiveScore::touch($this->matchday);
        unset($this->matchday);
    }

    public function toggleExtraTime(): void
    {
        $match = $this->lechMatch;
        if (!$this->guard() || !$match) {
            return;
        }

        $on = !$match->extra_time;
        $match->update(['extra_time' => $on] + ($on ? [] : ['penalties' => false]));

        // Bez dogrywki zdarzenia z dogrywki przesuwają się na koniec 90 minut (MatchReport::protocol i tak przycina czas).
        if (!$on) {
            MatchEvent::where('lech_match_id', $match->id)->where('slot', '>', MatchReport::END_REGULAR)->update(['slot' => MatchReport::END_REGULAR]);
        }

        $this->afterReport();
    }

    /** Seria rzutów karnych po dogrywce (informacyjnie, gole z serii admin dopisuje strzelcom). */
    public function togglePenalties(): void
    {
        $match = $this->lechMatch;
        if (!$this->guard() || !$match) {
            return;
        }

        $on = !$match->penalties;
        $match->update(['penalties' => $on, 'pen_lech_goals' => $on ? 0 : null, 'pen_opponent_goals' => $on ? 0 : null]);
        $this->afterReport();
    }

    /** Przycisk „Przelicz wyniki” / „Przelicz ponownie” (tylko kolejka): przeliczenie w tle z paskiem postępu. */
    public function recalculate(): void
    {
        if (!$this->guard() || !$this->matchday) {
            return;
        }

        try {
            SaveMatchdayResult::ensureEditable($this->matchday);
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', variant: 'danger', text: $e->getMessage());

            return;
        }

        $this->startRecalc();
    }

    /** Wysyła przeliczenie do kolejki zadań (Jobs\RecalculateMatchday). Przy QUEUE_CONNECTION=sync kończy się od razu. */
    private function startRecalc(): void
    {
        $this->recalcRunning = true;
        \App\Support\RecalcProgress::start($this->matchday->id);
        $this->checkRecalc();
    }

    /** Przycisk „Przelicz teraz (bez kolejki)”: zadanie za długo czeka w kolejce, bo worker albo cron nie działa. */
    public function recalculateNow(): void
    {
        if (!$this->guard() || !$this->matchday || !\App\Support\RecalcProgress::stalled($this->matchday->id)) {
            return;
        }

        $this->recalcRunning = true;
        \App\Support\RecalcProgress::runNow($this->matchday->id);
        $this->checkRecalc();
    }

    /** Odpytywane co chwilę (wire:poll), dopóki przeliczenie trwa. */
    public function checkRecalc(): void
    {
        $progress = $this->matchday ? \App\Support\RecalcProgress::get($this->matchday->id) : null;

        if (!$this->recalcRunning || !$progress || !in_array($progress['status'], ['done', 'failed'], true)) {
            return;
        }

        $this->recalcRunning = false;
        \App\Support\RecalcProgress::forget($this->matchday->id);
        $this->refresh();
        $this->dispatch('match-report-saved');
        $this->dispatch('recalc-finished');
        $this->dispatch('ui-toast', variant: $progress['status'] === 'done' ? 'success' : 'danger', text: $progress['message']);
    }

    #[Computed]
    public function recalcProgress(): ?array
    {
        return $this->matchday ? \App\Support\RecalcProgress::get($this->matchday->id) : null;
    }

    /* ==================================================================
     | SKŁAD
     * ================================================================*/

    /** Klik w kolumnie: dodaje zawodnika (pierwsze 11 do wyjściowej jedenastki, potem rezerwowi) albo go usuwa. */
    public function togglePlayer(int $playerId): void
    {
        if (!$this->guardLineup() || !isset($this->playersById[$playerId])) {
            return;
        }

        if ($existing = $this->appearances->get($playerId)) {
            $existing->delete();
            MatchEvent::where('lech_match_id', $this->lechMatchId)
                ->where(fn($q) => $q->where('lech_player_id', $playerId)->orWhere('other_player_id', $playerId))
                ->delete();
        } else {
            $started = $this->appearances->where('started', true)->count() < $this::STARTERS;
            MatchAppearance::create([
                'lech_match_id' => $this->lechMatchId,
                'lech_player_id' => $playerId,
                'started' => $started,
                // Ławka gra dopiero po zmianie w protokole.
                'on_slot' => $started ? 0 : null,
                'off_slot' => $this->end(),
            ]);
        }

        $this->afterReport();
    }

    /**
     * Poprzedni mecz Lecha z wpisanym składem (przed tym meczem), z którego można skopiować skład.
     */
    #[Computed]
    public function previousMatch(): ?LechMatch
    {
        $match = $this->lechMatch;
        if (!$match || !$match->kickoff_at) {
            return null;
        }

        return LechMatch::where('id', '!=', $match->id)
            ->where('kickoff_at', '<', $match->kickoff_at)
            ->whereHas('appearances')
            ->orderByDesc('kickoff_at')
            ->first();
    }

    /**
     * Skład z poprzedniego meczu: ta sama jedenastka i ławka (bez wykluczonych z kadry), tylko gdy skład jest pusty.
     * Zmiany i zdarzenia się nie kopiują: ławka czeka na zmianę w protokole.
     */
    public function copyPreviousLineup(): void
    {
        $previous = $this->previousMatch;
        if (!$this->guardLineup() || !$previous || $this->appearances->isNotEmpty()) {
            return;
        }

        $excluded = LechPlayer::where('status', '!=', PlayerStatus::Available->value)->pluck('id')->all();
        $copied = 0;
        foreach (MatchAppearance::where('lech_match_id', $previous->id)->orderBy('id')->get() as $old) {
            if (in_array($old->lech_player_id, $excluded, true)) {
                continue;
            }
            MatchAppearance::create([
                'lech_match_id' => $this->lechMatchId,
                'lech_player_id' => $old->lech_player_id,
                'started' => $old->started,
                'on_slot' => $old->started ? 0 : null,
                'off_slot' => $this->end(),
            ]);
            $copied++;
        }

        $this->afterReport();
        $this->dispatch('ui-toast', variant: 'success', text: trans_choice('Copied :count player from the previous match.|Copied :count players from the previous match.', $copied, ['count' => $copied]));
    }

    /** Przeniesienie między wyjściową jedenastką a rezerwowymi. */
    public function toggleRole(int $playerId): void
    {
        $a = $this->guardLineup() ? $this->appearances->get($playerId) : null;
        if (!$a) {
            return;
        }

        $a->update(['started' => !$a->started]);
        $this->afterReport();
    }

    /* ==================================================================
     | PROTOKÓŁ
     * ================================================================*/

    public function setEventType(string $type): void
    {
        if (in_array($type, MatchReport::EVENTS, true)) {
            $this->eventType = $type;
            $this->eventPlayer = null;
            $this->eventOther = null;
            $this->eventSlot = null;
            $this->eventShootout = false;
        }
    }

    /**
     * Zawodnicy do wyboru w protokole: 'played' (zagrał: gol, asysta, samobój), 'pitch' (jest na boisku do końca: schodzący),
     * 'bench' (rezerwowy, który jeszcze nie wszedł), 'squad' (cały skład meczu: kartki).
     *
     * @return array<int, int> id zawodników w kolejności składu
     */
    public function eventChoices(string $group): array
    {
        $end = $this->end();

        return $this->appearances
            ->filter(fn(MatchAppearance $a) => match ($group) {
                'played' => $a->started || $a->on_slot !== null,
                'pitch' => ($a->started || $a->on_slot !== null) && $a->off_slot >= $end,
                'bench' => !$a->started && $a->on_slot === null,
                default => true,
            })
            ->keys()->all();
    }

    /** Dodaje wpis do protokołu (kolejność wpisu = kolejność zdarzeń w relacji). */
    public function addEvent(): void
    {
        if (!$this->guard()) {
            return;
        }

        $type = $this->eventType;
        $player = $this->eventPlayer;
        $other = $this->eventOther;
        $needsSlot = $type === MatchReport::EVENT_SUB || ($type === MatchReport::EVENT_CARD && $this->eventCard !== 'yellow');
        $shootout = $type === MatchReport::EVENT_GOAL && $this->eventShootout && (bool) $this->lechMatch?->penalties;
        if ($shootout) {
            $other = null;
        }
        $group = match ($type) {
            MatchReport::EVENT_SUB => 'pitch',
            MatchReport::EVENT_CARD => 'squad',
            default => 'played',
        };

        $error = match (true) {
            $player === null || !in_array($player, $this->eventChoices($group), true) => __('Choose a player.'),
            $type === MatchReport::EVENT_CARD && !in_array($this->eventCard, MatchReport::CARDS, true) => __('Choose a card.'),
            $needsSlot && ($this->eventSlot === null || !isset(MatchReport::OFF_LABELS[$this->eventSlot]) || $this->eventSlot > $this->end()) => __('Choose when it happened.'),
            $other !== null && $type === MatchReport::EVENT_GOAL && ($other === $player || !in_array($other, $this->eventChoices('played'), true)) => __('Choose a player.'),
            $other !== null && $type === MatchReport::EVENT_SUB && !in_array($other, $this->eventChoices('bench'), true) => __('Choose a player.'),
            default => null,
        };

        if ($error) {
            $this->dispatch('ui-toast', variant: 'danger', text: $error);

            return;
        }

        MatchEvent::create([
            'lech_match_id' => $this->lechMatchId,
            'type' => $type,
            'lech_player_id' => $player,
            'other_player_id' => in_array($type, [MatchReport::EVENT_GOAL, MatchReport::EVENT_SUB], true) ? $other : null,
            'card' => $type === MatchReport::EVENT_CARD ? $this->eventCard : null,
            'slot' => $shootout ? MatchReport::SHOOTOUT : ($needsSlot ? $this->eventSlot : null),
        ]);

        $this->eventPlayer = null;
        $this->eventOther = null;
        $this->eventSlot = null;
        $this->eventShootout = false;
        $this->afterReport();
    }

    public function deleteEvent(int $eventId): void
    {
        if (!$this->guard()) {
            return;
        }

        MatchEvent::where('lech_match_id', $this->lechMatchId)->whereKey($eventId)->delete();
        $this->afterReport();
    }

    /* ==================================================================
     | POMOCNICZE
     * ================================================================*/

    /** Koniec meczu na osi: 90 minut albo koniec dogrywki. */
    private function end(): int
    {
        return $this->lechMatch?->extra_time ? MatchReport::END_EXTRA : MatchReport::END_REGULAR;
    }

    /** Po każdej zmianie: kolumny wyliczane od nowa, a strony graczy z kolejką na żywo przeładują dane. */
    private function afterReport(): void
    {
        if ($match = LechMatch::find($this->lechMatchId)) {
            MatchReport::store($match);
        }
        if ($this->matchdayId) {
            LiveScore::touch($this->matchdayId);
        }

        $this->refresh();
    }

    /* ==================================================================
     | NA ŻYWO: etap meczu i pytania kolejki (App\Support\LiveScore)
     * ================================================================*/

    /** Etap meczu (pierwsza połowa … koniec meczu): napis na stronach graczy, a „koniec” utrwala wynik i czyste konta. */
    public function setPhase(string $phase): void
    {
        if (!$this->guard() || !$this->matchday) {
            return;
        }
        // „auto” (albo nieznany etap) = etap z zegara (LiveScore::phase).
        // Z chwilą kliknięcia (LiveScore::setPhase): minuta i etap liczą się od niej, bez przesunięcia o doliczony czas.
        LiveScore::setPhase($this->matchday, $phase);
        LiveScore::touch($this->matchday);
        unset($this->matchday);
    }

    /** Pytania kolejki ze wszystkich zestawów (Ekstraklasa, Puchar, puchary europejskie, Liga Legend), zestaw => pytania. */
    #[Computed]
    public function liveQuestions()
    {
        return $this->matchday ? Questions::for($this->matchday)->groupBy('score_set') : collect();
    }

    /**
     * Etap rozstrzygnięcia pytań kolejki (z banku): id pytania => etap (Questions::STAGES), pytanie spoza banku: koniec meczu.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function liveStages(): array
    {
        $questions = $this->liveQuestions->flatten();
        $stages = \App\Models\QuestionTemplate::whereIn('id', $questions->pluck('question_template_id')->filter())->pluck('settles_at', 'id');

        return $questions->mapWithKeys(fn ($q) => [$q->id => (string) ($stages[$q->question_template_id] ?? Questions::DEFAULT_STAGE)])->all();
    }

    /** Jak odpowiadali gracze: id pytania => odsetek TAK i liczba odpowiedzi. */
    #[Computed]
    public function liveCrowd(): array
    {
        return Questions::crowd($this->liveQuestions->flatten()->pluck('id'));
    }

    /** Rozstrzygnięcie pytania w trakcie meczu: 'yes', 'no', 'void' albo '' (cofnięcie). */
    /**
     * To samo pytanie w kilku zestawach naraz (08.12.2026): jedno dotknięcie rozstrzyga wszystkie.
     *
     * @param  array<int, int|string>  $questionIds
     */
    public function settleQuestions(array $questionIds, string $value): void
    {
        abort_unless(auth()->user()?->can(Permission::SeasonEdit->value), 403);
        $ids = array_slice(array_map('intval', $questionIds), 0, 20);
        foreach (MatchdayQuestion::where('matchday_id', $this->matchdayId)->whereIn('id', $ids)->get() as $question) {
            Questions::settle($question, in_array($value, ['yes', 'no', 'void'], true) ? $value : '');
        }
        unset($this->liveQuestions, $this->liveStages);
    }

    public function settleQuestion(int $questionId, string $value): void
    {
        abort_unless(auth()->user()?->can(Permission::SeasonEdit->value), 403);
        $question = MatchdayQuestion::where('matchday_id', $this->matchdayId)->findOrFail($questionId);
        Questions::settle($question, in_array($value, ['yes', 'no', 'void'], true) ? $value : '');
        unset($this->liveQuestions, $this->liveStages);
    }

    private function guard(): bool
    {
        abort_unless(auth()->user()?->can(Permission::SeasonEdit->value), 403);

        if (!$this->editable) {
            $this->dispatch('ui-toast', variant: 'danger', text: __('This match report cannot be changed now.'));

            return false;
        }

        return true;
    }

    /** Jak guard(), ale dla składu: przed rozpoczęciem meczu też wolno. */
    private function guardLineup(): bool
    {
        abort_unless(auth()->user()?->can(Permission::SeasonEdit->value), 403);

        if (!$this->lineupEditable) {
            $this->dispatch('ui-toast', variant: 'danger', text: __('This match report cannot be changed now.'));

            return false;
        }

        return true;
    }

    private function refresh(): void
    {
        unset($this->lechMatch, $this->matchday, $this->editable, $this->lineupEditable, $this->appearances, $this->events, $this->totals, $this->columns, $this->playersById, $this->warnings, $this->previousMatch);
    }
}; ?>

<div>
    @if (!$this->lechMatch)
        <x-ui.callout variant="warning" icon="exclamation-triangle" :heading="__('This matchday has no Lech match from the calendar yet.')" />
    @else
        @php
            $match = $this->lechMatch;
            $md = $this->matchday;
            $editable = $this->editable;
            $lineupEditable = $this->lineupEditable;
            $appearances = $this->appearances;
            $players = $this->playersById;
            $totals = $this->totals;
            $end = $match->extra_time ? \App\Support\MatchReport::END_EXTRA : \App\Support\MatchReport::END_REGULAR;
            $starters = $appearances->where('started', true);
            $subs = $appearances->where('started', false);
            $fmt = fn ($v) => \App\Support\ClubStats::format($v);

            $boardBtn = 'flex h-10 w-16 items-center justify-center rounded-xl border border-zinc-300 bg-ui-surface text-xl font-black text-club shadow-sm transition active:scale-95 hover:bg-lech-50 disabled:opacity-40 dark:border-zinc-600 dark:hover:bg-zinc-700';
            $quickScores = [[0, 0], [1, 0], [2, 0], [2, 1], [3, 1], [1, 1], [2, 2], [0, 1], [1, 2]];
        @endphp

        @php
            // Telefon: zakładki pod wynikiem (na komputerze wszystko widać naraz). Bez składu zaczynamy od składu.
            $mobileTabs = array_filter([
                'events' => __('Events'),
                'squad' => __('Squad'),
                'stage' => __('Stage'),
                'questions' => $md && $this->liveQuestions->isNotEmpty() ? __('Questions') : null,
            ]);
            $only = fn (string $tab) => "{ 'max-lg:hidden': tab !== '{$tab}' }";
            // 17.12.2026: na komputerze też zakładki (wynik i etap zawsze po lewej), żeby do pytań nie przewijać przez skład.
            $tabOnly = fn (string $tab) => "{ 'hidden': tab !== '{$tab}' }";
            $openQuestions = $md ? $this->liveQuestions->flatten()->filter(fn ($q) => !$q->voided && $q->correct === null)->count() : 0;
            $deskTabs = array_filter([
                'events' => [__('Events'), 'list-bullet', $this->events->count()],
                'squad' => [__('Squad'), 'user-group', $starters->count().'/'.$this::STARTERS],
                'questions' => $md && $this->liveQuestions->isNotEmpty() ? [__('Questions'), 'question-mark-circle', $openQuestions] : null,
            ]);
        @endphp
        <div x-data="{ tab: '{{ $appearances->isEmpty() ? 'squad' : 'events' }}' }">
        <div class="grid gap-3 lg:grid-cols-3 lg:grid-rows-[auto_auto_1fr] lg:gap-x-6 lg:gap-y-0">
            {{-- 1/3: wynik (na komputerze cała wysokość po lewej), 2/3: zakładki --}}
            <div class="contents">
                <div class="overflow-hidden rounded-2xl border border-ui-line bg-ui-surface shadow-sm max-lg:order-1 max-lg:border-0 max-lg:bg-transparent max-lg:shadow-none lg:col-start-1 lg:row-span-3 lg:row-start-1 lg:self-start">
                    <div class="space-y-4 px-4 py-5 max-lg:hidden">
                        <div class="grid grid-cols-[1fr_auto_1fr] items-center gap-2">
                            {{-- Gospodarz po lewej, jak w prawdziwym meczu --}}
                            @php
                                $boardSides = ['lech' => config('club.name'), 'opponent' => $match->opponent ?: __('Opponent')];
                                if (! $match->is_home) {
                                    $boardSides = array_reverse($boardSides, true);
                                }
                            @endphp
                            @foreach ($boardSides as $side => $team)
                                @if (! $loop->first)
                                    <span class="pt-6 text-3xl font-black text-zinc-400">:</span>
                                @endif
                                @php
                                    $goals = $side === 'lech' ? $match->lech_goals : $match->opponent_goals;
                                @endphp
                                <div class="flex flex-col items-center gap-2" wire:key="board-{{ $side }}">
                                    <span class="w-full truncate text-center text-sm font-bold">{{ $team }}</span>
                                    <button type="button" wire:click="bump('{{ $side }}', 1)" @disabled(!$editable) class="{{ $boardBtn }}" aria-label="{{ __('One goal more') }}">+</button>
                                    <span class="lech-banner flex size-16 items-center justify-center rounded-2xl text-4xl font-black tabular-nums shadow-inner {{ $goals === null ? 'opacity-50' : '' }}">{{ $goals ?? 0 }}</span>
                                    <button type="button" wire:click="bump('{{ $side }}', -1)" @disabled(!$editable || !$goals) class="{{ $boardBtn }}" aria-label="{{ __('One goal less') }}">−</button>
                                </div>
                            @endforeach
                        </div>

                        @if ($editable)
                            <div class="flex flex-wrap justify-center gap-1.5">
                                @foreach ($quickScores as [$quickLech, $quickOpp])
                                    @php
                                        $quickOn = $match->lech_goals === $quickLech && $match->opponent_goals === $quickOpp;
                                    @endphp
                                    <button type="button" wire:click="pick({{ $quickLech }}, {{ $quickOpp }})"
                                        class="{{ $quickOn ? 'border-lech-600 bg-club text-club-ink' : 'border-zinc-300 text-ui-ink hover:border-lech-400 dark:border-zinc-600 ' }} rounded-full border px-3 py-1 text-sm font-bold tabular-nums transition">
                                        {{ \App\Support\ScoreLine::format($match->is_home, $quickLech, $quickOpp) }}
                                    </button>
                                @endforeach
                            </div>
                        @endif
                        <x-ui.text class="text-center text-xs">{{ __('Score after 90 minutes.') }}</x-ui.text>
                    </div>

                    {{-- Etap meczu na żywo: napis na stronach graczy, „koniec” utrwala wynik i czyste konta (App\Support\LiveScore) --}}
                    @if ($md && $md->status !== \App\Enums\MatchdayStatus::Played)
                        <div class="space-y-2 border-t border-ui-line px-4 py-4" x-bind:class="{{ $only('stage') }}">
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-xs font-semibold uppercase tracking-wide text-ui-muted">{{ __('Match stage') }}</span>
                                @if (\App\Support\LiveScore::isLive($md))
                                    <span class="flex items-center gap-1.5 text-xs font-bold text-red-600 dark:text-red-400"><span class="live-dot size-2 rounded-full bg-red-500"></span>{{ __('LIVE') }}</span>
                                @endif
                            </div>
                            <x-ui.checkbox :checked="$md->live_disabled" wire:click="toggleLive" :label="__('No live coverage for this matchday')"
                                :description="__('Use it when nobody will enter events during the match: no live studio, LIVE bar or live tables; players see the results after the recalculation.')" />
                            @if (!$md->live_disabled)
                            @php
                                // Bez wyboru etap idzie sam z zegarem; klik potrzebny tylko na „Koniec meczu” (utrwala wynik) albo gdy mecz się opóźnia.
                                $auto = $md->live_phase === null;
                                $nowPhase = \App\Support\LiveScore::phase($md);
                                $nowMinute = \App\Support\LiveScore::minuteLabel($md);
                                $phaseTimes = \App\Support\LiveScore::phaseTimes($md);
                                $phaseButtons = ['auto' => __('Auto'), 'first_half' => null, 'half_time' => null, 'second_half' => null, 'full_time' => null];
                            @endphp
                            <div class="grid grid-cols-5 gap-1 rounded-xl bg-ui-raised p-1">
                                @foreach ($phaseButtons as $phaseKey => $phaseText)
                                    {{-- Podświetlony etap, który widzą gracze (np. po przerwie druga połowa rusza sama), a „Auto”, gdy nic nie kliknięto --}}
                                    @php $phaseOn = $phaseKey === 'auto' ? $auto : $nowPhase === $phaseKey; @endphp
                                    <button type="button" wire:click="setPhase('{{ $phaseKey }}')" @disabled(!$editable) wire:key="phase-{{ $phaseKey }}"
                                        class="{{ $phaseOn ? 'bg-club text-club-ink shadow-sm' : 'text-ui-muted hover:text-ui-ink' }} {{ $phaseKey === 'full_time' && !$phaseOn ? 'text-red-600 dark:text-red-400' : '' }} rounded-lg px-1 py-1.5 text-[11px] font-semibold leading-tight transition disabled:opacity-50">
                                        {{ $phaseText ?? \App\Support\LiveScore::phaseLabel($phaseKey) }}
                                    </button>
                                @endforeach
                            </div>
                            @if ($match?->extra_time)
                                <button type="button" wire:click="setPhase('extra_time')" @disabled(!$editable)
                                    class="{{ $nowPhase === 'extra_time' ? 'bg-club text-club-ink shadow-sm' : 'bg-ui-raised text-ui-muted hover:text-ui-ink' }} w-full rounded-lg px-2 py-1.5 text-[11px] font-semibold transition disabled:opacity-50">{{ __('Extra time') }}</button>
                            @endif
                            <p class="text-sm font-semibold">{{ __('Players see: :phase', ['phase' => \App\Support\LiveScore::phaseLabel($nowPhase)]) }}@if ($nowMinute) · {{ $nowMinute }}@endif</p>
                            @if ($phaseTimes !== [])
                                <p class="text-xs text-ui-muted">
                                    @foreach ($phaseTimes as $timeKey => $timeAt)
                                        {{ \App\Support\LiveScore::phaseLabel($timeKey) }} {{ $timeAt->timezone(config('app.timezone'))->format('H:i') }}@if (!$loop->last) · @endif
                                    @endforeach
                                </p>
                            @endif
                            <x-ui.text class="text-xs">{{ __('Click “Half-time” at the whistle and “2nd half” at the restart: the minute counts from your click, so added time does not shift it. Without a click after half-time the 2nd half starts by itself after 15 minutes. “Full time” fixes the score and clean sheets. “Auto” clears the clicks and the clock from kick-off leads again.') }}</x-ui.text>
                            <x-ui.text class="text-xs">{{ __('Every change here, in the score, the line-up, the protocol and the questions refreshes the live pages of the players at once.') }}</x-ui.text>
                            @php $feedStats = \App\Support\LiveFeed::stats(); @endphp
                            {{-- Tylko przy problemie z plikami na żywo (App\Support\LiveFeed), z tym, co zrobić --}}
                            @if ($feedStats && !$feedStats['public'])
                                <x-ui.callout variant="warning" icon="exclamation-triangle" :heading="__('Live pages are working, but slower than they could.')">
                                    {{ __('The server cannot write to the public/live folder, so every viewer goes through PHP. The installation script sets it within a minute; if this message stays, set the permissions of public/live to 775 in the file manager.') }}
                                </x-ui.callout>
                            @elseif ($feedStats && $feedStats['ms'] > 10000)
                                <x-ui.callout variant="warning" icon="clock" :heading="__('Live updates are late (:seconds s).', ['seconds' => (int) round($feedStats['ms'] / 1000)])">
                                    {{ __('Players see your changes with this delay. Nothing to do now; tell Claude if it repeats.') }}
                                </x-ui.callout>
                            @endif
                            @endif
                        </div>
                    @endif

                    {{-- Dogrywka i karne --}}
                    <div class="space-y-3 border-t border-ui-line px-4 py-4" x-bind:class="{{ $only('stage') }}">
                        <x-ui.checkbox :checked="$match->extra_time" wire:click="toggleExtraTime" :disabled="! $editable" :label="__('Extra time')"
                            :description="__('Players who played until the 90th minute play until the 120th.')" />

                        @if ($match->extra_time)
                            @include('partials.score-pair', ['label' => __('Goals in extra time'), 'lechKey' => 'et_lech', 'oppKey' => 'et_opponent', 'lechValue' => $match->et_lech_goals, 'oppValue' => $match->et_opponent_goals, 'lechHome' => $match->is_home])

                            <x-ui.checkbox :checked="$match->penalties" wire:click="togglePenalties" :disabled="! $editable" :label="__('Penalty shootout')"
                                :description="__('The shootout score. Add every scorer in the protocol as a goal with “Penalty shootout”: it counts to the contribution (attack) and experience like a goal in the match.')" />

                            @if ($match->penalties)
                                @include('partials.score-pair', ['label' => __('Penalty shootout'), 'lechKey' => 'pen_lech', 'oppKey' => 'pen_opponent', 'lechValue' => (int) $match->pen_lech_goals, 'oppValue' => (int) $match->pen_opponent_goals, 'lechHome' => $match->is_home])
                            @endif
                        @endif
                    </div>

                    {{-- Przeliczenie kolejki --}}
                    @if ($md && auth()->user()->can(\App\Enums\Permission::SeasonEdit->value))
                        @php
                            $played = $md->status === \App\Enums\MatchdayStatus::Played;
                        @endphp
                        <div class="space-y-2 border-t border-ui-line px-4 py-4" x-bind:class="{{ $only('stage') }}">
                            <x-ui.text class="text-xs">
                                @if ($md->lech_goals === null)
                                    {{ __('Enter the score, the line-up and the events, then recalculate the matchday.') }}
                                @elseif (!$played)
                                    {{ __('The result is saved, but the matchday is not recalculated yet.') }}
                                @else
                                    {{ __('Score changes recalculate the matchday at once. After line-up changes, recalculate again.') }}
                                @endif
                            </x-ui.text>
                            @if ($recalcRunning)
                                {{-- Pasek postępu przeliczenia w tle (Jobs\RecalculateMatchday) --}}
                                @php $progress = $this->recalcProgress ?? ['percent' => 2, 'label' => __('Waiting in the queue')]; @endphp
                                <div wire:poll.750ms="checkRecalc" class="space-y-1.5" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $progress['percent'] }}">
                                    <div class="flex justify-between text-xs font-semibold">
                                        <span>{{ $progress['label'] }}</span><span class="tabular-nums">{{ $progress['percent'] }}%</span>
                                    </div>
                                    <div class="h-2.5 overflow-hidden rounded-full bg-ui-line">
                                        <div class="h-full rounded-full bg-lech-600 transition-[width] duration-700" style="width: {{ $progress['percent'] }}%"></div>
                                    </div>
                                    @if (($progress['status'] ?? '') === 'queued')
                                        <x-ui.text class="text-xs">{{ __('The recalculation starts within a minute (queue worker or cron).') }}</x-ui.text>
                                        @if (\App\Support\RecalcProgress::stalled($md->id))
                                            {{-- Worker albo cron nie działa: przeliczenie od razu, w tym żądaniu (RecalcProgress::runNow) --}}
                                            <x-ui.text class="text-xs">{{ __('The queue is not responding. You can recalculate right away, it may take a minute.') }}</x-ui.text>
                                            <x-ui.btn class="w-full" size="sm" variant="primary" icon="bolt" wire:click="recalculateNow" wire:loading.attr="disabled" wire:target="recalculateNow">
                                                <span wire:loading.remove wire:target="recalculateNow">{{ __('Recalculate now (without the queue)') }}</span>
                                                <span wire:loading wire:target="recalculateNow">{{ __('Recalculating without the queue') }}…</span>
                                            </x-ui.btn>
                                        @endif
                                    @endif
                                </div>
                            @else
                                <x-ui.btn class="w-full" :variant="$played ? 'filled' : 'primary'" icon="calculator" wire:click="recalculate" wire:loading.attr="disabled"
                                    :disabled="$md->lech_goals === null || ! $editable">
                                    {{ $played ? __('Recalculate again') : __('Recalculate results') }}
                                </x-ui.btn>
                            @endif
                        </div>
                    @endif
                </div>

                {{-- Telefon: zakładki pod wynikiem, przyklejone do góry przy przewijaniu --}}
                {{-- 08.12.2026: na telefonie wynik z +/− jedzie razem z zakładkami, więc gol wpisuje się z każdej zakładki bez przewijania do góry --}}
                <nav class="sticky top-0 z-20 -mx-1 space-y-1 rounded-2xl bg-ui-bg/90 p-1 backdrop-blur max-lg:order-2 lg:hidden" aria-label="{{ __('Match report') }}">
                    <div class="flex items-center justify-center gap-2 rounded-xl border border-ui-line bg-ui-surface px-2 py-1.5">
                        @foreach ($boardSides as $side => $team)
                            @if (! $loop->first)
                                <span class="text-xl font-black text-zinc-400">:</span>
                            @endif
                            @php $miniGoals = $side === 'lech' ? $match->lech_goals : $match->opponent_goals; @endphp
                            <div class="flex min-w-0 items-center gap-1" wire:key="mini-{{ $side }}">
                                @if ($loop->first)
                                    <span class="max-w-20 truncate text-xs font-bold">{{ $team }}</span>
                                @endif
                                <button type="button" wire:click="bump('{{ $side }}', -1)" @disabled(!$editable || !$miniGoals) class="grid size-9 place-items-center rounded-lg border border-ui-line text-lg font-black text-club disabled:opacity-30" aria-label="{{ __('One goal less') }}">−</button>
                                <span class="lech-banner grid h-10 w-10 place-items-center rounded-xl text-2xl font-black tabular-nums">{{ $miniGoals ?? 0 }}</span>
                                <button type="button" wire:click="bump('{{ $side }}', 1)" @disabled(!$editable) class="grid size-9 place-items-center rounded-lg border border-club/40 bg-club/10 text-lg font-black text-club disabled:opacity-30" aria-label="{{ __('One goal more') }}">+</button>
                                @if ($loop->last)
                                    <span class="max-w-20 truncate text-xs font-bold">{{ $team }}</span>
                                @endif
                            </div>
                        @endforeach
                    </div>
                    <div class="grid gap-1" style="grid-template-columns: repeat({{ count($mobileTabs) }}, minmax(0, 1fr))">
                    @foreach ($mobileTabs as $tabKey => $tabLabel)
                        <button type="button" x-on:click="tab = '{{ $tabKey }}'" x-bind:aria-pressed="tab === '{{ $tabKey }}'"
                            x-bind:class="tab === '{{ $tabKey }}' ? 'bg-club text-club-ink shadow-sm' : 'bg-ui-surface text-ui-ink'"
                            class="min-h-11 rounded-xl border border-ui-line text-sm font-semibold">{{ $tabLabel }}</button>
                    @endforeach
                    </div>
                </nav>

                <div class="max-lg:contents lg:col-span-2 lg:col-start-2 lg:row-start-1 lg:mb-4 lg:space-y-3">
                    {{-- Komputer: zakładki nad prawą kolumną --}}
                    <nav class="flex gap-1 rounded-2xl border border-ui-line bg-ui-surface p-1 shadow-sm max-lg:hidden" aria-label="{{ __('Match report') }}">
                        @foreach ($deskTabs as $tabKey => [$tabLabel, $tabIcon, $tabCount])
                            <button type="button" x-on:click="tab = '{{ $tabKey }}'" x-bind:aria-pressed="tab === '{{ $tabKey }}'"
                                x-bind:class="tab === '{{ $tabKey }}' ? 'bg-club text-club-ink shadow-sm' : 'text-ui-muted hover:bg-ui-raised hover:text-ui-ink'"
                                class="flex flex-1 items-center justify-center gap-2 rounded-xl px-3 py-2 text-sm font-semibold transition">
                                <x-ui.icon :name="$tabIcon" variant="micro" />
                                <span>{{ $tabLabel }}</span>
                                <span class="rounded-full bg-ui-raised px-1.5 text-xs font-bold tabular-nums text-ui-ink">{{ $tabCount }}</span>
                            </button>
                        @endforeach
                    </nav>
                    @foreach ($this->warnings as $warning)
                        <div class="max-lg:order-3"><x-ui.callout variant="warning" icon="exclamation-triangle" :heading="$warning" /></div>
                    @endforeach
                </div>

                {{--
                    Pytania kolejki ze wszystkich zestawów (akordeon, jeden zestaw na raz): rozstrzygasz, gdy odpowiedź jest pewna.
                    W trakcie meczu widać tylko pytania, których etap rozstrzygnięcia już nadszedł (Questions::stageNow),
                    reszta pod „Pokaż wszystkie”. Na telefonie duże przyciski Tak / Nie / Unieważnij pod treścią pytania.
                --}}
                @if ($md && $this->liveQuestions->isNotEmpty())
                    @php
                        $crowd = $this->liveCrowd;
                        $stages = $this->liveStages;
                        $stageNow = \App\Support\Questions::stageNow($md);
                        $nowIndex = $stageNow === null ? PHP_INT_MAX : \App\Support\Questions::stageIndex($stageNow);
                        $canSettle = auth()->user()->can(\App\Enums\Permission::SeasonEdit->value);
                        $allQuestions = $this->liveQuestions->flatten();
                        $later = $allQuestions->filter(fn ($q) => \App\Support\Questions::stageIndex($stages[$q->id] ?? null) > $nowIndex)->count();
                        $segBtn = 'min-h-11 rounded-xl border text-sm font-bold transition disabled:opacity-40 lg:min-h-8 lg:rounded-lg lg:text-xs';
                        $segOff = 'border-ui-line bg-ui-surface text-ui-ink hover:border-club/50';
                    @endphp
                    <div class="overflow-hidden rounded-2xl border border-ui-line bg-ui-surface shadow-sm max-lg:order-4 lg:col-span-2 lg:col-start-2 lg:row-start-2" x-bind:class="{{ $tabOnly('questions') }}"
                        x-data="{ all: false }">
                        <div class="flex items-center justify-between gap-2 px-4 pt-4">
                            <x-ui.heading size="sm">{{ __('Matchday questions') }}</x-ui.heading>
                            <span class="text-xs font-semibold tabular-nums text-ui-muted">{{ __(':settled of :total settled', ['settled' => $allQuestions->filter(fn ($q) => $q->voided || $q->correct !== null)->count(), 'total' => $allQuestions->count()]) }}</span>
                        </div>
                        @if ($stageNow !== null)
                            <div class="mx-4 mt-2 flex flex-wrap items-center gap-2 rounded-xl bg-ui-raised px-3 py-2 text-xs">
                                <x-ui.icon name="clock" variant="micro" class="text-ui-muted" />
                                <span class="min-w-0 flex-1">{{ __('Match stage: :stage', ['stage' => \App\Support\Questions::stageLabel($stageNow)]) }}@if ($later > 0) · {{ trans_choice(':count question settles later|:count questions settle later', $later, ['count' => $later]) }}@endif</span>
                                @if ($later > 0)
                                    <button type="button" x-on:click="all = !all" class="rounded-lg bg-ui-surface px-2.5 py-1.5 font-semibold"
                                        x-text="all ? @js(__('Only the ones to settle now')) : @js(__('Show all'))">{{ __('Show all') }}</button>
                                @endif
                            </div>
                        @endif
                        {{--
                            08.12.2026: bez rozwijania zestawów. To samo pytanie w kilku zestawach (Ekstraklasa, Puchar, Liga Legend…)
                            to jedna karta z jednym Tak / Nie / Unieważnij dla wszystkich (settleQuestions), więc mniej przewijania.
                        --}}
                        @php
                            // Rozstrzygnięte (Tak / Nie / Unieważnij we wszystkich zestawach) idą na sam koniec, pod nagłówek, żeby ich
                            // nie przewijać; przestawienie jest płynne (flipList), bez przeładowania strony.
                            $groupState = function ($group): string {
                                $states = $group->map(fn ($q) => $q->voided ? 'void' : ($q->correct === null ? '' : ($q->correct ? 'yes' : 'no')))->unique()->values();

                                return $states->count() === 1 ? (string) $states->first() : 'mixed';
                            };
                            $questionGroups = $allQuestions->groupBy(fn ($q) => mb_strtolower(trim((string) $q->text)))
                                // Nierozstrzygnięte według etapu rozstrzygnięcia (najpierw te z początku meczu, na końcu „po meczu”).
                                ->sortBy(fn ($group) => in_array($groupState($group), ['yes', 'no', 'void'], true)
                                    ? 1000
                                    : \App\Support\Questions::stageIndex($stages[$group->first()->id] ?? \App\Support\Questions::DEFAULT_STAGE));
                            $settledCount = $questionGroups->filter(fn ($group) => in_array($groupState($group), ['yes', 'no', 'void'], true))->count();
                            $settledShown = false;
                        @endphp
                        <div class="space-y-2 p-4 lg:grid lg:grid-cols-2 lg:items-start lg:gap-2 lg:space-y-0" x-data="flipList" x-on:click.capture="snap()">
                            @foreach ($questionGroups as $groupKey => $group)
                                @php
                                    $ids = $group->pluck('id')->all();
                                    $state = $groupState($group);
                                    $settled = in_array($state, ['yes', 'no', 'void'], true);
                                    $first = $group->first();
                                    $stage = $stages[$first->id] ?? \App\Support\Questions::DEFAULT_STAGE;
                                    $waits = \App\Support\Questions::stageIndex($stage) > $nowIndex && $state === '';
                                    $answers = $group->sum(fn ($q) => (int) ($crowd[$q->id]['answers'] ?? 0));
                                    $yesWeighted = $group->sum(fn ($q) => ($crowd[$q->id]['yes'] ?? 0) * (int) ($crowd[$q->id]['answers'] ?? 0));
                                    $yes = $answers > 0 ? (int) round($yesWeighted / $answers) : null;
                                    $idsJs = implode(',', $ids);
                                    $stateNote = match ($state) {
                                        '' => __('waiting'),
                                        'mixed' => __('Different answers in the sets: a tap sets all of them.'),
                                        default => __('Saved. Tap again to undo.'),
                                    };
                                @endphp
                                @if ($settled && !$settledShown)
                                    @php
                                        $settledShown = true;
                                    @endphp
                                    <p class="flex items-center gap-2 pt-2 text-[11px] font-bold uppercase tracking-wide text-ui-muted lg:col-span-2" wire:key="lqg-settled-head" data-flip="settled-head">
                                        <span class="h-px flex-1 bg-ui-line"></span>{{ __('Settled questions') }} ({{ $settledCount }})<span class="h-px flex-1 bg-ui-line"></span>
                                    </p>
                                @endif
                                <div @class(['space-y-2 rounded-xl p-3', 'bg-ui-raised/50' => $state === '' || $state === 'mixed', 'bg-good-soft' => $state === 'yes', 'bg-bad-soft' => $state === 'no', 'bg-ui-raised' => $state === 'void', 'opacity-80' => $settled])
                                    wire:key="lqg-{{ md5((string) $groupKey) }}" data-flip="{{ md5((string) $groupKey) }}" @if ($waits) x-show="all" x-cloak @endif>
                                    <p class="text-sm font-semibold leading-snug {{ $state === 'void' ? 'text-ui-muted line-through' : '' }}">{{ $first->text }}</p>
                                    <div class="flex flex-wrap gap-1">
                                        @foreach ($group as $q)
                                            <span class="rounded-md bg-ui-surface px-1.5 py-0.5 text-[11px] font-bold text-ui-muted">{{ \App\Support\Questions::setLabel($q->score_set) }} · {{ $q->position }}</span>
                                        @endforeach
                                    </div>
                                    <div class="grid grid-cols-3 gap-1.5">
                                        <button type="button" wire:click="settleQuestions([{{ $idsJs }}], '{{ $state === 'yes' ? '' : 'yes' }}')" @disabled(!$canSettle) aria-pressed="{{ $state === 'yes' ? 'true' : 'false' }}" class="{{ $segBtn }} {{ $state === 'yes' ? 'border-good bg-good text-white' : $segOff }}">{{ __('Yes') }}</button>
                                        <button type="button" wire:click="settleQuestions([{{ $idsJs }}], '{{ $state === 'no' ? '' : 'no' }}')" @disabled(!$canSettle) aria-pressed="{{ $state === 'no' ? 'true' : 'false' }}" class="{{ $segBtn }} {{ $state === 'no' ? 'border-bad bg-bad text-white' : $segOff }}">{{ __('No') }}</button>
                                        <button type="button" wire:click="settleQuestions([{{ $idsJs }}], '{{ $state === 'void' ? '' : 'void' }}')" @disabled(!$canSettle) aria-pressed="{{ $state === 'void' ? 'true' : 'false' }}" title="{{ __('Void the question') }}" class="{{ $segBtn }} {{ $state === 'void' ? 'border-zinc-500 bg-zinc-500 text-white' : $segOff }}">{{ __('Void') }}</button>
                                    </div>
                                    <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-[11px] text-ui-muted">
                                        <span class="inline-flex items-center gap-1 rounded-full bg-club/10 px-2 py-0.5 font-semibold text-club"><x-ui.icon name="clock" variant="micro" class="size-3" />{{ \App\Support\Questions::stageLabel($stage) }}</span>
                                        <span class="tabular-nums">{{ trans_choice(':count answer|:count answers', $answers, ['count' => $answers]) }}@if ($yes !== null) · {{ $yes }}% {{ __('YES') }}@endif</span>
                                        <span>{{ $stateNote }}</span>
                                    </div>
                                </div>
                            @endforeach
                            <x-ui.text class="pt-1 text-xs lg:col-span-2">{{ __('Settle a question as soon as the answer is certain; tapping the same button again undoes it. “Void” cancels the question for everyone. The same question in several sets is settled once for all of them.') }}</x-ui.text>
                        </div>
                    </div>
                @endif
            </div>

            {{-- 2/3: kadra w czterech kolumnach --}}
            <div class="space-y-3 max-lg:order-5 lg:col-span-2 lg:col-start-2 lg:row-start-2" x-bind:class="{{ $tabOnly('squad') }}">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="rounded-full px-3 py-1 text-sm font-bold tabular-nums {{ $starters->count() === $this::STARTERS ? 'bg-green-100 text-green-800 dark:bg-green-500/15 dark:text-green-300' : 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300' }}">
                        {{ __('Starting eleven') }}: {{ $starters->count() }}/{{ $this::STARTERS }}
                    </span>
                    <span class="rounded-full bg-ui-raised px-3 py-1 text-sm font-bold tabular-nums text-ui-ink">
                        {{ __('Bench') }}: {{ $subs->count() }}
                    </span>
                    <x-ui.text class="text-xs">{{ __('Click players in the coach\'s order: the first eleven start, the next ones sit on the bench.') }}</x-ui.text>
                    @if ($lineupEditable && $appearances->isEmpty() && ($previous = $this->previousMatch))
                        {{-- Skład z poprzedniego meczu: najczęściej trener zmienia 1–2 zawodników, resztę poprawiasz klikiem --}}
                        <x-ui.btn size="sm" variant="primary" icon="arrow-path" wire:click="copyPreviousLineup" class="max-lg:w-full">
                            {{ __('Line-up from the previous match') }} ({{ $previous->opponent }})
                        </x-ui.btn>
                    @endif
                </div>

                <div class="grid grid-cols-2 gap-3 2xl:grid-cols-4">
                    @foreach ($this->columns as $positionValue => $columnPlayers)
                        @php
                            $position = \App\Enums\PlayerPosition::from($positionValue);
                        @endphp
                        <div class="overflow-hidden rounded-xl border border-ui-line bg-ui-surface" wire:key="col-{{ $positionValue }}">
                            <div class="flex items-center justify-between border-b border-ui-line bg-zinc-50 px-3 py-1.5 text-xs font-bold uppercase tracking-wide text-ui-muted dark:bg-white/5 ">
                                <span>{{ $position->label() }}</span>
                                <span class="tabular-nums">{{ $appearances->filter(fn ($a) => ($players[$a->lech_player_id] ?? null)?->position === $position)->count() }}</span>
                            </div>
                            <ul>
                                @foreach ($columnPlayers as $player)
                                    @php
                                        $a = $appearances->get($player->id);
                                    @endphp
                                    <li wire:key="pick-{{ $player->id }}">
                                        {{-- Wybrany: jasne tło i znacznik XI (jedenastka) albo Ł (ławka) --}}
                                        <button type="button" wire:click="togglePlayer({{ $player->id }})" @disabled(!$lineupEditable)
                                            class="{{ $a ? 'border-lech-600 bg-lech-50 font-semibold text-lech-900 dark:bg-lech-500/10 dark:text-lech-100' : 'border-transparent text-ui-ink hover:bg-ui-raised' }} flex w-full items-center gap-2 border-l-4 px-2 py-2.5 text-left text-sm transition disabled:cursor-default lg:py-1.5">
                                            <span class="w-5 shrink-0 text-right text-xs tabular-nums text-zinc-400">{{ $player->number }}</span>
                                            <span class="min-w-0 flex-1 truncate">{{ $player->name }}</span>
                                            @if ($a)
                                                <span class="{{ $a->started ? 'bg-club text-club-ink' : 'bg-zinc-300 text-zinc-800 dark:bg-zinc-600 dark:text-white' }} w-6 shrink-0 rounded text-center text-[10px] font-bold leading-4">{{ $a->started ? __('XI') : __('Sub') }}</span>
                                            @else
                                                <span class="w-8 shrink-0 text-right text-[11px] tabular-nums text-zinc-400" title="{{ __('Experience') }}">{{ \App\Support\ClubStats::experience($totals[$player->id] ?? 0) }}</span>
                                            @endif
                                        </button>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endforeach
                </div>
            </div>

        {{-- Zakładka Zdarzenia bez składu: najpierw skład --}}
        @if ($appearances->isEmpty())
            <div class="max-lg:order-6 lg:col-span-2 lg:col-start-2 lg:row-start-3 lg:mt-4" x-bind:class="{{ $tabOnly('events') }}">
                <x-ui.callout icon="information-circle" :heading="__('Set the line-up first: events are added for players of the match.')">
                    <x-slot name="actions"><x-ui.btn size="sm" x-on:click="tab = 'squad'">{{ __('Squad') }}</x-ui.btn></x-slot>
                </x-ui.callout>
            </div>
        @endif

        {{-- Pod spodem: 1/4 protokół meczu, 3/4 tabela zbiorcza liczona z protokołu --}}
        @if ($appearances->isNotEmpty())
            @php
                $type = $this->eventType;
                $needsSlot = $type === \App\Support\MatchReport::EVENT_SUB || ($type === \App\Support\MatchReport::EVENT_CARD && $this->eventCard !== 'yellow');
                $mainGroup = match ($type) {
                    \App\Support\MatchReport::EVENT_SUB => 'pitch',
                    \App\Support\MatchReport::EVENT_CARD => 'squad',
                    default => 'played',
                };
                $mainLabel = match ($type) {
                    \App\Support\MatchReport::EVENT_GOAL => __('Scorer'),
                    \App\Support\MatchReport::EVENT_SUB => __('Coming off'),
                    default => __('Footballer'),
                };
                $otherGroup = match ($type) {
                    \App\Support\MatchReport::EVENT_GOAL => 'played',
                    \App\Support\MatchReport::EVENT_SUB => 'bench',
                    default => null,
                };
                $otherLabel = $type === \App\Support\MatchReport::EVENT_GOAL ? __('Assist (optional)') : __('Coming on (optional)');
                $typeLabels = [
                    \App\Support\MatchReport::EVENT_GOAL => __('Goal'),
                    \App\Support\MatchReport::EVENT_CARD => __('Card'),
                    \App\Support\MatchReport::EVENT_SUB => __('Substitution'),
                    \App\Support\MatchReport::EVENT_OWN_GOAL => __('Own goal'),
                ];
                $cardLabels = ['yellow' => __('Yellow card'), 'second_yellow' => __('Second yellow card'), 'red' => __('Red card')];
                $chipOn = 'border-lech-700 bg-club text-club-ink';
                $chipOff = 'border-zinc-300 bg-ui-surface text-ui-ink hover:border-lech-400 dark:border-zinc-600 ';
                // Telefon: duże pola do kliknięcia kciukiem, komputer: zwarte jak dotąd.
                $chip = 'min-h-10 rounded-lg border px-2.5 py-1.5 text-sm font-semibold transition active:scale-95 lg:min-h-0 lg:rounded-md lg:px-1.5 lg:py-0.5 lg:text-xs';
                $stepLabel = 'text-[11px] font-bold uppercase tracking-wide text-ui-muted';
                $th = 'px-2 py-2 text-center font-semibold';
            @endphp
            <div class="space-y-3 max-lg:order-6 lg:col-span-2 lg:col-start-2 lg:row-start-3 lg:mt-4">
                {{-- Zakładka Zdarzenia: protokół (na komputerze formularz obok listy) --}}
                <div class="overflow-hidden rounded-xl border border-ui-line bg-ui-surface max-lg:overflow-visible" x-bind:class="{{ $tabOnly('events') }}">
                    <div class="lech-bar px-3 py-2 text-xs font-bold uppercase tracking-wide">{{ __('Match protocol') }}</div>
                    <div class="lg:grid lg:grid-cols-2 lg:items-start">

                    @if ($editable)
                        <div class="space-y-3 border-b border-ui-line p-3 lg:border-b-0 lg:border-r">
                            <div class="grid grid-cols-2 gap-1">
                                @foreach ($typeLabels as $typeKey => $typeLabel)
                                    <button type="button" wire:click="setEventType('{{ $typeKey }}')"
                                        class="{{ $type === $typeKey ? $chipOn : $chipOff }} flex min-h-12 items-center justify-center gap-1.5 rounded-lg border px-2 py-1.5 text-sm font-bold transition lg:min-h-0 lg:text-xs">
                                        @if ($typeKey === \App\Support\MatchReport::EVENT_GOAL)
                                            <x-ball />
                                        @elseif ($typeKey === \App\Support\MatchReport::EVENT_OWN_GOAL)
                                            <x-ball own />
                                        @elseif ($typeKey === \App\Support\MatchReport::EVENT_CARD)
                                            <span class="inline-block h-3.5 w-2.5 rounded-[2px] bg-yellow-400"></span>
                                        @else
                                            <x-ui.icon name="arrows-right-left" variant="micro" />
                                        @endif
                                        {{ $typeLabel }}
                                    </button>
                                @endforeach
                            </div>

                            @if ($type === \App\Support\MatchReport::EVENT_CARD)
                                <div class="flex flex-wrap gap-1">
                                    @foreach ($cardLabels as $cardKey => $cardLabel)
                                        <button type="button" wire:click="$set('eventCard', '{{ $cardKey }}')" class="{{ $chip }} {{ $this->eventCard === $cardKey ? $chipOn : $chipOff }}">{{ $cardLabel }}</button>
                                    @endforeach
                                </div>
                            @endif

                            @php
                                // Gol w serii karnych (gdy zaznaczone są karne): bez asysty, w protokole z dopiskiem „k.”.
                                $shootoutGoal = $type === \App\Support\MatchReport::EVENT_GOAL && $match?->penalties && $this->eventShootout;
                                if ($shootoutGoal) {
                                    $otherGroup = null;
                                }
                            @endphp
                            @if ($type === \App\Support\MatchReport::EVENT_GOAL && $match?->penalties)
                                <div class="flex flex-wrap gap-1">
                                    <button type="button" wire:click="$set('eventShootout', false)" class="{{ $chip }} {{ ! $this->eventShootout ? $chipOn : $chipOff }}">{{ __('In the match') }}</button>
                                    <button type="button" wire:click="$set('eventShootout', true)" class="{{ $chip }} {{ $this->eventShootout ? $chipOn : $chipOff }}">{{ __('Penalty shootout') }}</button>
                                </div>
                            @endif
                            @foreach (array_filter([['eventPlayer', $mainGroup, $mainLabel, $this->eventPlayer], $otherGroup ? ['eventOther', $otherGroup, $otherLabel, $this->eventOther] : null]) as [$field, $group, $groupLabel, $chosen])
                                <div class="space-y-1">
                                    <div class="{{ $stepLabel }}">{{ $groupLabel }}</div>
                                    @php
                                        $choices = $this->eventChoices($group);
                                    @endphp
                                    @if ($choices === [])
                                        <x-ui.text class="text-xs">{{ __('Nobody to choose.') }}</x-ui.text>
                                    @endif
                                    <div class="flex flex-wrap gap-1">
                                        @foreach ($choices as $choiceId)
                                            @php
                                                $choice = $players[$choiceId] ?? null;
                                            @endphp
                                            @if ($choice)
                                                <button type="button" wire:click="$set('{{ $field }}', {{ $chosen === $choiceId ? 'null' : $choiceId }})" title="{{ $choice->name }}"
                                                    class="{{ $chip }} {{ $chosen === $choiceId ? $chipOn : $chipOff }}">
                                                    <span class="opacity-60">{{ $choice->number }}</span> {{ \App\Support\MatchSheet::surname($choice->name) }}
                                                </button>
                                            @endif
                                        @endforeach
                                    </div>
                                </div>
                            @endforeach

                            @if ($needsSlot)
                                <div class="space-y-1">
                                    <div class="{{ $stepLabel }}">{{ __('When') }}</div>
                                    {{-- Regulaminowy czas w pierwszym rzędzie, dogrywka (rzadko) niżej --}}
                                    @foreach ([[1, \App\Support\MatchReport::END_REGULAR], [\App\Support\MatchReport::END_REGULAR + 1, $end]] as [$from, $to])
                                        @continue($from > $to)
                                        <div class="flex flex-wrap gap-1">
                                            @foreach (\App\Support\MatchReport::OFF_LABELS as $slot => $slotLabel)
                                                @continue($slot < $from || $slot > $to)
                                                <button type="button" wire:click="$set('eventSlot', {{ $slot }})" title="{{ \App\Support\MatchReport::phase($slot, long: true) }}"
                                                    class="{{ $chip }} px-2 {{ $this->eventSlot === $slot ? $chipOn : $chipOff }}"><x-match-clock :to="$slot" /></button>
                                            @endforeach
                                        </div>
                                    @endforeach
                                    @include('partials.match-clock-legend')
                                </div>
                            @endif

                            {{-- Telefon: przycisk przyklejony do dołu ekranu, zawsze pod kciukiem --}}
                            <div class="max-lg:sticky max-lg:bottom-2 max-lg:z-20 max-lg:-mx-1 max-lg:rounded-2xl max-lg:bg-ui-surface/95 max-lg:p-1 max-lg:shadow-lg">
                                <x-ui.btn class="w-full max-lg:h-12 max-lg:text-base" size="sm" variant="primary" icon="plus" wire:click="addEvent" :disabled="$this->eventPlayer === null || ($needsSlot && $this->eventSlot === null)">
                                    {{ __('Add to the protocol') }}@if ($this->eventPlayer && isset($players[$this->eventPlayer])): {{ $players[$this->eventPlayer]->number }} {{ \App\Support\MatchSheet::surname($players[$this->eventPlayer]->name) }}@endif
                                </x-ui.btn>
                            </div>
                        </div>
                    @endif

                    <div class="px-3 py-2">
                        @if ($this->events->isEmpty())
                            <x-ui.text class="py-2 text-xs">{{ __('No events yet. The starting eleven plays the whole match, the bench does not come on.') }}</x-ui.text>
                        @else
                            @include('partials.match-protocol', ['events' => $this->events, 'deletable' => $editable])
                        @endif
                    </div>
                    </div>
                </div>

                {{-- Zakładka Skład: tabela zbiorcza pod wyborem kadry (tylko odczyt, liczona z protokołu) --}}
                <div x-bind:class="{{ $tabOnly('squad') }}">
                    <div class="overflow-x-auto rounded-xl border border-ui-line bg-ui-surface">
                        <table class="w-full min-w-[46rem] text-sm">
                            <thead class="lech-bar text-xs uppercase tracking-wide">
                                <tr>
                                    <th class="{{ $th }} w-8">#</th>
                                    <th class="px-2 py-2 text-left font-semibold">{{ __('Player') }}</th>
                                    <th class="{{ $th }}">{{ __('Playing time') }}</th>
                                    <th class="{{ $th }}">{{ __('Goals') }}</th>
                                    <th class="{{ $th }}">{{ __('Assists') }}</th>
                                    <th class="{{ $th }}" title="{{ __('Own goals') }}">{{ __('OG') }}</th>
                                    <th class="{{ $th }}">{{ __('Cards') }}</th>
                                    <th class="{{ $th }}" title="{{ __('Clean sheet') }}">{{ __('CS') }}</th>
                                    <th class="{{ $th }}" title="{{ __('Playing time in halves') }}">{{ __('Time') }}</th>
                                    <th class="{{ $th }}" title="{{ __('Rest after the match') }}">{{ __('Rest') }}</th>
                                    <th class="{{ $th }}">{{ __('Exp.') }}</th>
                                    <th class="w-8"></th>
                                </tr>
                            </thead>
                            @foreach ([[__('Starting eleven'), $starters], [__('Bench'), $subs]] as [$groupTitle, $group])
                                @if ($group->isNotEmpty())
                                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                                        <tr class="bg-zinc-50 dark:bg-white/5">
                                            <td colspan="12" class="px-3 py-1 text-xs font-bold uppercase tracking-wide text-ui-muted">{{ $groupTitle }} ({{ $group->count() }})</td>
                                        </tr>
                                        @foreach ($group as $a)
                                            @php
                                                $player = $players[$a->lech_player_id] ?? null;
                                                $on = $a->started ? 0 : $a->on_slot;
                                                $span = \App\Support\MatchReport::spanLabel($on, $a->off_slot);
                                            @endphp
                                            @if ($player)
                                                <tr wire:key="row-{{ $a->id }}" class="{{ $span === null ? 'text-zinc-400' : '' }}">
                                                    <td class="px-2 py-1.5 text-right text-xs tabular-nums text-zinc-400">{{ $player->number }}</td>
                                                    <td class="px-2 py-1.5">
                                                        <div class="flex items-center gap-1.5 whitespace-nowrap">
                                                            <span class="w-4 text-[10px] font-semibold uppercase text-zinc-400">{{ $player->position->short() }}</span>
                                                            <span class="font-medium">{{ $player->name }}</span>
                                                            @if ($lineupEditable)
                                                                <button type="button" wire:click="toggleRole({{ $a->lech_player_id }})" class="rounded px-1 text-[11px] font-semibold text-club hover:bg-lech-50 "
                                                                    title="{{ $a->started ? __('To the bench') : __('To the eleven') }}">{{ $a->started ? '↓' . __('Sub') : '↑' . __('XI') }}</button>
                                                            @endif
                                                        </div>
                                                    </td>
                                                    <td class="px-2 py-1.5 text-center"><x-match-clock :from="$on ?? -1" :to="$a->off_slot" :title="$span ?? __('did not come on')" /></td>
                                                    @foreach (['goals', 'assists', 'own_goals'] as $field)
                                                        <td class="px-2 py-1.5 text-center tabular-nums">
                                                            @if ($a->{$field} > 0)
                                                                <span class="{{ $field === 'own_goals' ? 'bg-red-600' : 'bg-club text-club-ink' }} inline-flex size-6 items-center justify-center rounded-full text-xs font-bold ">{{ $a->{$field} }}</span>
                                                            @endif
                                                        </td>
                                                    @endforeach
                                                    <td class="px-2 py-1.5">
                                                        <div class="flex items-center justify-center gap-1">
                                                            @if ($a->yellow === 2)
                                                                <span class="relative inline-block h-3.5 w-3.5" title="{{ __('Two yellow cards') }}"><span class="absolute left-0 top-0 h-3.5 w-2.5 rounded-[2px] bg-yellow-400"></span><span class="absolute left-1 top-0 h-3.5 w-2.5 rounded-[2px] bg-red-500 ring-1 ring-white dark:ring-zinc-900"></span></span>
                                                            @elseif ($a->yellow === 1)
                                                                <span class="inline-block h-3.5 w-2.5 rounded-[2px] bg-yellow-400" title="{{ __('Yellow card') }}"></span>
                                                            @endif
                                                            @if ($a->red)
                                                                <span class="inline-block h-3.5 w-2.5 rounded-[2px] bg-red-500" title="{{ __('Red card') }}"></span>
                                                            @endif
                                                            {{-- Punkty za kartki (AwardRace::cardPoints): żółta 1, dwie żółte 3, czerwona 7 --}}
                                                            @php
                                                                $cardPts = \App\Support\AwardRace::cardPoints((int) $a->yellow, (bool) $a->red);
                                                            @endphp
                                                            @if ($cardPts > 0)
                                                                @include('partials.card-points', ['info' => ['points' => $cardPts, 'void' => false]])
                                                            @endif
                                                        </div>
                                                    </td>
                                                    <td class="px-2 py-1.5 text-center text-xs font-bold">
                                                        @if ($a->clean_sheet !== null)
                                                            <span class="{{ $a->clean_sheet ? 'text-green-600' : 'text-zinc-400' }}">{{ $a->clean_sheet ? 1 : 0 }}</span>
                                                        @endif
                                                    </td>
                                                    <td class="px-2 py-1.5 text-center tabular-nums">{{ $fmt($a->play_time) }}</td>
                                                    <td class="px-2 py-1.5 text-center">
                                                        @if ($a->rest_hours)
                                                            <span class="{{ \App\Support\Squad::lockColor($a->rest_hours) }} inline-block rounded px-1 text-[11px] font-bold tabular-nums">{{ $a->rest_hours }} h</span>
                                                        @endif
                                                    </td>
                                                    <td class="px-2 py-1.5 text-center font-bold tabular-nums text-club">{{ \App\Support\ClubStats::experience($a->experience) }}</td>
                                                    <td class="px-1 py-1.5 text-center">
                                                        @if ($lineupEditable)
                                                            <x-ui.btn size="xs" variant="ghost" icon="x-mark" wire:click="togglePlayer({{ $a->lech_player_id }})" :aria-label="__('Remove')" />
                                                        @endif
                                                    </td>
                                                </tr>
                                            @endif
                                        @endforeach
                                    </tbody>
                                @endif
                            @endforeach
                        </table>
                    </div>

                    <x-ui.text class="mt-2 text-xs">
                        {{ __('The table is calculated from the protocol. Experience: starting eleven 1, bench 0.5 (also without coming on), a whole half 1 and part of a half 0.5, a clean sheet (goalkeeper, defender who played, Lech conceded nothing) 1, each goal (also in a penalty shootout) and assist 1. Points are set in the line-up settings.') }}
                    </x-ui.text>
                </div>
            </div>
        @endif
        </div>
        </div>
    @endif
</div>
