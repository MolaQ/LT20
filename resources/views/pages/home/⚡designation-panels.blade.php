<?php

use App\Enums\CompetitionType;
use App\Models\CompetitionEntry;
use App\Models\Matchday;
use App\Models\SeasonTeam;
use App\Support\Friendlies;
use App\Support\MatchSheet;
use App\Support\PlayerCompetitions;
use App\Support\Squad;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Desygnowanie zawodników na /tips (zakładka Typowanie). Części tego samego komponentu (`part`), zsynchronizowane zdarzeniami.
 * Układ 2.4.125 (23.12.2026): zakładki rozgrywek, karta rozgrywek ze składem obok pytań, pod nią lista wolnych zawodników.
 *  - 'assist': asystent typowania i paski „Przywróć” po cofnięciu powołań albo odpowiedzi (nad zakładkami rozgrywek),
 *  - 'squad': skład wybranych rozgrywek w karcie rozgrywek (stałe miejsca jak na stronie głównej, bateria kondycji),
 *    zegary czasu gry: przytrzymanie pokazuje kondycję składu na gwizdek następnego meczu,
 *  - 'select': dostępni zawodnicy (tylko jeszcze niewystawieni), klik przenosi zawodnika do składu wybranych rozgrywek,
 *  - 'cards' (pod spodem): po rozliczeniu karty typów z protokołami meczów (Support\MatchSheet) z legendą,
 *    niżej odpoczywający (kolor według godzin do końca odpoczynku).
 * Klik w zawodnika: dodaje do wybranego typu, przenosi z innego typu albo zdejmuje (zapis od razu). Zasady: Support\Squad.
 */
