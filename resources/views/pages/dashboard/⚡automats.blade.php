<?php

use App\Enums\MatchdayStatus;
use App\Models\Automat;
use App\Models\Matchday;
use App\Models\User;
use App\Support\Audit;
use App\Support\Automats;
use App\Support\Designation;
use App\Support\Players;
use App\Support\Questions;
use App\Support\Squad;
use App\Support\TipRules;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Automaty (16.11.2026): admin wybiera istniejącą drużynę (wyszukiwanie po nazwie albo e-mailu z podpowiedziami na żywo)
 * i ustawia strategię typu oraz porę gry przed meczem.
 * Skład: strategia osobno w każdych rozgrywkach i na mecz z botem, własna kolejność zawodników, a pod przyciskiem
 * „Skład” podgląd zawodników na najbliższą kolejkę z ręczną poprawką (App\Support\Automats::plan).
 * Pytania (najczęstsze odpowiedzi, 2 OF i 2 DEF) są wspólne. Dla innych graczy to zwykłe zespoły: znacznik widać
 * tylko tutaj. Tylko Admin.
 * Nowy wygląd (2.12.2026): baner z liczbami (włączone, zagrane w najbliższej kolejce, najbliższy mecz).
 */
new class extends Component {
    /** Automat w edycji: null = brak formularza, 0 = nowy. */
    public ?int $editId = null;

    /** Wybrana drużyna (konto gracza) i fraza wyszukiwania. */
    public ?int $userId = null;

    public string $search = '';

    public string $tipMode = Automat::MODE_POPULAR;

    public int $tipLech = 2;

    public int $tipOpponent = 1;

    public int $minutesBefore = 60;

    public bool $active = true;

    /** @var array<string, array{strategy: string, count: int, bot: string}> typ rozgrywek => ustawienia składu */
    public array $squadRules = [];

    /** @var array<int, string> kolejność typów rozgrywek przy wyborze zawodników */
    public array $squadOrder = [];

    /** @var array<int, int> własna kolejność zawodników */
    public array $squadPriority = [];

    /** Godzina ostatniego autozapisu ustawień składu (pokazywana przy nagłówku „Skład”). */
    public ?string $squadSavedAt = null;

    /** Automat z otwartym podglądem składu i poprawiany skład: typ rozgrywek => id zawodników. */
    public ?int $squadId = null;

    /** @var array<string, array<int, int>> */
    public array $squadDraft = [];

    public function render(): View
    {
        return $this->view()->title(__('Automats'));
    }

    #[Computed]
    public function automats()
    {
        return Automat::with('user:id,name,team_name,email')->get()
            ->sortBy(fn (Automat $automat) => mb_strtolower((string) ($automat->user->team_name ?: $automat->user->name)))
            ->values();
    }

    /** Najbliższa kolejka do typowania: kiedy zagra każdy automat i jaki typ oddałby teraz. */
    #[Computed]
    public function nextMatchday(): ?Matchday
    {
        return Matchday::where('status', MatchdayStatus::Planned->value)->whereNotNull('kickoff_at')
            ->where('kickoff_at', '>', now())->orderBy('kickoff_at')->first();
    }

    /**
     * Podpowiedzi drużyn do wpisanej frazy (od 2 liter): nazwa drużyny, nazwa wyświetlana albo e-mail, bez automatów.
     *
     * @return \Illuminate\Support\Collection<int, User>
     */
    /**
     * Rywale automatów w najbliższej kolejce (16.12.2026): automat => wiersze (rozgrywki albo sparing, rywal, bot)
     * ze składem z planu automatu na ten mecz (Automats::plan): zawodnicy, suma doświadczenia i formy.
     *
     * @return array<int, list<array{label: string, name: string, bot: bool, friendly: bool, players: list<array{name: string, position: string, experience: float, form: float}>, experience: float, form: float, manual: bool}>>
     */
    #[Computed]
    public function rivals(): array
    {
        $next = $this->nextMatchday;
        if (! $next) {
            return [];
        }

        $totals = \App\Support\MatchReport::playerTotals();
        $form = \App\Support\MatchReport::formTotals();
        $players = \App\Models\LechPlayer::all()->keyBy('id');
        $squad = function (array $plan, string $set) use ($totals, $form, $players): array {
            $rows = [];
            foreach ($plan[$set]['players'] ?? [] as $id) {
                $player = $players->get($id);
                $rows[] = ['name' => (string) $player?->name, 'position' => (string) $player?->position->short(),
                    'experience' => (float) ($totals[$id]['experience'] ?? 0), 'form' => (float) ($form[$id] ?? 0)];
            }

            return ['players' => $rows, 'experience' => array_sum(array_column($rows, 'experience')), 'form' => array_sum(array_column($rows, 'form')),
                'manual' => (bool) ($plan[$set]['manual'] ?? false)];
        };

        $out = [];
        foreach ($this->automats as $automat) {
            if (! $automat->user) {
                continue;
            }
            $plan = Automats::plan($automat, $next);
            $friendlySets = \App\Support\Friendlies::friendlySetsInRound($automat->user_id, $next->season_id, $next->number);
            $rows = [];
            foreach (Automats::opponents($automat->user, $next) as $set => $rivals) {
                if (in_array($set, $friendlySets, true)) {
                    continue;
                }
                foreach ($rivals as $rival) {
                    $rows[] = ['label' => \App\Enums\CompetitionType::from($set)->scoreSetLabel(), 'name' => $rival['name'], 'bot' => $rival['bot'], 'friendly' => false] + $squad($plan, $set);
                }
            }
            foreach (Automats::friendlyRivals($automat->user, $next, $friendlySets) as $set => $rival) {
                $rows[] = ['label' => __('Friendly'), 'name' => $rival['name'], 'bot' => $rival['bot'], 'friendly' => true] + $squad($plan, $set);
            }
            $out[$automat->id] = $rows;
        }

        return $out;
    }

    #[Computed]
    public function matches()
    {
        $term = Str::squish($this->search);

        if (mb_strlen($term) < 2) {
            return collect();
        }

        $like = '%'.$term.'%';

        return Players::eligible()
            ->whereNotIn('id', Automat::select('user_id'))
            ->where(fn ($q) => $q->where('team_name', 'like', $like)->orWhere('name', 'like', $like)->orWhere('email', 'like', $like))
            ->orderByRaw('COALESCE(team_name, name)')
            ->limit(8)
            ->get(['id', 'name', 'team_name', 'email']);
    }

    #[Computed]
    public function picked(): ?User
    {
        return $this->userId ? User::find($this->userId, ['id', 'name', 'team_name', 'email']) : null;
    }

    public function pick(int $id): void
    {
        $this->userId = $id;
        $this->search = '';
        $this->resetValidation('userId');
    }

    public function unpick(): void
    {
        $this->userId = null;
    }

    /** Kadra Lecha bez niedostępnych: id => zawodnik (nazwy w podglądzie i w liście własnej kolejności). */
    #[Computed]
    public function squadPlayers()
    {
        return Squad::available()->keyBy('id');
    }

    /**
     * Podgląd składu otwartego automatu na najbliższą kolejkę: plan, zawodnicy wolni do dodania i limit w rozgrywkach.
     *
     * @return array{automat: Automat, plan: array<string, array<string, mixed>>, free: array<int, int>, max: int}|null
     */
    #[Computed]
    public function squadPanel(): ?array
    {
        $automat = $this->squadId ? Automat::with('user')->find($this->squadId) : null;

        if (! $automat || ! $this->nextMatchday) {
            return null;
        }

        return [
            'automat' => $automat,
            'plan' => Automats::plan($automat, $this->nextMatchday),
            'free' => Automats::squadOrder($automat->user, $this->nextMatchday),
            'max' => Designation::value('max_players'),
        ];
    }

    public function addPriority(int $playerId): void
    {
        if ($this->squadPlayers->has($playerId) && ! in_array($playerId, $this->squadPriority, true)) {
            $this->squadPriority[] = $playerId;
            $this->autosaveSquad();
        }
    }

    public function removePriority(int $index): void
    {
        unset($this->squadPriority[$index]);
        $this->squadPriority = array_values($this->squadPriority);
        $this->autosaveSquad();
    }

    public function raisePriority(int $index): void
    {
        if ($index > 0 && isset($this->squadPriority[$index])) {
            [$this->squadPriority[$index - 1], $this->squadPriority[$index]] = [$this->squadPriority[$index], $this->squadPriority[$index - 1]];
            $this->autosaveSquad();
        }
    }

    /** Przeciąganie zawodnika we własnej kolejności (wire:sort, 16.12.2026). */
    public function sortPriority(int|string $id, int $position): void
    {
        $this->squadPriority = self::moveTo($this->squadPriority, (int) $id, $position);
        $this->autosaveSquad();
    }

    /** Przeciąganie rozgrywek w kolejności wyboru zawodników (wire:sort, 16.12.2026). */
    public function sortSet(string $id, int $position): void
    {
        $this->squadOrder = self::moveTo($this->squadOrder, $id, $position);
        $this->autosaveSquad();
    }

    /**
     * Lista z elementem przeniesionym na pozycję $position (od zera).
     *
     * @param  array<int, int|string>  $list
     * @return list<int|string>
     */
    private static function moveTo(array $list, int|string $item, int $position): array
    {
        $index = array_search($item, $list, true);
        if ($index === false) {
            return array_values($list);
        }
        array_splice($list, $index, 1);
        array_splice($list, max(0, min($position, count($list))), 0, [$item]);

        return array_values($list);
    }

    /** Zmiana strategii albo liczby zawodników w edytowanym automacie zapisuje się od razu (16.12.2026). */
    public function updated(string $property): void
    {
        if (str_starts_with($property, 'squadRules')) {
            $this->autosaveSquad();
        }
    }

    /**
     * Autozapis ustawień składu edytowanego automatu (reguły, kolejność rozgrywek, własna kolejność). Nowy automat
     * zapisuje się dopiero przyciskiem, bo nie ma jeszcze drużyny.
     */
    private function autosaveSquad(): void
    {
        $automat = $this->editId ? Automat::find($this->editId) : null;
        if (! $automat) {
            return;
        }

        $this->validate([
            'squadRules' => ['array'],
            'squadRules.*.strategy' => ['required', 'in:'.implode(',', Automat::SQUAD_STRATEGIES)],
            'squadRules.*.count' => ['required', 'integer', 'min:0', 'max:'.Designation::value('max_players')],
            'squadRules.*.bot' => ['required', 'in:'.implode(',', [Automat::SQUAD_SAME, ...Automat::SQUAD_STRATEGIES])],
            'squadOrder.*' => ['in:'.implode(',', [...Questions::sets(), Automat::FRIENDLY])],
            'squadPriority.*' => ['integer', 'exists:lech_players,id'],
        ]);

        $automat->fill($this->squadData())->save();
        unset($this->squadPanel);
        $this->squadSavedAt = now()->format('H:i:s');
    }

    /** @return array{squad_rules: array<string, array{strategy: string, count: int, bot: string}>|null, squad_order: list<string>|null, squad_priority: list<int>|null} */
    private function squadData(): array
    {
        return [
            'squad_rules' => collect(array_intersect_key($this->squadRules, array_flip([...Questions::sets(), Automat::FRIENDLY])))
                ->map(fn (array $rule) => ['strategy' => (string) $rule['strategy'], 'count' => (int) $rule['count'], 'bot' => (string) $rule['bot']])->all() ?: null,
            'squad_order' => array_values(array_unique($this->squadOrder)) ?: null,
            'squad_priority' => array_values(array_unique(array_map('intval', $this->squadPriority))) ?: null,
        ];
    }

    public function openSquad(int $id): void
    {
        $this->squadId = $this->squadId === $id ? null : $id;
        unset($this->squadPanel);
        $this->squadDraft = collect($this->squadPanel['plan'] ?? [])->map(fn (array $row) => $row['players'])->all();
    }

    public function addToSquad(string $set, int $playerId): void
    {
        $panel = $this->squadPanel;

        if (! $panel || ! isset($panel['plan'][$set]) || ! in_array($playerId, $panel['free'], true)
            || count($this->squadDraft[$set] ?? []) >= $panel['max'] || in_array($playerId, array_merge(...array_values($this->squadDraft ?: [[]])), true)) {
            return;
        }

        $this->squadDraft[$set][] = $playerId;
    }

    public function removeFromSquad(string $set, int $index): void
    {
        unset($this->squadDraft[$set][$index]);
        $this->squadDraft[$set] = array_values($this->squadDraft[$set] ?? []);
    }

    /** Skład poprawiony ręcznie zostaje na tę kolejkę; jeśli automat już zagrał, od razu poprawia zapisany skład. */
    public function saveSquad(): void
    {
        $panel = $this->squadPanel;

        if (! $panel) {
            return;
        }

        $sets = [];
        foreach ($panel['plan'] as $set => $row) {
            $sets[$set] = array_values(array_map('intval', $this->squadDraft[$set] ?? []));
        }

        $automat = $panel['automat'];
        $automat->update(['squad_override' => ['matchday_id' => $this->nextMatchday->id, 'sets' => $sets]]);
        $this->replayIfPlayed($automat);
        Audit::log('automats.saved', $automat->user, [], ['squad' => $sets], $automat->user->team_name ?: $automat->user->name);
        unset($this->squadPanel);
        $this->dispatch('ui-toast', text: __('Saved.'), variant: 'success');
    }

    /** Wraca do strategii: skład liczy się znów sam. */
    public function resetSquad(): void
    {
        $automat = $this->squadPanel['automat'] ?? null;

        if (! $automat) {
            return;
        }

        $automat->update(['squad_override' => null]);
        $this->replayIfPlayed($automat);
        unset($this->squadPanel);
        $this->squadDraft = collect($this->squadPanel['plan'] ?? [])->map(fn (array $row) => $row['players'])->all();
    }

    private function replayIfPlayed(Automat $automat): void
    {
        $matchday = $this->nextMatchday;

        if ($matchday && $automat->last_matchday_id === $matchday->id && $matchday->isOpenForTips()) {
            Automats::pickSquad($automat->fresh('user'), $matchday);
        }
    }

    #[Computed]
    public function popularTip(): ?array
    {
        return $this->nextMatchday ? Automats::popularTip($this->nextMatchday) : null;
    }

    public function add(): void
    {
        $this->resetValidation();
        $this->reset('userId', 'search', 'tipMode', 'tipLech', 'tipOpponent', 'minutesBefore', 'active', 'squadPriority');
        $this->loadSquadRules(new Automat);
        $this->editId = 0;
    }

    public function edit(int $id): void
    {
        $this->resetValidation();
        $automat = Automat::with('user')->findOrFail($id);
        $this->editId = $automat->id;
        $this->userId = $automat->user_id;
        $this->search = '';
        $this->tipMode = $automat->tip_mode;
        $this->tipLech = $automat->tip_lech;
        $this->tipOpponent = $automat->tip_opponent;
        $this->minutesBefore = $automat->minutes_before;
        $this->active = $automat->active;
        $this->loadSquadRules($automat);
        $this->squadPriority = array_values(array_map('intval', $automat->squad_priority ?? []));
    }

    private function loadSquadRules(Automat $automat): void
    {
        $this->squadOrder = $automat->setOrder();
        $this->squadRules = collect($this->squadOrder)->mapWithKeys(fn (string $set) => [$set => $automat->rule($set)])->all();
    }

    /** Rozgrywki wyżej: wybierają zawodników wcześniej. */
    public function raiseSet(int $index): void
    {
        if ($index > 0 && isset($this->squadOrder[$index])) {
            [$this->squadOrder[$index - 1], $this->squadOrder[$index]] = [$this->squadOrder[$index], $this->squadOrder[$index - 1]];
            $this->autosaveSquad();
        }
    }

    public function save(): void
    {
        $automat = $this->editId ? Automat::findOrFail($this->editId) : null;

        $this->validate([
            'userId' => ['required', 'integer', 'exists:users,id', 'unique:automats,user_id'.($automat ? ','.$automat->id : '')],
            'tipMode' => ['required', 'in:'.implode(',', Automat::MODES)],
            'tipLech' => ['required', 'integer', 'min:0', 'max:'.TipRules::MAX_GOALS],
            'tipOpponent' => ['required', 'integer', 'min:0', 'max:'.TipRules::MAX_GOALS],
            'minutesBefore' => ['required', 'integer', 'min:5', 'max:720'],
            'squadRules' => ['array'],
            'squadRules.*.strategy' => ['required', 'in:'.implode(',', Automat::SQUAD_STRATEGIES)],
            'squadRules.*.count' => ['required', 'integer', 'min:0', 'max:'.Designation::value('max_players')],
            'squadRules.*.bot' => ['required', 'in:'.implode(',', [Automat::SQUAD_SAME, ...Automat::SQUAD_STRATEGIES])],
            'squadOrder' => ['array'],
            'squadOrder.*' => ['in:'.implode(',', [...Questions::sets(), Automat::FRIENDLY])],
            'squadPriority' => ['array'],
            'squadPriority.*' => ['integer', 'exists:lech_players,id'],
        ], [], [
            'userId' => __('Team'), 'tipLech' => config('club.short_name'), 'tipOpponent' => __('Opponent'),
            'minutesBefore' => __('Minutes before kickoff'),
        ]);

        $automat ??= new Automat;
        $data = [
            'user_id' => (int) $this->userId,
            'tip_mode' => $this->tipMode,
            'tip_lech' => $this->tipLech,
            'tip_opponent' => $this->tipOpponent,
            'minutes_before' => $this->minutesBefore,
            'active' => $this->active,
        ] + $this->squadData();
        $automat->fill($data)->save();
        unset($this->squadPanel);

        $user = $automat->user()->first();
        Audit::log('automats.saved', $user, [], $data, $user?->team_name ?: $user?->name);
        $this->cancel();
        unset($this->automats);
        $this->dispatch('ui-toast', text: __('Saved.'), variant: 'success');
    }

    public function toggle(int $id): void
    {
        $automat = Automat::findOrFail($id);
        $automat->update(['active' => ! $automat->active]);
        unset($this->automats);
    }

    public function cancel(): void
    {
        $this->reset('editId', 'userId', 'search', 'tipMode', 'tipLech', 'tipOpponent', 'minutesBefore', 'active', 'squadRules', 'squadOrder', 'squadPriority', 'squadSavedAt');
        $this->resetValidation();
    }

    /** Zdejmuje automat: zespół zostaje jako zwykły gracz (bez typów w kolejnych kolejkach). */
    public function delete(int $id): void
    {
        $automat = Automat::with('user')->findOrFail($id);
        Audit::log('automats.deleted', $automat->user, [], [], $automat->user->team_name);
        $automat->delete();
        unset($this->automats);
        $this->dispatch('ui-toast', text: __('Deleted.'), variant: 'success');
    }
}; ?>

<div class="flex h-full w-full flex-1 flex-col gap-6">
    {{-- Baner (2.12.2026): ile automatów, ile włączonych i ile zagrało już najbliższą kolejkę --}}
    @php
        $nextMd = $this->nextMatchday;
        $activeCount = $this->automats->where('active', true)->count();
        $playedNext = $nextMd ? $this->automats->where('active', true)->where('last_matchday_id', $nextMd->id)->count() : 0;
    @endphp
    <x-admin-hero :title="__('Automats')" icon="cpu-chip"
        :subtitle="__('Teams that play by themselves before each match: a tip, a squad and answers to questions. Other players see them as ordinary teams.')">
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <x-admin-hero-stat :label="__('Automats')" :value="$this->automats->count()" />
            <x-admin-hero-stat :label="__('Active')" :value="$activeCount" tone="good" />
            <x-admin-hero-stat :label="__('Played the next matchday')" :value="$nextMd ? $playedNext . ' / ' . $activeCount : '—'"
                :percent="$nextMd && $activeCount ? $playedNext * 100 / $activeCount : null" />
            <x-admin-hero-stat :label="__('Next kickoff')" :value="$nextMd?->kickoff_at?->translatedFormat('j M, H:i') ?? '—'" />
        </div>
        <div>
            <button type="button" wire:click="add"
                class="inline-flex items-center gap-1.5 rounded-xl bg-(--club-accent) px-3 py-2 text-sm font-bold text-(--club-deep) transition hover:brightness-105">
                <x-ui.icon name="plus" variant="mini" class="size-4" />{{ __('Add an automat') }}
            </button>
        </div>
    </x-admin-hero>

    {{-- Wspólne zasady automatów --}}
    <div class="grid gap-3 md:grid-cols-3">
        @foreach ([
            ['pencil-square', __('Tip'), __('A fixed score or the most common tip of the players at that moment. A tie in the vote goes to the score better for Lech, with no tips it is 1:0.')],
            ['user-group', __('Squad'), __('A strategy for each competition and for a match against a bot, up to :count players. Under Squad you see the players for the next matchday and can change them.', ['count' => \App\Support\Designation::value('max_players')])],
            ['question-mark-circle', __('Questions'), __('The most common answers of the players: the two with the strongest agreement as attack, the next two as defence.')],
        ] as [$icon, $title, $text])
            <div class="rounded-2xl border border-ui-line bg-ui-surface p-4">
                <div class="flex items-center gap-2 font-semibold"><x-ui.icon :name="$icon" variant="mini" class="text-club" />{{ $title }}</div>
                <p class="mt-1 text-sm text-ui-muted">{{ $text }}</p>
            </div>
        @endforeach
    </div>

    @if ($editId !== null)
        <form wire:submit="save" class="space-y-5 rounded-2xl border border-club/40 bg-ui-surface p-5 shadow-sm" x-on:keydown.escape="$wire.cancel()">
            {{-- Drużyna: wyszukiwanie po nazwie albo e-mailu, podpowiedzi na żywo --}}
            <div>
                <p class="mb-1 text-sm font-semibold">{{ __('Team') }}</p>
                @if ($picked = $this->picked)
                    <div class="flex items-center gap-3 rounded-xl border border-club/40 bg-club/5 px-3 py-2.5">
                        <x-ui.icon name="cpu-chip" variant="mini" class="shrink-0 text-club" />
                        <span class="min-w-0 flex-1 truncate"><b>{{ $picked->team_name ?: $picked->name }}</b> <span class="text-ui-muted">({{ $picked->email }})</span></span>
                        @if (! $editId)
                            <button type="button" wire:click="unpick" class="text-sm font-semibold text-club hover:underline">{{ __('Change') }}</button>
                        @endif
                    </div>
                @else
                    <div class="relative" x-data="{ open: true }" x-on:click.outside="open = false">
                        <x-ui.input wire:model.live.debounce.250ms="search" icon="magnifying-glass" :placeholder="__('Type the team name or email')"
                            autocomplete="off" x-on:focus="open = true" x-on:input="open = true" />
                        @if (mb_strlen(trim($search)) >= 2)
                            <div x-show="open" class="absolute inset-x-0 top-full z-20 mt-1 overflow-hidden rounded-xl border border-ui-line bg-ui-surface shadow-lg">
                                @forelse ($this->matches as $match)
                                    <button type="button" wire:key="match-{{ $match->id }}" wire:click="pick({{ $match->id }})"
                                        class="flex w-full items-center gap-2 px-3 py-2.5 text-left text-sm transition hover:bg-ui-raised">
                                        <span class="truncate"><b>{{ $match->team_name ?: $match->name }}</b> <span class="text-ui-muted">({{ $match->email }})</span></span>
                                    </button>
                                @empty
                                    <p class="px-3 py-2.5 text-sm text-ui-muted">{{ __('No team found.') }}</p>
                                @endforelse
                            </div>
                        @endif
                    </div>
                @endif
                <x-ui.error name="userId" />
            </div>

            <div class="grid gap-5 lg:grid-cols-[1fr_16rem]">
                <div>
                    <p class="mb-2 text-sm font-semibold">{{ __('Tip') }}</p>
                    <x-ui.segmented wire:model.live="tipMode" :options="['popular' => __('Most common tip'), 'fixed' => __('Fixed score')]" class="max-w-md" />
                    @if ($tipMode === 'fixed')
                        <div class="mt-3 flex items-center gap-2">
                            <span class="text-sm font-semibold">{{ config('club.short_name') }}</span>
                            <x-ui.input wire:model="tipLech" type="number" min="0" max="{{ \App\Support\TipRules::MAX_GOALS }}" class="w-20" />
                            <span class="font-display text-xl font-bold">:</span>
                            <x-ui.input wire:model="tipOpponent" type="number" min="0" max="{{ \App\Support\TipRules::MAX_GOALS }}" class="w-20" />
                            <span class="text-sm font-semibold">{{ __('Opponent') }}</span>
                        </div>
                    @else
                        <p class="mt-2 text-xs text-ui-muted">{{ __('Counted at the moment the automat plays, without other automats.') }}</p>
                    @endif
                </div>
                <div class="space-y-3">
                    <x-ui.input wire:model="minutesBefore" type="number" min="5" max="720" :label="__('Minutes before kickoff')" :suffix="__('min')" />
                    <x-ui.switch wire:model="active" :label="__('Active')" />
                </div>
            </div>

            {{-- Strategia składu: w każdych rozgrywkach, na mecz z botem i własna kolejność --}}
            @php
                $strategies = \App\Models\Automat::strategyLabels();
            @endphp
            <div class="space-y-3 border-t border-ui-line pt-5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p class="text-sm font-semibold">{{ __('Squad') }}</p>
                    @if ($editId)
                        {{-- Autozapis (16.12.2026): każda zmiana w składzie zapisuje się od razu --}}
                        <span class="text-xs text-ui-muted">
                            <span wire:loading wire:target="squadRules, sortSet, sortPriority, raiseSet, addPriority, removePriority, raisePriority">{{ __('Saving…') }}</span>
                            <span wire:loading.remove wire:target="squadRules, sortSet, sortPriority, raiseSet, addPriority, removePriority, raisePriority" class="inline-flex items-center gap-1">
                                <x-ui.icon name="check-circle" variant="micro" class="text-good" />{{ $squadSavedAt ? __('Saved at :time', ['time' => $squadSavedAt]) : __('Changes save automatically') }}
                            </span>
                        </span>
                    @endif
                </div>
                <p class="text-xs text-ui-muted">{{ __('Competitions pick players from the top: the first one chooses from all free players, the next ones from the rest. A player plays in one competition only.') }} {{ __('Drag the rows to change the order.') }}</p>
                <div class="overflow-hidden rounded-xl border border-ui-line">
                    <div class="hidden grid-cols-[2.5rem_1fr_12rem_6rem_12rem] gap-3 bg-ui-raised/50 px-3 py-2 text-[11px] font-semibold uppercase tracking-wide text-ui-muted md:grid">
                        <span></span><span>{{ __('Competition') }}</span><span>{{ __('Strategy') }}</span><span>{{ __('Number of players') }}</span><span>{{ __('Against a bot') }}</span>
                    </div>
                    <div wire:sort="sortSet">
                    @foreach ($squadOrder as $index => $set)
                        <div wire:key="rule-{{ $set }}" wire:sort:item="{{ $set }}" class="grid grid-cols-[2.5rem_1fr] items-center gap-3 border-t border-ui-line bg-ui-surface px-3 py-2.5 first:border-t-0 md:grid-cols-[2.5rem_1fr_12rem_6rem_12rem]">
                            <span wire:sort:handle class="flex cursor-grab items-center gap-1 active:cursor-grabbing" title="{{ __('Drag to change the order') }}">
                                <x-ui.icon name="bars-3" variant="micro" class="text-ui-muted" />
                                <b class="w-4 text-center tabular-nums text-club">{{ $index + 1 }}</b>
                            </span>
                            @if ($set === \App\Models\Automat::FRIENDLY)
                                {{-- Sparingi (16.12.2026): przy kilku meczach zawodnicy po kolei do rywali od najsilniejszego --}}
                                <span class="min-w-0">
                                    <span class="block font-semibold">{{ __('Friendlies') }}</span>
                                    <span class="block text-xs text-ui-muted">{{ __('Several friendlies: players go in turn to the rivals, from the strongest.') }}</span>
                                </span>
                            @else
                                <span class="font-semibold">{{ \App\Support\Questions::setLabel($set) }}</span>
                            @endif
                            <div class="col-span-2 grid grid-cols-[1fr_5rem_1fr] gap-2 md:col-span-3 md:grid-cols-[12rem_6rem_12rem] md:gap-3">
                                <x-ui.select wire:model.live="squadRules.{{ $set }}.strategy" :aria-label="__('Strategy')">
                                    @foreach ($strategies as $value => $label)
                                        <x-ui.select.option :value="$value">{{ $label }}</x-ui.select.option>
                                    @endforeach
                                </x-ui.select>
                                <x-ui.input type="number" min="0" max="{{ \App\Support\Designation::value('max_players') }}"  wire:model.live.debounce.600ms="squadRules.{{ $set }}.count" :aria-label="__('Number of players')" />
                                <x-ui.select wire:model.live="squadRules.{{ $set }}.bot" :aria-label="__('Against a bot')">
                                    <x-ui.select.option value="same">{{ __('As in the competition') }}</x-ui.select.option>
                                    @foreach ($strategies as $value => $label)
                                        <x-ui.select.option :value="$value">{{ $label }}</x-ui.select.option>
                                    @endforeach
                                </x-ui.select>
                            </div>
                        </div>
                    @endforeach
                    </div>
                </div>
                <x-ui.error name="squadRules.*" />
                <div class="rounded-xl bg-ui-raised/50 p-3">
                    <p class="text-xs font-semibold uppercase tracking-wide text-ui-muted">{{ __('Own order') }}</p>
                    <p class="mb-2 text-xs text-ui-muted">{{ __('Used by the Own order strategy. Players from the top, the rest by experience. Resting and unavailable players are skipped.') }}</p>
                    <div class="flex flex-wrap items-center gap-2">
                        <div wire:sort="sortPriority" class="contents">
                        @foreach ($squadPriority as $index => $playerId)
                            @if ($player = $this->squadPlayers[$playerId] ?? null)
                                <span wire:key="prio-{{ $playerId }}" wire:sort:item="{{ $playerId }}" class="flex cursor-grab items-center gap-1 rounded-full border border-ui-line bg-ui-surface py-1 pe-1 ps-2.5 text-sm active:cursor-grabbing">
                                    <b class="tabular-nums text-club">{{ $index + 1 }}.</b> {{ $player->name }}
                                    @if ($index > 0)
                                        <button type="button" wire:sort:ignore wire:click="raisePriority({{ $index }})" class="grid size-6 place-items-center rounded-full text-ui-muted hover:bg-ui-raised" aria-label="{{ __('Move up') }}"><x-ui.icon name="chevron-left" variant="micro" /></button>
                                    @endif
                                    <button type="button" wire:sort:ignore wire:click="removePriority({{ $index }})" class="grid size-6 place-items-center rounded-full text-ui-muted hover:bg-ui-raised" aria-label="{{ __('Delete') }}"><x-ui.icon name="x-mark" variant="micro" /></button>
                                </span>
                            @endif
                        @endforeach
                        </div>
                        <select x-on:change="if ($event.target.value) { $wire.addPriority(Number($event.target.value)); $event.target.value = '' }"
                            class="h-9 rounded-full border border-ui-line bg-ui-surface px-3 text-sm text-ui-ink">
                            <option value="">{{ __('Add a player') }}</option>
                            @foreach ($this->squadPlayers as $player)
                                @unless (in_array($player->id, $squadPriority, true))
                                    <option value="{{ $player->id }}">{{ $player->name }} ({{ $player->position->label() }})</option>
                                @endunless
                            @endforeach
                        </select>
                    </div>
                </div>
            </div>

            <div class="flex justify-end gap-2">
                <x-ui.btn variant="ghost" type="button" wire:click="cancel">{{ __('Cancel') }}</x-ui.btn>
                <x-ui.btn variant="primary" type="submit">{{ __('Save') }}</x-ui.btn>
            </div>
        </form>
    @endif

    @if ($this->automats->isEmpty())
        <x-ui.callout icon="information-circle">{{ __('No automats yet.') }}</x-ui.callout>
    @else
        @php
            $next = $this->nextMatchday;
            $popular = $this->popularTip;
        @endphp
        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            @foreach ($this->automats as $automat)
                @php
                    $tip = $automat->tip_mode === 'fixed' ? [$automat->tip_lech, $automat->tip_opponent] : $popular;
                    $playsAt = $next?->kickoff_at->copy()->subMinutes($automat->minutes_before);
                    $done = $next && $automat->last_matchday_id === $next->id;
                @endphp
                <div wire:key="automat-{{ $automat->id }}" @class(['overflow-hidden rounded-2xl border bg-ui-surface shadow-sm transition', 'border-ui-line' => $automat->active, 'border-dashed border-ui-line opacity-60' => ! $automat->active])>
                    <div class="flex items-start gap-3 p-4">
                        <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-club/10 text-club"><x-ui.icon name="cpu-chip" variant="mini" /></span>
                        <div class="min-w-0 flex-1">
                            <a href="{{ route('team.show', $automat->user_id) }}" wire:navigate class="block truncate font-semibold hover:underline">{{ $automat->user->team_name ?: $automat->user->name }}</a>
                            <p class="truncate text-xs text-ui-muted">{{ $automat->user->email }}</p>
                        </div>
                        <x-ui.switch wire:click="toggle({{ $automat->id }})" :checked="$automat->active" :aria-label="__('Active')" />
                    </div>
                    <div class="grid grid-cols-2 gap-px border-t border-ui-line bg-ui-line text-sm">
                        <div class="bg-ui-surface px-4 py-2.5">
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-ui-muted">{{ $automat->tip_mode === 'fixed' ? __('Fixed score') : __('Most common tip') }}</p>
                            {{-- Typ zapisany jako Lech:rywal, pokazany jako gospodarz:gość najbliższej kolejki --}}
                            <p class="font-display text-lg font-bold tabular-nums">{{ $tip ? ($next ? $next->orderScore($tip[0], $tip[1]) : $tip[0].':'.$tip[1]) : '—' }}</p>
                        </div>
                        <div class="bg-ui-surface px-4 py-2.5">
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-ui-muted">{{ __(':minutes min before kickoff', ['minutes' => $automat->minutes_before]) }}</p>
                            <p class="font-semibold tabular-nums">
                                @if ($done)
                                    <span class="text-green-600 dark:text-green-400">{{ __('Played at :time', ['time' => $automat->last_run_at?->format('H:i')]) }}</span>
                                @elseif ($playsAt)
                                    {{ $playsAt->format('d.m, H:i') }}
                                @else
                                    —
                                @endif
                            </p>
                        </div>
                    </div>
                    {{-- Z kim gra w najbliższej kolejce: rozgrywki i sparingi (od najsilniejszego rywala) --}}
                    @if ($next)
                        <div class="space-y-1 border-t border-ui-line px-4 py-2.5 text-sm">
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-ui-muted">{{ __('Rivals in matchday :number', ['number' => $next->number]) }}</p>
                            @forelse ($this->rivals[$automat->id] ?? [] as $rival)
                                {{-- Siła składu na tego rywala (doświadczenie i forma wystawionych), po kliknięciu sam skład --}}
                                <div x-data="{ open: false }" wire:key="riv-{{ $automat->id }}-{{ $loop->index }}">
                                    <button type="button" x-on:click="open = ! open" class="flex w-full items-center gap-2 rounded-md py-0.5 text-left hover:bg-ui-raised/60" x-bind:aria-expanded="open">
                                        <span @class(['shrink-0 rounded px-1.5 text-[11px] font-bold uppercase tracking-wide', 'bg-fuchsia-100 text-fuchsia-800 dark:bg-fuchsia-500/20 dark:text-fuchsia-200' => $rival['friendly'], 'bg-ui-raised text-ui-muted' => ! $rival['friendly']])>{{ $rival['label'] }}</span>
                                        <span @class(['min-w-0 flex-1 truncate text-right font-medium', 'italic text-ui-muted' => $rival['bot']])>{{ $rival['name'] }}</span>
                                        <span class="flex shrink-0 items-center gap-1.5 text-xs tabular-nums text-ui-muted" title="{{ __('Squad') }}: {{ count($rival['players']) }} · {{ __('Exp.') }} · {{ __('Form') }}">
                                            <span class="inline-flex items-center gap-0.5"><x-ui.icon name="user-group" variant="micro" class="size-3" />{{ count($rival['players']) }}</span>
                                            <span class="inline-flex items-center gap-0.5"><x-ui.icon name="star" variant="micro" class="size-3" />{{ \App\Support\ClubStats::experience($rival['experience']) }}</span>
                                            <span class="inline-flex items-center gap-0.5"><x-ui.icon name="fire" variant="micro" class="size-3" />{{ \App\Support\ClubStats::experience($rival['form']) }}</span>
                                            <x-ui.icon name="chevron-down" variant="micro" class="size-3 transition" x-bind:class="open && 'rotate-180'" />
                                        </span>
                                    </button>
                                    <div x-show="open" x-collapse x-cloak class="mb-1.5 mt-1 rounded-lg bg-ui-raised/50 px-2.5 py-1.5 text-xs">
                                        @forelse ($rival['players'] as $player)
                                            <p class="-mx-1 flex items-baseline justify-between gap-2 rounded px-1 py-0.5 transition-colors hover:bg-ui-raised">
                                                <span class="min-w-0 truncate"><b class="me-1 text-ui-muted">{{ $player['position'] }}</b>{{ $player['name'] }}</span>
                                                <span class="shrink-0 tabular-nums text-ui-muted">★ {{ \App\Support\ClubStats::experience($player['experience']) }} · 🔥 {{ \App\Support\ClubStats::experience($player['form']) }}</span>
                                            </p>
                                        @empty
                                            <p class="text-ui-muted">{{ __('No squad') }}</p>
                                        @endforelse
                                        @if ($rival['manual'])
                                            <p class="mt-1 text-[11px] font-semibold text-club">{{ __('Squad changed by hand') }}</p>
                                        @endif
                                    </div>
                                </div>
                            @empty
                                <p class="text-ui-muted">—</p>
                            @endforelse
                        </div>
                    @endif
                    <div class="flex justify-end gap-1 border-t border-ui-line px-2 py-1.5">
                        <x-ui.btn variant="ghost" size="sm" icon="user-group" wire:click="openSquad({{ $automat->id }})" @class(['text-club' => $squadId === $automat->id])>{{ __('Squad') }}</x-ui.btn>
                        <x-ui.btn variant="ghost" size="sm" icon="pencil" wire:click="edit({{ $automat->id }})">{{ __('Edit') }}</x-ui.btn>
                        <x-ui.btn variant="ghost" size="sm" icon="trash" wire:click="delete({{ $automat->id }})" wire:confirm="{{ __('Remove the automat? The team stays as an ordinary player.') }}" :aria-label="__('Delete')" />
                    </div>
                </div>
            @endforeach
        </div>
        {{-- Podgląd składu otwartego automatu na najbliższą kolejkę, z ręczną poprawką --}}
        @if ($squadId !== null)
            @if ($panel = $this->squadPanel)
                @php
                    $squadAutomat = $panel['automat'];
                    $taken = array_merge(...array_values($squadDraft ?: [[]]));
                    $strategies = \App\Models\Automat::strategyLabels();
                @endphp
                <section class="overflow-hidden rounded-2xl border border-club/40 bg-ui-surface shadow-sm">
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-ui-line px-5 py-3">
                        <div>
                            <p class="font-semibold">{{ __('Squad for matchday :number', ['number' => $next->number]) }}: {{ $squadAutomat->user->team_name ?: $squadAutomat->user->name }}</p>
                            <p class="text-xs text-ui-muted">{{ __('Resting and unavailable players are left out. Changes count only for this matchday.') }}</p>
                        </div>
                        <button type="button" wire:click="openSquad({{ $squadAutomat->id }})" class="grid size-8 place-items-center rounded-full text-ui-muted hover:bg-ui-raised" aria-label="{{ __('Close') }}"><x-ui.icon name="x-mark" variant="mini" /></button>
                    </div>
                    @if ($panel['plan'] === [])
                        <p class="px-5 py-4 text-sm text-ui-muted">{{ __('This team plays no competition in this matchday.') }}</p>
                    @else
                        <div class="divide-y divide-ui-line">
                            @foreach ($panel['plan'] as $set => $row)
                                <div wire:key="plan-{{ $set }}" class="grid gap-3 px-5 py-4 lg:grid-cols-[16rem_1fr]">
                                    <div>
                                        <p class="font-semibold">{{ $row['label'] }}</p>
                                        <p class="mt-0.5 text-xs text-ui-muted">
                                            {{ $row['opponents'] !== [] ? __('Against :teams', ['teams' => implode(', ', $row['opponents'])]) : __('No duel in this round') }}
                                        </p>
                                        <div class="mt-1.5 flex flex-wrap gap-1">
                                            @if ($row['bot'])<x-ui.badge size="sm" color="zinc" icon="cpu-chip">{{ __('Bot') }}</x-ui.badge>@endif
                                            @if ($row['manual'])
                                                <x-ui.badge size="sm" color="amber" icon="pencil">{{ __('Set by hand') }}</x-ui.badge>
                                            @else
                                                <x-ui.badge size="sm" color="blue">{{ $strategies[$row['strategy']] ?? $row['strategy'] }}</x-ui.badge>
                                            @endif
                                        </div>
                                    </div>
                                    <div class="flex flex-wrap items-center gap-2">
                                        @foreach ($squadDraft[$set] ?? [] as $index => $playerId)
                                            @if ($player = $this->squadPlayers[$playerId] ?? null)
                                                <span wire:key="pick-{{ $set }}-{{ $playerId }}" class="flex items-center gap-1 rounded-full bg-club/10 py-1 pe-1 ps-2.5 text-sm font-medium">
                                                    {{ $player->name }} <span class="text-xs text-ui-muted">{{ $player->position->label() }}</span>
                                                    <button type="button" wire:click="removeFromSquad('{{ $set }}', {{ $index }})" class="grid size-6 place-items-center rounded-full text-ui-muted hover:bg-ui-raised" aria-label="{{ __('Delete') }}"><x-ui.icon name="x-mark" variant="micro" /></button>
                                                </span>
                                            @endif
                                        @endforeach
                                        @if (count($squadDraft[$set] ?? []) < $panel['max'])
                                            <select x-on:change="if ($event.target.value) { $wire.addToSquad(@js($set), Number($event.target.value)); $event.target.value = '' }"
                                                class="h-9 rounded-full border border-dashed border-ui-line bg-ui-surface px-3 text-sm text-ui-ink">
                                                <option value="">{{ __('Add a player') }} ({{ count($squadDraft[$set] ?? []) }}/{{ $panel['max'] }})</option>
                                                @foreach ($panel['free'] as $playerId)
                                                    @if (! in_array($playerId, $taken, true) && ($player = $this->squadPlayers[$playerId] ?? null))
                                                        <option value="{{ $playerId }}">{{ $player->name }} ({{ $player->position->label() }})</option>
                                                    @endif
                                                @endforeach
                                            </select>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                        <div class="flex flex-wrap justify-end gap-2 border-t border-ui-line px-5 py-3">
                            @if (($squadAutomat->squad_override['matchday_id'] ?? null) === $next->id)
                                <x-ui.btn variant="ghost" icon="arrow-path" wire:click="resetSquad">{{ __('Back to the strategy') }}</x-ui.btn>
                            @endif
                            <x-ui.btn variant="primary" wire:click="saveSquad">{{ __('Save the squad for this matchday') }}</x-ui.btn>
                        </div>
                    @endif
                </section>
            @else
                <x-ui.callout icon="information-circle">{{ __('No upcoming matchday yet.') }}</x-ui.callout>
            @endif
        @endif

        @if ($next)
            <p class="text-xs text-ui-muted">{{ __('Next matchday: :number, kickoff :date. The most common tip may still change until the automat plays.', ['number' => $next->number, 'date' => $next->kickoff_at->format('d.m, H:i')]) }}</p>
        @endif
    @endif
</div>