new class extends Component {
    #[Locked]
    public int $matchdayId = 0;

    /** Część: 'assist', 'squad', 'select' (wybór zawodników) albo 'cards' (protokoły, odpoczywający). */
    #[Locked]
    public string $part = 'select';

    /** Czy część 'select' pokazuje własny wybór rozgrywek (na /tips wybór rozgrywek jest nad składem i pytaniami). */
    #[Locked]
    public bool $chooser = true;

    /** Typ rozgrywek, do którego dodajemy kliknięciem (wartość CompetitionType). */
    public string $active = '';

    /**
     * Ostatnio cofnięte powołania (typ rozgrywek => id zawodników): pasek „Przywróć” do następnej zmiany składu.
     *
     * @var array<string, array<int, int>>
     */
    public array $recalled = [];

    /**
     * Ostatnio cofnięte odpowiedzi na pytania (id pytania => odpowiedź i strona): pasek „Przywróć” (22.12.2026).
     *
     * @var array<int, array{answer: bool, side: ?string}>
     */
    public array $recalledAnswers = [];

    /** Ostatnio dodany zawodnik (część 'squad'): jego miejsce w składzie wskakuje z błyskiem. */
    public ?int $justAdded = null;

    /** Zawodnik właśnie zdjęty ze składu (2.4.128): jego kafelek wraca na listę wolnych z błyskiem, tylko w tej odpowiedzi. */
    public ?int $justRemoved = null;

    public function mount(): void
    {
        // Rozgrywki podane przez stronę (np. wybrane na /tips) albo pierwsze z rozgrywek gracza.
        if (!in_array(CompetitionType::tryFrom($this->active), $this->sets, true)) {
            $this->active = ($this->sets[0] ?? null)?->value ?? '';
        }
    }

    #[Computed]
    public function matchday(): ?Matchday
    {
        return Matchday::find($this->matchdayId);
    }

    #[Computed]
    public function isOpen(): bool
    {
        return (bool) $this->matchday?->isOpenForTips() && $this->matchday->isReady();
    }

    /** @return array<int, CompetitionType> */
    #[Computed]
    public function sets(): array
    {
        $md = $this->matchday;

        return $md && auth()->id() ? PlayerCompetitions::types(auth()->id(), $md->season_id, $md->number) : [];
    }

    /** Kadra do wyboru według doświadczenia zawodnika w klubie gracza (remis: pozycja i numer). */
    #[Computed]
    public function squad()
    {
        $experience = Squad::clubExperience(auth()->id(), null);
        // Forma (18.12.2026): doświadczenie w klubie gracza z ostatnich 10 kolejek (automaty liczą formę w Lechu).
        $form = Squad::clubForm(auth()->id(), null);

        return Squad::available()->sortByDesc(fn ($p) => $experience[$p->id] ?? 0)->values()
            ->each(fn ($p) => $p->setAttribute('club_experience', $experience[$p->id] ?? 0.0)->setAttribute('club_form', $form[$p->id] ?? 0.0));
    }

    /** Zawodnicy Lecha chwilowo niedostępni (wyszarzeni pod wyborem, z powodem i datą powrotu). */
    #[Computed]
    public function away()
    {
        return Squad::unavailable();
    }

    /** Protokoły meczów rozliczonej kolejki: typ rozgrywek => mecze. */
    #[Computed]
    public function sheets(): array
    {
        $user = auth()->user();

        return $user && $this->matchday && $this->part === 'cards' ? MatchSheet::forUser($user, $this->matchday) : [];
    }

    /** @return array<string, array<int, int>> typ rozgrywek => id zawodników */
    #[Computed]
    public function picks(): array
    {
        return $this->matchday ? Squad::picks(auth()->id(), null, $this->matchday) : [];
    }

    /** @return array<int, int> id zawodnika => wolny od (timestamp) */
    #[Computed]
    public function locks(): array
    {
        return $this->matchday ? Squad::locks(auth()->id(), null, $this->matchday) : [];
    }

    /** @return array<int, true> zmęczeni: w regeneracji, ale koniec blisko, więc można ich wystawić (regeneracja po meczu dłuższa) */
    #[Computed]
    public function tired(): array
    {
        $matchday = $this->matchday;

        return $matchday ? array_map(fn () => true, array_filter($this->locks, fn (int $freeAt) => Squad::isTired($freeAt, $matchday))) : [];
    }

    /**
     * Barwy kart (klucz CompetitionColors): liga gracza, Puchar Polski, jego puchar europejski, Liga Legend.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function setColors(): array
    {
        $colors = $this->matchday ? PlayerCompetitions::colors(auth()->id(), $this->matchday->season_id) : PlayerCompetitions::colors(0, 0);
        // Sparing gra w wolnym typie rozgrywek: jego karta ma własne, stonowane barwy.
        // Także pewne miejsca w puli sparingów, które czekają na rywala (Friendlies::reservedInRound).
        foreach ($this->matchday ? Friendlies::friendlySetsInRound(auth()->id(), $this->matchday->season_id, $this->matchday->number) : [] as $set) {
            $colors[$set] = Friendlies::COLORS;
        }

        return $colors;
    }

    /**
     * Nazwy rozgrywek gracza w kartach typów (np. „Ekstraklasa”, „Liga Mistrzów”); bez wpisu zostaje nazwa typu.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function setNames(): array
    {
        $names = [];
        $teamId = $this->matchday ? SeasonTeam::where('season_id', $this->matchday->season_id)->where('user_id', auth()->id())->value('id') : null;

        if ($teamId) {
            foreach (CompetitionEntry::with('competition')->where('season_team_id', $teamId)->get() as $entry) {
                if ($entry->competition) {
                    $names[$entry->competition->type->scoreSet()->value] = $entry->competition->name ?: $entry->competition->type->label();
                }
            }
        }

        // Pewne miejsce w puli bez rywala: „Sparing · rywal wkrótce”.
        foreach ($this->matchday ? Friendlies::reservedInRound(auth()->id(), $this->matchday->season_id, $this->matchday->number) : [] as $set) {
            $names[$set] = Friendlies::waitingLabel();
        }

        // Sparing: karta nazywa się od rywala („Sparing z FC Arka”).
        foreach ($this->matchday ? Friendlies::acceptedIn(auth()->id(), $this->matchday) : [] as $set => $friendly) {
            $names[$set] = Friendlies::label($friendly, auth()->id());
        }

        return $names;
    }

    /** Wybór typu rozgrywek (kafelek albo karta), wspólny dla obu części. */
    #[On('designation-active')]
    public function selectSet(string $set): void
    {
        if (CompetitionType::tryFrom($set) && in_array(CompetitionType::from($set), $this->sets, true) && $this->active !== $set) {
            $this->active = $set;
            $this->dispatch('designation-active', set: $set);
        }
    }

    /**
     * Oznaczenie „właśnie dodany” działa tylko w odpowiedzi, w której zawodnik trafił do składu (2.4.127). Bez tego
     * zostawało w stanie komponentu i przy powrocie na zakładkę miejsce wskakiwało z błyskiem jeszcze raz.
     * dehydrate() biegnie po wyrenderowaniu, więc ten widok jeszcze klasę dostaje, a następny już nie.
     */
    public function dehydrate(): void
    {
        $this->justAdded = null;
        $this->justRemoved = null;
    }

    /** Skład zmieniony w innej części; $added: dodany zawodnik (miejsce w składzie wskakuje z błyskiem). */
    #[On('designation-changed')]
    public function refreshPicks(?int $added = null, ?int $removed = null): void
    {
        $this->justAdded = $added;
        $this->justRemoved = $removed;
        unset($this->picks, $this->squad);
    }

    /**
     * Zegary czasu gry przy składzie (23.12.2026): krok odpoczynku (rest_hours_{n}) => opis. Zwykły mecz: mniej niż
     * połowa, połowa, półtorej połowy, cały mecz; mecz, w którym może być dogrywka: połowa, cały mecz, mecz
     * i połowa dogrywki, mecz z całą dogrywką. Ikona to zegar czasu gry z protokołu (x-match-clock :to = krok).
     * Prognozę liczy Support\Squad (wątek kondycji); bez niej zegarów nie ma.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function clocks(): array
    {
        if (!$this->matchday) {
            return [];
        }

        $extra = Squad::extraTimePossible($this->matchday);

        return $extra
            ? [2 => __('half of the match'), 4 => __('the whole match'), 6 => __('the match and half of extra time'), 8 => __('the match with the whole extra time')]
            : [1 => __('less than half of the match'), 2 => __('half of the match'), 3 => __('one and a half halves'), 4 => __('the whole match')];
    }

    /** Chwila, na którą zegary pokazują kondycję: gwizdek następnej kolejki (albo 3 dni po gwizdku tej). */
    #[Computed]
    public function forecastAt(): ?int
    {
        return $this->clocks !== [] ? Squad::forecastAt($this->matchday)['at'] : null;
    }

    /**
     * Asystent typowania (18.12.2026): zapisuje ustawienia i jednym kliknięciem zajmuje wolne miejsca w składach
     * oraz odpowiada na pytania według ustawień (Support\PlayerAssist::fillAll).
     *
     * @param  array<string, mixed>  $prefs
     */
    public function assistFill(array $prefs): void
    {
        $user = auth()->user();
        if (!$user || !$this->matchday || !$this->isOpen) {
            return;
        }

        $this->recalled = [];
        $this->recalledAnswers = [];
        $prefs = \App\Support\PlayerAssist::savePrefs($user, $prefs);
        $done = \App\Support\PlayerAssist::fillAll($user, $this->matchday, $prefs);

        unset($this->picks, $this->squad);
        $this->dispatch('designation-changed');

        $parts = [];
        if ($done['players'] > 0) {
            $parts[] = trans_choice('Added :count player.|Added :count players.', $done['players'], ['count' => $done['players']]);
        }
        if ($done['answers'] > 0) {
            $parts[] = trans_choice('Answered :count question like before.|Answered :count questions like before.', $done['answers'], ['count' => $done['answers']]);
        }
        if ($done['sides'] > 0) {
            $parts[] = __('Sides drawn at random. You can still change them.');
        }

        $this->dispatch('ui-toast', variant: $parts !== [] ? 'success' : 'warning', text: $parts !== [] ? implode(' ', $parts) : __('Nothing to fill in: line-ups are full and the questions are answered.'));
    }

    /** Klik w zawodnika: do wybranego typu rozgrywek (albo podanego, np. zdjęcie z karty typu). */
    public function toggle(int $playerId, string $set = ''): void
    {
        $type = CompetitionType::tryFrom($set !== '' ? $set : $this->active);
        $user = auth()->user();

        if (!$type || !$user || !$this->matchday) {
            return;
        }

        $result = null;
        try {
            $result = Squad::toggle($user, $this->matchday, $type, $playerId);
            $this->recalled = [];
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', variant: 'danger', text: $e->getMessage());
        }

        unset($this->picks);
        $this->justAdded = $result === 'removed' ? null : ($result ? $playerId : null);
        $this->justRemoved = $result === 'removed' ? $playerId : null;
        $this->dispatch('designation-changed', added: $this->justAdded, removed: $this->justRemoved);
    }

    /**
     * Cofnięcie powołań (21.12.2026): 'active' zdejmuje bieżący skład (rozgrywki, do których dodajemy), 'all' wszystkie składy.
     * Pytania zostają bez zmian. Zdjętych można przywrócić (restoreRecalled), dopóki skład się nie zmieni.
     */
    public function recall(string $scope = 'active'): void
    {
        $user = auth()->user();
        $type = $scope === 'all' ? null : CompetitionType::tryFrom($this->active);

        if (!$user || !$this->matchday || ($scope !== 'all' && !$type)) {
            return;
        }

        try {
            $removed = Squad::recall($user, $this->matchday, $type);
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', variant: 'danger', text: $e->getMessage());

            return;
        }

        $this->recalled = $removed;
        unset($this->picks, $this->squad);
        $this->dispatch('designation-changed');

        if ($removed === []) {
            $this->dispatch('ui-toast', variant: 'warning', text: __('Nobody to recall: the line-up is empty.'));
        }
    }

    /**
     * Cofnięcie odpowiedzi (22.12.2026, przycisk „Pytania”): 'active' kasuje odpowiedzi w bieżących rozgrywkach, 'all' wszystkie.
     * Składy zostają bez zmian. Skasowane można przywrócić (restoreAnswers), dopóki gracz nie użyje asystenta.
     */
    public function recallAnswers(string $scope = 'active'): void
    {
        $user = auth()->user();
        $set = $scope === 'all' ? null : (CompetitionType::tryFrom($this->active)?->value);

        if (!$user || !$this->matchday || ($scope !== 'all' && !$set)) {
            return;
        }

        try {
            $removed = \App\Support\Questions::recallAnswers($user, $this->matchday, $set);
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', variant: 'danger', text: $e->getMessage());

            return;
        }

        $this->recalledAnswers = $removed;
        unset($this->answerCounts);
        // Strona typowania odświeża odpowiedzi po tym zdarzeniu (tips: refreshSetStatus).
        $this->dispatch('designation-changed');

        if ($removed === []) {
            $this->dispatch('ui-toast', variant: 'warning', text: __('No answers to undo.'));
        }
    }

    /** Przywraca ostatnio cofnięte odpowiedzi (pasek „Przywróć”). */
    public function restoreAnswers(): void
    {
        $user = auth()->user();
        if (!$user || !$this->matchday || $this->recalledAnswers === []) {
            return;
        }

        $all = count($this->recalledAnswers);
        $back = \App\Support\Questions::restoreAnswers($user, $this->matchday, $this->recalledAnswers);
        $this->recalledAnswers = [];

        unset($this->answerCounts);
        $this->dispatch('designation-changed');

        $this->dispatch('ui-toast', variant: $back === $all ? 'success' : 'warning', text: $back === $all
            ? trans_choice('Restored :count answer.|Restored :count answers.', $back, ['count' => $back])
            : __('Restored :back of :all answers.', ['back' => $back, 'all' => $all]));
    }

    /** Odpowiedzi zmienione na stronie typowania: menu „Pytania” liczy je od nowa (tylko część z asystentem). */
    #[On('answers-changed')]
    public function refreshAnswers(): void
    {
        if ($this->part !== 'assist') {
            $this->skipRender();

            return;
        }

        unset($this->answerCounts);
    }

    /**
     * Odpowiedzi gracza na pytania kolejki: typ rozgrywek => liczba (menu przycisku „Pytania”).
     *
     * @return array<string, int>
     */
    #[Computed]
    public function answerCounts(): array
    {
        return $this->matchday && auth()->id()
            ? \App\Support\Questions::answers(auth()->id(), $this->matchday)->map(fn ($answers) => $answers->count())->all()
            : [];
    }

    /** Przywraca ostatnio cofnięte powołania (pasek „Przywróć”). */
    public function restoreRecalled(): void
    {
        $user = auth()->user();
        if (!$user || !$this->matchday || $this->recalled === []) {
            return;
        }

        $all = array_sum(array_map('count', $this->recalled));
        $back = Squad::restore($user, $this->matchday, $this->recalled);
        $this->recalled = [];

        unset($this->picks, $this->squad);
        $this->dispatch('designation-changed');

        $this->dispatch('ui-toast', variant: $back === $all ? 'success' : 'warning', text: $back === $all
            ? trans_choice('Restored :count player.|Restored :count players.', $back, ['count' => $back])
            : __('Restored :back of :all players. The rest can not be fielded any more.', ['back' => $back, 'all' => $all]));
    }
}; ?>

<div @class(['flex h-full flex-col lg:row-span-3 lg:grid lg:grid-rows-subgrid' => $part === 'squad'])>
    @if ($this->matchday && count($this->sets) > 0)
        @php
            $max = \App\Support\Designation::value('max_players');
            $picks = $this->picks;
            $locks = $this->locks;
            $tired = $this->tired;
            $tiredTitle = __('Not fully charged at the kickoff: he can play, but after this match he charges longer.');
            $squad = $this->squad;
            // Bateria kondycji każdego zawodnika: stan teraz, barwa według stanu w chwili gwizdka.
            $charging = \App\Support\Squad::charging(auth()->id(), null, $this->matchday);
            // Kolejka po gwizdku (19.12.2026): baterie i daty ze stanu w chwili gwizdka, nie z dzisiaj.
            $fitnessNames = collect([4, 3, 2, 1, 0, -1])->mapWithKeys(fn ($bars) => [$bars => \App\Support\Squad::fitnessName($bars)])->all();
            $batteryAt = min(now()->getTimestamp(), ($this->matchday->kickoff_at ?? now())->getTimestamp());
            $battery = fn ($p) => \App\Support\Squad::battery($charging[$p->id] ?? null, $batteryAt);
            $batteryTitle = fn ($p) => \App\Support\Squad::batteryTitle($battery($p));
            $colors = $this->setColors;
            $sets = collect($this->sets)->keyBy(fn ($set) => $set->value);
            // Gdzie wystawiony jest zawodnik: id => typ rozgrywek (wartość).
            $pickedIn = [];
            foreach ($picks as $setValue => $ids) {
                foreach ($ids as $id) {
                    $pickedIn[$id] = $setValue;
                }
            }
            $open = $this->isOpen;
            $active = $sets->get($this->active);
            $fmt = fn ($v) => \App\Support\ClubStats::experience($v);
        @endphp

        @if ($part === 'assist')
            {{-- Asystent typowania i paski „Przywróć” (2.4.125: nad zakładkami rozgrywek, wcześniej w części 'select') --}}
            <div class="space-y-3">
                {{-- Szybki skład (18.12.2026): dobór na wolne miejsca we wszystkich rozgrywkach, potem można poprawiać ręcznie --}}
                @if ($open)
                    @php
                        // Cofnięcie powołań (21.12.2026): bieżący skład i wszystkie składy, z liczbą zawodników.
                        $recallInfo = [
                            'label' => $active ? ($this->setNames[$this->active] ?? $active->scoreSetLabel()) : null,
                            'color' => $colors[$this->active] ?? 'league_1',
                            'active' => count($picks[$this->active] ?? []),
                            'all' => array_sum(array_map('count', $picks)),
                            'sets' => count(array_filter($picks)),
                        ];
                        // Cofnięcie odpowiedzi (22.12.2026): odpowiedzi w bieżących rozgrywkach i we wszystkich.
                        $answerCounts = $this->answerCounts;
                        $answersInfo = [
                            'label' => $recallInfo['label'],
                            'color' => $recallInfo['color'],
                            'active' => $answerCounts[$this->active] ?? 0,
                            'all' => array_sum($answerCounts),
                        ];
                    @endphp
                    @include('partials.assist-panel', ['prefs' => \App\Support\PlayerAssist::prefs(auth()->user()), 'setNames' => $this->setNames, 'seasonId' => $this->matchday->season_id, 'recallInfo' => $recallInfo, 'answersInfo' => $answersInfo])
                @endif

                {{-- Po cofnięciu odpowiedzi: ile cofnięto i „Przywróć” --}}
                @if ($open && $this->recalledAnswers !== [])
                    @php $recalledAnswersCount = count($this->recalledAnswers); @endphp
                    <div class="flex items-center gap-2 rounded-xl bg-ui-ink px-3 py-2 text-[13px] font-medium text-ui-bg shadow-lg" wire:key="recalled-answers-bar">
                        <x-ui.icon name="check-circle" variant="mini" class="size-5 text-emerald-400 dark:text-emerald-600" />
                        <span class="min-w-0 flex-1">{{ trans_choice('Undone :count answer.|Undone :count answers.', $recalledAnswersCount, ['count' => $recalledAnswersCount]) }}</span>
                        <button type="button" wire:click="restoreAnswers" wire:loading.attr="disabled" wire:target="restoreAnswers"
                            class="inline-flex shrink-0 items-center gap-1 font-bold text-sky-300 disabled:opacity-60 dark:text-sky-700">
                            <x-ui.icon name="arrow-uturn-left" variant="micro" class="size-4" />{{ __('Restore') }}
                        </button>
                    </div>
                @endif

                {{-- Po cofnięciu powołań: ilu odwołano i „Przywróć” (do następnej zmiany składu) --}}
                @if ($open && $this->recalled !== [])
                    @php $recalledCount = array_sum(array_map('count', $this->recalled)); @endphp
                    <div class="flex items-center gap-2 rounded-xl bg-ui-ink px-3 py-2 text-[13px] font-medium text-ui-bg shadow-lg" wire:key="recalled-bar">
                        <x-ui.icon name="check-circle" variant="mini" class="size-5 text-emerald-400 dark:text-emerald-600" />
                        <span class="min-w-0 flex-1">{{ trans_choice('Recalled :count player.|Recalled :count players.', $recalledCount, ['count' => $recalledCount]) }}</span>
                        <button type="button" wire:click="restoreRecalled" wire:loading.attr="disabled" wire:target="restoreRecalled"
                            class="inline-flex shrink-0 items-center gap-1 font-bold text-sky-300 disabled:opacity-60 dark:text-sky-700">
                            <x-ui.icon name="arrow-uturn-left" variant="micro" class="size-4" />{{ __('Restore') }}
                        </button>
                    </div>
                @endif

                @if (!$open)
                    <x-ui.badge color="zinc" icon="lock-closed">{{ __('Line-ups closed') }}</x-ui.badge>
                @endif
            </div>
        @elseif ($part === 'squad')
            @php
                // Skład wybranych rozgrywek w karcie rozgrywek (23.12.2026): stałe miejsca jak na stronie głównej, bateria zamiast formy.
                $mine = $squad->whereIn('id', $picks[$this->active] ?? [])->sortBy(fn ($p) => array_search($p->position, \App\Enums\PlayerPosition::cases(), true))->values();
                $clocks = $open ? $this->clocks : [];
                $friendlySet = in_array($this->active, \App\Support\Friendlies::friendlySetsInRound(auth()->id(), $this->matchday->season_id, $this->matchday->number), true);
                $at = $this->forecastAt;
                // Prognoza każdego zawodnika na każdy zegar: kreski na gwizdek następnego meczu i od kiedy znowu może zagrać.
                $forecast = [];
                foreach ($mine as $player) {
                    foreach (array_keys($clocks) as $step) {
                        $forecast[$player->id][$step] = \App\Support\Squad::forecast($locks[$player->id] ?? null, $this->matchday, $this->active, $step, $friendlySet, $at);
                    }
                }
                $tint = fn (int $bars) => match (true) { $bars >= 3 => 'background:#e6f0ff', $bars >= 1 => 'background:#fff6d8', default => 'background:#fde4e4' };
                $atText = $at ? \Illuminate\Support\Carbon::createFromTimestamp($at, config('app.timezone'))->translatedFormat('D j.m, H:i') : '';
                $nextNumber = $clocks !== [] ? \App\Support\Squad::forecastAt($this->matchday)['matchday']?->number : null;
            @endphp
            {{--
                Wysokość: na komputerze trzy wspólne rzędy z pytaniami obok (grid-rows-subgrid, 2.4.127): nagłówek, miejsca
                i legenda zaczynają się na tej samej wysokości co u pytań; miejsca dzielą rząd równo (auto-rows-fr).
            --}}
            <div class="flex h-full flex-col gap-2 lg:row-span-3 lg:grid lg:grid-rows-subgrid" x-data="squadPeek">
                <div class="flex min-h-8 flex-wrap items-center justify-between gap-2">
                    <div class="text-[11px] font-extrabold uppercase tracking-widest">{{ __('Squad') }} <span class="ms-1 tabular-nums opacity-80">{{ $mine->count() }}/{{ $max }}</span></div>
                    @if ($clocks !== [] && $mine->isNotEmpty())
                        {{-- Zegary czasu gry: przytrzymanie pokazuje kondycję składu na gwizdek następnego meczu, puszczenie wraca --}}
                        <div class="flex gap-1.5" role="group" aria-label="{{ __('Fitness after the match') }}">
                            @foreach ($clocks as $step => $label)
                                <button type="button" data-peek="{{ $step }}" title="{{ __('Hold: fitness at the next match if everybody plays :time', ['time' => $label]) }}" aria-label="{{ __('Hold: fitness at the next match if everybody plays :time', ['time' => $label]) }}"
                                    x-on:pointerdown.prevent="hold({{ $step }})" x-on:keydown.space.prevent="hold({{ $step }})" x-on:keydown.enter.prevent="hold({{ $step }})" x-on:keyup="release()" x-on:contextmenu.prevent
                                    x-bind:class="peek === {{ $step }} ? 'scale-95 bg-(--c-accent) shadow-lg' : 'bg-white/90 hover:-translate-y-0.5 hover:bg-white hover:shadow-md'"
                                    class="grid h-8 w-10 touch-none select-none place-items-center rounded-full border border-(--c-accent)/60 transition duration-150 [-webkit-touch-callout:none]">
                                    <x-match-clock :to="$step" />
                                </button>
                            @endforeach
                        </div>
                    @endif
                </div>

                <div class="grid flex-1 auto-rows-fr gap-1.5">
                    @foreach ($mine as $player)
                        @php
                            $forfeit = isset($locks[$player->id]) && !isset($tired[$player->id]);
                            $b = $battery($player);
                            $tints = collect($forecast[$player->id] ?? [])->map(fn ($f) => $tint((int) $f['bars']))->all();
                        @endphp
                        <div wire:key="slot-{{ $this->active }}-{{ $player->id }}" data-squad-slot x-data="{ tint: @js($tints) }" x-bind:style="peek ? tint[peek] : ''"
                            @class([
                                'flex min-h-11 items-center gap-2 rounded-xl px-2.5 text-[13px] font-semibold shadow-sm transition-colors duration-200',
                                'bg-red-600 text-white' => $forfeit,
                                'bg-white/95 text-zinc-900' => !$forfeit,
                                'ui-slot-in' => $player->id === $this->justAdded,
                            ])
                            title="{{ $forfeit ? __('This player rests now: the pick does not count.') : '' }}">
                            <span class="w-7 shrink-0 rounded-md border border-zinc-300 py-px text-center text-[11px] font-bold tabular-nums text-zinc-500">{{ $player->number ?? '–' }}</span>
                            <span class="w-3 shrink-0 text-[10px] font-semibold uppercase opacity-60" title="{{ $player->position->label() }}">{{ $player->position->short() }}</span>
                            <span class="min-w-0 flex-1 truncate">
                                {{ $player->name }}
                                @if ($player->is_academy)
                                    <x-ui.icon name="academic-cap" variant="micro" class="inline opacity-60" />
                                @endif
                            </span>
                            <span x-show="!peek" class="shrink-0 text-[11px] font-medium tabular-nums opacity-60" title="{{ __('Experience in your club') }}"><x-ui.icon name="star" variant="micro" class="inline size-3" /> {{ $fmt($player->club_experience) }}</span>
                            <span x-show="!peek" class="flex shrink-0"><x-battery :bars="$b['bars']" :title="$batteryTitle($player)" /></span>
                            @foreach ($forecast[$player->id] ?? [] as $step => $f)
                                @php $back = $f['playable_at'] ? \Illuminate\Support\Carbon::createFromTimestamp($f['playable_at'], config('app.timezone'))->format('d.m, H:i') : null; @endphp
                                <span x-show="peek === {{ $step }}" x-cloak class="ui-pop flex shrink-0" title="{{ \App\Support\Squad::fitnessName((int) $f['bars']) }}{{ $back && $f['bars'] <= 0 ? ' · ' . __('can play from :date', ['date' => $back]) : '' }}">
                                    <x-battery :bars="$f['bars']" />
                                </span>
                            @endforeach
                            @if ($forfeit)
                                <x-ui.icon name="no-symbol" variant="micro" class="shrink-0" />
                            @endif
                            @if ($open)
                                {{-- Zdjęcie ze składu (2.4.128): miejsce zjeżdża w stronę listy wolnych, kafelek wraca tam z błyskiem --}}
                                <button type="button" wire:click="toggle({{ $player->id }}, '{{ $this->active }}')" x-on:click="window.ui.flyToList($el.closest('[data-squad-slot]'))" title="{{ __('Remove') }}" aria-label="{{ __('Remove') }}"
                                    class="grid size-6 shrink-0 place-items-center rounded-full opacity-50 transition hover:bg-black/10 hover:opacity-100">
                                    <x-ui.icon name="x-mark" variant="micro" />
                                </button>
                            @endif
                        </div>
                    @endforeach
                    {{-- Wolne miejsca: zawsze tyle, ile wolno wystawić; pierwsze przewija do listy wolnych zawodników --}}
                    @for ($slot = $mine->count(); $slot < $max; $slot++)
                        @if ($slot === $mine->count() && $open)
                            <button type="button" data-squad-empty x-on:click="window.ui.toPlayers()"
                                class="flex min-h-11 items-center gap-2 rounded-xl border-[1.5px] border-dashed border-(--c-accent)/60 px-2.5 text-start text-[13px] font-bold text-(--c-accent) transition hover:bg-white/10">
                                <span class="w-7 shrink-0 rounded-md border border-dashed border-current py-px text-center text-[11px] opacity-70">{{ $slot + 1 }}</span>
                                <span class="grid size-5 place-items-center rounded-full bg-(--c-accent) text-(--c-bg1)"><x-ui.icon name="plus" variant="micro" class="size-3.5" /></span>
                                {{ __('Pick a player') }}
                            </button>
                        @else
                            <div class="flex min-h-11 items-center gap-2 rounded-xl border-[1.5px] border-dashed border-(--c-accent)/40 px-2.5 text-[12px] opacity-80">
                                <span class="w-7 shrink-0 rounded-md border border-dashed border-current py-px text-center text-[11px] opacity-60">{{ $slot + 1 }}</span>
                                @if ($slot === 0 && !$open)
                                    <span>{{ __('Nobody was fielded.') }}</span>
                                @endif
                            </div>
                        @endif
                    @endfor
                </div>

                {{-- Legenda zegarów albo (przy przytrzymaniu) prognoza; ta sama wysokość co legenda pytań obok --}}
                <div class="flex min-h-12 items-center text-[11.5px]">
                    @if ($clocks !== [] && $mine->isNotEmpty())
                        <span x-show="!peek" class="flex items-center gap-2 opacity-90">
                            <x-match-clock :to="4" />
                            <span>{{ __('Hold a match clock: the battery shows the fitness at the start of the next match if the player plays that long.') }}{{ $this->active === \App\Enums\CompetitionType::Legends->value && !$friendlySet ? ' ' . __('In Liga Legend recovery takes ×1.25.') : '' }}{{ $friendlySet ? ' ' . __('After a friendly recovery takes half as long.') : '' }}</span>
                        </span>
                        @foreach ($clocks as $step => $label)
                            <span x-show="peek === {{ $step }}" x-cloak class="w-full rounded-xl bg-black/25 px-3 py-2 font-bold text-(--c-accent)">
                                {{ __('Forecast if they play :time', ['time' => $label]) }} · {{ $nextNumber ? __('Matchday :number', ['number' => $nextNumber]) . ', ' : '' }}{{ $atText }}
                            </span>
                        @endforeach
                    @endif
                </div>
            </div>
        @elseif ($part === 'select')
            @php
                // Zmęczeni (koniec regeneracji blisko) też są do wyboru, z żółtą baterią.
                // Domyślna kolejność (19.12.2026): forma Lecha (doświadczenie z ostatnich meczów Lecha), sortowanie w Alpine (playerSort).
                // 23.12.2026: na liście tylko jeszcze niewystawieni; klik przenosi zawodnika do składu wybranych rozgrywek.
                $lechForm = \App\Support\MatchReport::formTotals();
                $available = $squad->filter(fn ($p) => (!isset($locks[$p->id]) || isset($tired[$p->id])) && !isset($pickedIn[$p->id]))->sortByDesc(fn ($p) => $lechForm[$p->id] ?? 0)->values();
                $sortData = fn ($p) => 'data-sort-id="' . $p->id . '" data-sort-lech="' . ($lechForm[$p->id] ?? 0) . '" data-sort-form="' . $p->club_form . '" data-sort-experience="' . $p->club_experience . '" data-sort-fitness="' . -$battery($p)['hours'] . '" x-bind:style="{ order: orderOf(' . $p->id . ') }"';
                // Bez kreski w chwili gwizdka: kafelek wyszarzony i nie do wybrania, na końcu siatki (18.12.2026)
                $blocked = $squad->filter(fn ($p) => isset($locks[$p->id]) && !isset($tired[$p->id]) && !isset($pickedIn[$p->id]));
            @endphp
            <div class="space-y-3">
                {{-- Dostępni zawodnicy według doświadczenia w klubie: barwa = typ rozgrywek, w którym są wystawieni --}}
                {{-- Udostępnianie całej siatki z barwami składów (16.12.2026) --}}
                <section id="available-players" data-share-target class="scroll-mt-28 space-y-2 rounded-2xl border border-ui-line bg-ui-surface p-4 transition-shadow duration-300" x-data="playerSort">
                    {{-- Po „Wybierz zawodnika” w składzie: podpowiedź, do których rozgrywek trafi kliknięty zawodnik (window.ui.toPlayers) --}}
                    @if ($open && $active)
                        <div data-players-hint hidden class="comp-chip flex items-center gap-2 rounded-xl px-3 py-2 text-[13px] font-bold" style="{{ \App\Support\CompetitionColors::style($colors[$this->active] ?? 'league_1') }}">
                            <x-ui.icon name="hand-raised" variant="micro" class="size-4 shrink-0" />
                            <span>{{ __('Click a player and he joins the squad: :set', ['set' => $this->setNames[$this->active] ?? $active->scoreSetLabel()]) }}</span>
                        </div>
                    @endif
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <x-ui.heading>{{ __('Available players') }} <span class="font-normal text-ui-muted">({{ $available->count() }})</span></x-ui.heading>
                        <div class="flex flex-wrap items-center gap-1">
                            <x-share-image :title="__('Your line-ups')" class="me-1 !size-7 text-ui-muted" />
                            <button type="button" x-on:click="pos = ''" x-bind:class="pos === '' ? 'bg-club text-club-ink' : 'bg-ui-raised text-ui-muted '"
                                class="rounded-full px-2.5 py-0.5 text-xs font-medium">{{ __('All') }}</button>
                            @foreach (\App\Enums\PlayerPosition::cases() as $position)
                                <button type="button" x-on:click="pos = '{{ $position->value }}'" title="{{ $position->label() }}"
                                    x-bind:class="pos === '{{ $position->value }}' ? 'bg-club text-club-ink' : 'bg-ui-raised text-ui-muted '"
                                    class="rounded-full px-2.5 py-0.5 text-xs font-medium">{{ $position->short() }}</button>
                            @endforeach
                        </div>
                    </div>

                    {{-- Sortowanie (19.12.2026): doświadczenie w klubie, kondycja. Bez wyboru: forma Lecha. Forma w klubie bez przycisku
                         (23.12.2026, plan kondycji z 17.12: forma znika z widoków graczy, liczą ją dalej automaty). --}}
                    <div class="flex flex-wrap items-center gap-1 text-xs" role="group" aria-label="{{ __('Sort players') }}">
                        <span class="me-1 text-ui-muted">{{ __('Sort:') }}</span>
                        @foreach (['experience' => ['star', __('Experience in your club')], 'fitness' => [null, __('Fitness')]] as $key => [$icon, $label])
                            <button type="button" x-on:click="cycle('{{ $key }}')" title="{{ $label }}" aria-label="{{ $label }}"
                                x-bind:aria-pressed="sort === '{{ $key }}'"
                                x-bind:class="sort === '{{ $key }}' ? 'bg-club text-club-ink' : 'bg-ui-raised text-ui-muted'"
                                class="flex items-center gap-1 rounded-full px-2.5 py-0.5 font-medium">
                                @if ($icon)
                                    <x-ui.icon :name="$icon" variant="micro" class="size-3.5" />
                                @else
                                    <x-battery :bars="4" />
                                @endif
                                <span x-show="sort === '{{ $key }}'" x-text="dir === 'desc' ? '↓' : '↑'" class="font-bold"></span>
                            </button>
                        @endforeach
                    </div>

                    {{-- Przytrzymanie zawodnika: dymek z kondycją (Alpine holdTip), kliknięcie wybiera jak dotąd --}}
                    <div class="relative grid grid-cols-2 gap-1 sm:grid-cols-3" x-data="holdTip"
                        x-on:pointerdown="start($event)" x-on:pointerup="end()" x-on:pointerleave="cancel()" x-on:pointercancel="cancel()"
                        x-on:click.capture="click($event)" x-on:contextmenu="held && $event.preventDefault()" x-on:scroll.window.passive="cancel(); show = false">
                        {{-- Dymek (23.12.2026): wyśrodkowany pod zawodnikiem, strzałka nad nim także przy brzegu ekranu, na dole pasek
                             w kolorze baterii, który maleje do zamknięcia dymka (holdTip.CLOSE_MS) --}}
                        <div x-show="show" x-cloak x-transition.opacity.duration.150ms role="status" x-on:click.outside="show = false"
                            class="pointer-events-none fixed z-50 w-60 -translate-x-1/2 rounded-xl bg-zinc-900 text-xs font-medium leading-snug text-white shadow-xl dark:bg-zinc-100 dark:text-zinc-900"
                            :style="`left: ${x}px; top: ${y}px`">
                            <span class="absolute -top-1.5 -ms-1.5 size-3 rotate-45 rounded-[2px] bg-zinc-900 dark:bg-zinc-100" :style="`left: ${arrow}px`"></span>
                            <div class="relative" x-html="tip"></div>
                            <div class="h-1 overflow-hidden rounded-b-xl bg-white/15 dark:bg-zinc-900/10">
                                <span class="block h-full" :style="`width: ${closing ? 0 : 100}%; background: ${color}; transition: ${closing ? `width ${closeMs}ms linear` : 'none'}`"></span>
                            </div>
                        </div>
                        @foreach ($available as $player)
                            @php
                                $in = $pickedIn[$player->id] ?? null;
                                $inSet = $in ? $sets->get($in) : null;
                                $full = $active && $in !== $this->active && count($picks[$this->active] ?? []) >= $max;
                                $title = ($inSet ? $inSet->scoreSetLabel() . '. ' : '') . (!$open ? '' : ($in === $this->active ? __('Remove') : ($full ? __('You can field at most :count players here.', ['count' => $max]) : ($in ? __('Move to :set', ['set' => $active?->scoreSetLabel()]) : __('Add to :set', ['set' => $active?->scoreSetLabel()])))));
                            @endphp
                            <button type="button" wire:click="toggle({{ $player->id }})" x-on:click="window.ui.flyToSlot($el)" wire:key="avail-{{ $player->id }}" {!! $sortData($player) !!} @disabled(!$open || $full) data-hold="{{ view('partials.battery-hold', ['name' => $player->name, 'battery' => $battery($player)])->render() }}" data-hold-color="{{ \App\Support\Squad::BATTERY_COLORS[max(-1, min(4, $battery($player)['bars']))] }}"
                                x-show="pos === '' || pos === '{{ $player->position->value }}'" title="{{ $title }}"
                                @if ($in) style="{{ \App\Support\CompetitionColors::style($colors[$in] ?? 'league_1') }}" @endif
                                class="{{ $in ? 'comp-chip shadow-sm' : 'border border-ui-line hover:border-club/40 hover:bg-ui-raised/60' }} {{ $full && !$in ? 'opacity-50' : '' }} {{ $player->id === $this->justRemoved ? 'ui-tile-back' : '' }} flex min-w-0 select-none flex-col gap-0.5 rounded-lg px-2.5 py-1.5 text-left transition [-webkit-touch-callout:none] disabled:cursor-default">
                                {{-- Dwie linie (19.11.2026): na telefonie w jednej linii nazwisko miało jedną literę. Góra: nazwisko na całą szerokość i znacznik; dół: numer, pozycja, forma, doświadczenie. --}}
                                <span class="flex w-full min-w-0 items-center gap-1">
                                    <span class="min-w-0 flex-1 truncate text-[13px] font-semibold">
                                        {{ $player->name }}
                                        @if ($player->is_academy)
                                            <x-ui.icon name="academic-cap" variant="micro" class="inline opacity-70" />
                                        @endif
                                    </span>
                                    @if ($inSet)
                                        <x-ui.icon name="check-circle" variant="micro" class="size-4 shrink-0" />
                                    @endif
                                </span>
                                {{-- Stałe szerokości kolumn: numer 1 i 99 wyglądają tak samo, gwiazdka zawsze w tym samym miejscu. Bez płomienia
                                     formy (23.12.2026): „20,0” z ikoną nie mieściło się w 32 px i liczby wchodziły na siebie. --}}
                                <span class="flex w-full min-w-0 items-center gap-1 overflow-hidden text-[11px] tabular-nums">
                                    <span class="w-4 shrink-0 text-right font-semibold opacity-70">{{ $player->number }}</span>
                                    <span class="w-3 shrink-0 font-semibold uppercase opacity-70" title="{{ $player->position->label() }}">{{ $player->position->short() }}</span>
                                    <span class="ms-1.5 flex w-11 shrink-0 items-center gap-0.5 opacity-80" title="{{ __('Experience in your club') }}"><x-ui.icon name="star" variant="micro" class="size-3" />{{ $fmt($player->club_experience) }}</span>
                                    @php $b = $battery($player); @endphp
                                    <x-battery :bars="$b['bars']" :title="$batteryTitle($player)" class="ms-auto" />
                                </span>
                            </button>
                        @endforeach
                        @foreach ($blocked as $player)
                            @php $b = $battery($player); @endphp
                            <div role="button" aria-disabled="true" tabindex="-1" wire:key="blocked-{{ $player->id }}" {!! $sortData($player) !!} data-sort-blocked="1" data-hold="{{ view('partials.battery-hold', ['name' => $player->name, 'battery' => $b])->render() }}" data-hold-color="{{ \App\Support\Squad::BATTERY_COLORS[max(-1, min(4, $b['bars']))] }}"
                                x-show="pos === '' || pos === '{{ $player->position->value }}'" title="{{ __('Without a bar at the kickoff: can not play this matchday.') }}"
                                class="flex min-w-0 cursor-not-allowed select-none flex-col gap-0.5 rounded-lg border border-dashed border-ui-line bg-ui-raised/40 px-2.5 py-1.5 text-left text-ui-muted opacity-60 [-webkit-touch-callout:none]">
                                <span class="flex w-full min-w-0 items-center gap-1">
                                    <span class="min-w-0 flex-1 truncate text-[13px] font-semibold">{{ $player->name }}</span>
                                </span>
                                <span class="flex w-full min-w-0 items-center gap-1 overflow-hidden text-[11px] tabular-nums">
                                    <span class="w-4 shrink-0 text-right font-semibold">{{ $player->number }}</span>
                                    <span class="w-3 shrink-0 font-semibold uppercase" title="{{ $player->position->label() }}">{{ $player->position->short() }}</span>
                                    <span class="ms-1.5 flex w-11 shrink-0 items-center gap-0.5"><x-ui.icon name="star" variant="micro" class="size-3" />{{ $fmt($player->club_experience) }}</span>
                                    <x-battery :bars="$b['bars']" :title="$batteryTitle($player)" class="ms-auto" />
                                </span>
                            </div>
                        @endforeach
                    </div>

                    {{-- Niedostępni (19.12.2026): dalej zawodnicy Lecha, ale chwilowo nie do wyboru (kontuzja, wypożyczenie) --}}
                    @if ($this->away->isNotEmpty())
                        <div class="space-y-1 pt-2">
                            <div class="text-xs font-semibold uppercase tracking-wider text-ui-muted">{{ __('Unavailable') }} ({{ $this->away->count() }})</div>
                            <div class="grid grid-cols-2 gap-1 sm:grid-cols-3">
                                @foreach ($this->away as $player)
                                    <div wire:key="away-{{ $player->id }}" x-show="pos === '' || pos === '{{ $player->position->value }}'" title="{{ $player->statusDescription() }}"
                                        class="flex min-w-0 cursor-not-allowed select-none flex-col gap-0.5 rounded-lg border border-dashed border-ui-line bg-ui-raised/40 px-2.5 py-1.5 text-left text-ui-muted opacity-60">
                                        <span class="min-w-0 truncate text-[13px] font-semibold">{{ $player->name }}</span>
                                        <span class="flex w-full min-w-0 items-center gap-1 overflow-hidden text-[11px]">
                                            <span class="w-4 shrink-0 text-right font-semibold tabular-nums">{{ $player->number }}</span>
                                            <span class="w-3 shrink-0 font-semibold uppercase" title="{{ $player->position->label() }}">{{ $player->position->short() }}</span>
                                            <span class="min-w-0 truncate">{{ collect([$player->status_note, $player->returns_on ? __('back on :date', ['date' => $player->returns_on->format('d.m')]) : null])->filter()->implode(', ') ?: __('Unavailable') }}</span>
                                        </span>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </section>
                <x-ui.text class="text-xs">{{ __('Under a player: the star shows his experience in your club and the battery his fitness now. A click picks a player, holding him shows when his battery gets the next bar. A player can be in only one competition type per matchday: clicking him with another type selected moves him there.') }}</x-ui.text>
            </div>
        @else
            @php
                $resting = $squad->filter(fn ($p) => isset($locks[$p->id]))->sortBy(fn ($p) => $locks[$p->id]);
                $sheets = $this->sheets;
            @endphp
            <div class="space-y-4">
                {{-- Karty typów rozgrywek: wystawieni (klik w kartę wybiera typ, klik w zawodnika zdejmuje), po rozliczeniu protokoły meczów --}}
                {{-- Dwie kolumny: na komputerze panel stoi w połowie ekranu typowania, obok biletu --}}
                {{-- Skład i zdrowie do udostępnienia (11.12.2026): karty typów rozgrywek z regeneracją jako jedna grafika --}}
                <div data-share-target class="space-y-3">
                {{-- Na ekranie tylko przycisk; nagłówek z herbem, nazwą drużyny i kolejką widać na grafice (data-share-only) --}}
                <div class="flex items-center justify-end gap-2" data-share-hide>
                    <span class="text-xs font-semibold text-ui-muted">{{ __('Share the line-up and fitness') }}</span>
                    <x-share-image :title="__('Line-up and fitness')" class="text-ui-muted" />
                </div>
                <div data-share-only class="flex-wrap items-center gap-3 rounded-2xl bg-club px-4 py-3 text-club-ink"
                    style="background-image: repeating-linear-gradient(115deg, rgb(255 255 255 / 0.06) 0 14px, transparent 14px 28px)">
                    <x-crest :user-id="auth()->id()" :size="40" />
                    <div class="min-w-0">
                        <div class="text-xs font-semibold uppercase tracking-wider opacity-80">{{ $this->matchday ? __('Matchday :number', ['number' => $this->matchday->number]) : '' }}</div>
                        <div class="truncate font-display text-lg font-bold">{{ __(':team: line-up and fitness', ['team' => auth()->user()->team_name ?: auth()->user()->name]) }}</div>
                    </div>
                    {{-- Stan kadry na grafice: odpoczywający (pusta bateria) i zmęczeni (żółta bateria) --}}
                    @php
                        $plastered = $resting->filter(fn ($p) => isset($tired[$p->id]))->count();
                    @endphp
                    <div class="ml-auto flex shrink-0 gap-2 text-xs font-bold">
                        <span class="flex items-center gap-1.5 rounded-lg bg-white/90 px-2 py-1 text-zinc-900"><x-battery :bars="0" /> {{ $resting->count() - $plastered }}</span>
                        <span class="flex items-center gap-1.5 rounded-lg bg-white/90 px-2 py-1 text-zinc-900"><x-battery :bars="2" /> {{ $plastered }}</span>
                    </div>
                </div>
                {{-- 2.4.125: przed rozliczeniem skład stoi w karcie rozgrywek nad listą zawodników, tu tylko protokoły po rozliczeniu --}}
                @if ($sheets !== [])
                <div class="grid items-start gap-3 sm:grid-cols-2">
                    @foreach ($sets as $setValue => $set)
                        @php
                            $mine = $squad->whereIn('id', $picks[$setValue] ?? [])->sortBy(fn ($p) => array_search($p->position, \App\Enums\PlayerPosition::cases(), true));
                            $isActive = $open && $setValue === $this->active;
                            $setSheets = $sheets[$setValue] ?? [];
                        @endphp
                        <section data-share-target wire:key="set-{{ $setValue }}" style="{{ \App\Support\CompetitionColors::style($colors[$setValue] ?? 'league_1') }}"
                            @if ($open) wire:click="selectSet('{{ $setValue }}')" @endif
                            class="comp-banner {{ $isActive ? 'ring-2 ring-lech-600 ring-offset-2 ring-offset-white dark:ring-offset-zinc-900' : '' }} {{ $open ? 'cursor-pointer' : '' }} min-w-0 rounded-2xl p-2.5">
                            <header class="relative z-10 flex items-center justify-between gap-2 px-0.5">
                                <h2 class="min-w-0 text-xs font-semibold uppercase leading-tight tracking-wider">{{ $this->setNames[$setValue] ?? $set->scoreSetLabel() }}</h2>
                                <span class="flex shrink-0 items-center gap-1.5">
                                    <span class="comp-badge rounded-md px-1.5 py-0.5 text-[11px] font-bold tabular-nums">{{ $mine->count() }}/{{ $max }}</span>
                                    {{-- Udostępnianie bez przełączania rozgrywek (kliknięcie kafelka wybiera rozgrywki) --}}
                                    <span @click.stop><x-share-image :title="$this->setNames[$setValue] ?? $set->scoreSetLabel()" class="!size-6" /></span>
                                </span>
                            </header>

                            @if ($setSheets === [])
                                <div class="relative z-10 mt-2 flex min-h-8 flex-col gap-1">
                                    @forelse ($mine as $player)
                                        @php
                                            $forfeit = isset($locks[$player->id]) && !isset($tired[$player->id]);
                                        @endphp
                                        <button type="button" wire:click.stop="toggle({{ $player->id }}, '{{ $setValue }}')" @disabled(!$open)
                                            class="{{ $forfeit ? 'bg-red-600 text-white' : 'bg-white/90 text-zinc-900' }} flex min-w-0 items-center gap-1.5 rounded-md px-2 py-1 text-left text-xs font-semibold shadow-sm"
                                            title="{{ $forfeit ? __('This player rests now: the pick does not count.') : ($open ? __('Remove') : '') }}">
                                            <span class="w-4 shrink-0 text-[10px] opacity-60">{{ $player->position->short() }}</span>
                                            <span class="min-w-0 flex-1 truncate">{{ $player->name }}</span>
                                            @if (isset($tired[$player->id]))
                                                @php $b = $battery($player); @endphp
                                                <x-battery :bars="$b['bars']" :title="$batteryTitle($player)" />
                                            @endif
                                            <span class="shrink-0 text-[11px] tabular-nums opacity-60" title="{{ __('Experience in your club') }}">{{ $fmt($player->club_experience) }}</span>
                                            @if ($forfeit)
                                                <x-ui.icon name="no-symbol" variant="micro" />
                                            @elseif ($open)
                                                <x-ui.icon name="x-mark" variant="micro" class="opacity-50" />
                                            @endif
                                        </button>
                                    @empty
                                        <span class="text-xs opacity-80">{{ $open ? __('Nobody fielded yet. Choose this type and click players above.') : __('Nobody was fielded.') }}</span>
                                    @endforelse
                                </div>
                            @else
                                <div class="relative z-10 mt-2 space-y-2">
                                    @foreach ($setSheets as $sheet)
                                        @include('partials.match-sheet', ['sheet' => $sheet, 'showCompetition' => false])
                                    @endforeach
                                </div>
                            @endif
                        </section>
                    @endforeach
                </div>
                @endif

                {{-- Legenda protokołów --}}
                @if ($sheets !== [])
                    <div data-share-hide class="flex flex-wrap items-center gap-x-4 gap-y-1.5 rounded-xl border border-ui-line bg-ui-surface px-3 py-2 text-xs text-ui-muted">
                        <span class="flex items-center gap-1.5"><x-ball /> {{ __('Attack point (goal, assist)') }}</span>
                        <span class="flex items-center gap-1.5"><x-ball own /> {{ __('Own goal: a point for the rival') }}</span>
                        <span class="flex items-center gap-1.5"><x-fist /> {{ __('Clean sheet: takes a point from the rival') }}</span>
                        <span class="flex items-center gap-1.5"><span class="inline-block h-3.5 w-2.5 rounded-[2px] bg-yellow-400"></span><span class="inline-block h-3.5 w-2.5 rounded-[2px] bg-red-500"></span> {{ __('Cards') }}</span>
                        <span class="flex items-center gap-1.5"><span class="font-bold">{{ __('Exp.') }}</span> {{ __('experience in the club after the match') }}</span>
                        <span class="flex items-center gap-1.5 text-zinc-400">{{ __('Grey name: did not play in the Lech match (fielding still gives 0.5 experience)') }}</span>
                        <span class="flex items-center gap-1.5">{{ __('Liga Legend: each duel that takes place counts as one appearance') }}</span>
                    </div>
                @endif

                {{-- Odpoczywający: ciągła skala barw według godzin do końca regeneracji (im ciemniej, tym później), osobno do udostępnienia --}}
                @if ($resting->isNotEmpty())
                    <section data-share-target class="space-y-2 rounded-2xl border border-ui-line bg-ui-raised/50 p-4">
                        <div class="flex items-center justify-between gap-2">
                            <x-ui.heading>{{ __('Resting players') }} <span class="font-normal text-ui-muted">({{ $resting->count() }})</span></x-ui.heading>
                            <x-share-image :title="__('Fitness of the squad')" class="text-ui-muted" />
                        </div>
                        {{-- Siatka równych wierszy (17.12.2026): ikona, pozycja i plakietka zawsze w tej samej kolumnie, plakietka do prawej. --}}
                        <div class="grid gap-1.5 sm:grid-cols-2 xl:grid-cols-3">
                            @foreach ($resting as $player)
                                @php
                                    $freeAt = $locks[$player->id];
                                    $in = $pickedIn[$player->id] ?? null;
                                @endphp
                                <div class="flex min-w-0 items-center gap-1.5 rounded-md border border-ui-line bg-ui-surface px-2 py-1 text-xs text-ui-muted" wire:key="rest-{{ $player->id }}">
                                    {{-- Z lewej, przed pozycją: bateria (żółta: zmęczony, do wyboru; czerwona: odpoczywa), z prawej: kiedy się naładuje --}}
                                    @php $b = $battery($player); @endphp
                                    <span class="flex w-[22px] shrink-0 justify-center">
                                        <x-battery :bars="$b['bars']" :title="$batteryTitle($player)" />
                                    </span>
                                    <span class="w-4 shrink-0 text-center text-[10px] font-semibold uppercase">{{ $player->position->short() }}</span>
                                    <span class="min-w-0 flex-1 truncate">{{ $player->name }}</span>
                                    @if ($in && $open && !isset($tired[$player->id]))
                                        {{-- Wystawiony, a potem odpoczywający (raport wpisany później): wybór przepada, można zdjąć. --}}
                                        <button type="button" data-share-hide wire:click="toggle({{ $player->id }}, '{{ $in }}')" class="shrink-0 rounded bg-red-600 px-1.5 py-0.5 text-[11px] font-bold text-white"
                                            title="{{ __('This player rests now: the pick does not count.') }}">{{ __('Remove') }}</button>
                                    @endif
                                    @php $next = \App\Support\Squad::nextState($b); @endphp
                                    {{-- Stała szerokość (19.12.2026): nazwa stanu z lewej, data z prawej, w każdym wierszu w tych samych miejscach --}}
                                    <span style="{{ \App\Support\Squad::barsStyle($next['bars']) }}" class="flex w-[9.75rem] shrink-0 items-center justify-between gap-1 rounded px-1.5 py-0.5 text-[11px] font-bold tabular-nums shadow-sm"
                                        title="{{ $batteryTitle($player) }}">
                                        <span>{{ __('Fitness state from', ['state' => \App\Support\Squad::fitnessName($next['bars'])]) }}</span>
                                        <span>{{ \Illuminate\Support\Carbon::createFromTimestamp($next['at'], config('app.timezone'))->format('d.m, H:i') }}</span>
                                    </span>
                                </div>
                            @endforeach
                        </div>
                        {{-- Legenda kondycji (19.12.2026): nagłówek „Kondycja”, ikona to stan teraz, plakietka to następny stan --}}
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-ui-muted">
                            <span class="font-bold uppercase tracking-wide">{{ __('Fitness') }}</span>
                            @foreach ($fitnessNames as $bars => $text)
                                <span class="flex items-center gap-1"><x-battery :bars="$bars" />{{ $text }}</span>
                            @endforeach
                        </div>
                    </section>
                @endif
                </div>

                <x-ui.text class="text-xs">{{ __('A fielded player who played charges his battery in your club from the kickoff: from :min h for part of a half to :max h for the whole match with extra time.', ['min' => \App\Support\Designation::value('rest_hours_1'), 'max' => \App\Support\Designation::value('rest_hours_8')]) }} <a href="{{ route('howto') }}#recovery" wire:navigate class="font-semibold text-club hover:underline">{{ __('How fitness works') }}</a></x-ui.text>
            </div>
        @endif
    @endif
</div>
