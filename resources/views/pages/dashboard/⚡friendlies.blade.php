<?php

use App\Models\Friendly;
use App\Models\Matchday;
use App\Models\User;
use App\Support\Audit;
use App\Support\Friendlies;
use App\Support\FriendlyPairing;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Sparingi w panelu (11.12.2026, tylko Admin): najbliższa kolejka ze sparingami, lista zespołów graczy w kolejności listy
 * sezonu (bieżące wyniki) z liczbą wolnych miejsc na sparing, pulą i umówionymi sparingami, oraz ręczne umawianie
 * sparingu dwóch graczy albo gracza z botem (od razu przyjęty, obaj dostają powiadomienie) i odwoływanie przed gwizdkiem.
 */
new class extends Component {
    public ?int $homeId = null;

    /** Rywal: id gracza albo 0 = najlepszy wolny bot. */
    public ?int $awayId = null;

    public string $search = '';

    /** Sortowanie tabeli (13.12.2026): kolumna i kierunek. Domyślnie wariant A: najwięcej wolnych miejsc. */
    public string $sort = 'open';

    public string $dir = 'desc';

    /** Filtr: all, open (z wolnym miejscem), pool (w puli), arranged (z umówionym sparingiem). */
    public string $show = 'all';

    private const SORTS = ['auto', 'no', 'name', 'open', 'pool', 'friendlies', 'played'];

    /**
     * Gotowe kolejności (13.12.2026): A najwięcej wolnych miejsc, B lista sezonu, C najpierw drużyny bez sparingu
     * w kolejce (auto), potem najwięcej wolnych miejsc, potem lista sezonu.
     */
    private const ORDERS = ['a' => ['open', 'desc'], 'b' => ['no', 'asc'], 'c' => ['auto', 'asc']];

    public function order(string $variant): void
    {
        if (! isset(self::ORDERS[$variant])) {
            return;
        }
        [$this->sort, $this->dir] = self::ORDERS[$variant];
        unset($this->filtered);
    }

    /** Kliknięcie nagłówka: ta sama kolumna odwraca kierunek, inna sortuje od nowa (liczby malejąco). */
    public function sortBy(string $column): void
    {
        if (! in_array($column, self::SORTS, true)) {
            return;
        }
        if ($this->sort === $column) {
            $this->dir = $this->dir === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sort = $column;
            $this->dir = in_array($column, ['open', 'pool', 'friendlies', 'played'], true) ? 'desc' : 'asc';
        }
        unset($this->filtered);
    }

    public function render(): View
    {
        return $this->view()->title(__('Friendlies'));
    }

    /** Oglądana kolejka (13.12.2026): null = najbliższa otwarta, inna tylko do podglądu. */
    public ?int $matchdayId = null;

    /** Najbliższa kolejka, w której można umawiać sparingi (tylko w niej panel pozwala coś zmienić). */
    #[Computed]
    public function next(): ?Matchday
    {
        return Friendlies::nextMatchday();
    }

    #[Computed]
    public function matchday(): ?Matchday
    {
        $chosen = $this->matchdayId ? Matchday::find($this->matchdayId) : null;

        return $chosen ?? $this->next;
    }

    /** Czy oglądana kolejka jest tylko do podglądu (rozliczona albo już po pierwszym gwizdku). */
    #[Computed]
    public function readonly(): bool
    {
        return $this->matchday === null || $this->matchday->id !== $this->next?->id;
    }

    /**
     * Kolejki sezonu do wyboru: ze sparingami albo najbliższa, od najnowszej.
     *
     * @return \Illuminate\Support\Collection<int, Matchday>
     */
    #[Computed]
    public function matchdays(): \Illuminate\Support\Collection
    {
        $season = \App\Models\Season::current();
        if (! $season) {
            return collect();
        }

        return Matchday::where('season_id', $season->id)
            ->where(fn ($q) => $q->whereIn('id', Friendly::where('status', Friendly::ACCEPTED)->select('matchday_id'))->when($this->next, fn ($w) => $w->orWhere('id', $this->next->id)))
            ->orderByDesc('number')->get();
    }

    public function updatedMatchdayId(): void
    {
        $this->matchdayId = $this->matchdayId ?: null;
        unset($this->matchday, $this->readonly, $this->teams, $this->filtered);
    }

    /**
     * Zespoły graczy w kolejności listy sezonu: numer, gracz, wolne miejsca, pula, sparingi kolejki, powód blokady.
     *
     * @return list<array{no: int, user: User, open: int, pool: bool, friendlies: \Illuminate\Support\Collection<int, Friendly>, played: int, blocker: ?string}>
     */
    #[Computed]
    public function teams(): array
    {
        $md = $this->matchday;
        if (! $md) {
            return [];
        }
        $readonly = $this->readonly;
        $list = FriendlyPairing::rank($md->season_id);
        // Gracze z puli bez zespołu w sezonie (pula zostaje między sezonami, 13.12.2026): na końcu listy, gdy mają wolne miejsce.
        foreach (User::where('friendly_pool', true)->whereNotIn('id', array_keys($list))->orderBy('team_name')->pluck('id') as $id) {
            $list[(int) $id] = count($list) + 1;
        }
        $users = User::with('roles')->whereIn('id', array_keys($list))->get()->keyBy('id');
        $friendlies = Friendly::with(['challenger:id,name,team_name', 'opponent:id,name,team_name', 'opponentBot:id,name'])
            ->where('matchday_id', $md->id)->whereIn('status', $readonly ? [Friendly::ACCEPTED] : [Friendly::PENDING, Friendly::ACCEPTED])->get();
        // Rozegrane sparingi w lidze sparingowej sezonu (tabela sparingów).
        $played = [];
        foreach (Friendlies::ranking($md->season_id, null) as $row) {
            $played[$row['user']->id] = $row['played'];
        }

        $out = [];
        foreach ($list as $userId => $no) {
            $user = $users->get($userId);
            if (! $user) {
                continue;
            }
            // Podgląd innej kolejki: bez wolnych miejsc (liczą się tylko dla najbliższej), tylko drużyny ze sparingiem.
            $open = $readonly ? 0 : count(Friendlies::openSets($userId, $md));
            $theirs = $friendlies->filter(fn (Friendly $f) => in_array($userId, [(int) $f->challenger_id, (int) $f->opponent_id], true))->values();
            // Bez wolnego miejsca i bez sparingu w kolejce (np. gra we wszystkich czterech typach rozgrywek): ukryta.
            if ($open === 0 && $theirs->isEmpty()) {
                continue;
            }
            $out[] = [
                'no' => $no,
                'user' => $user,
                'open' => $open,
                'pool' => (bool) $user->friendly_pool,
                'friendlies' => $theirs,
                'played' => $played[$userId] ?? 0,
                'blocker' => $readonly ? null : Friendlies::blocker($user, $md),
            ];
        }

        return $out;
    }

    /** @return list<array{no: int, user: User, open: int, pool: bool, friendlies: \Illuminate\Support\Collection<int, Friendly>, played: int, blocker: ?string}> */
    #[Computed]
    public function filtered(): array
    {
        $q = mb_strtolower(trim($this->search));
        $rows = array_values(array_filter($this->teams, fn (array $t) => ($q === '' || str_contains(mb_strtolower(Friendlies::teamName($t['user'])), $q))
            && match ($this->show) {
                'open' => $t['open'] > 0,
                'pool' => $t['pool'],
                'arranged' => $t['friendlies']->isNotEmpty(),
                default => true,
            }));

        $key = fn (array $t) => match ($this->sort) {
            'name' => mb_strtolower(Friendlies::teamName($t['user'])),
            'open' => $t['open'],
            'pool' => (int) $t['pool'],
            'friendlies' => $t['friendlies']->count(),
            'played' => $t['played'],
            'no' => $t['no'],
            default => [$t['friendlies']->isEmpty() ? 0 : 1, -$t['open'], $t['no']],
        };
        usort($rows, fn (array $a, array $b) => ($this->dir === 'desc' ? $key($b) <=> $key($a) : $key($a) <=> $key($b)) ?: $a['no'] <=> $b['no']);

        return $rows;
    }

    /** Umawia sparing: dwóch graczy (od razu przyjęty) albo gracz z najlepszym wolnym botem. */
    public function arrange(): void
    {
        abort_unless(auth()->user()?->hasRole('Admin'), 403);
        $md = $this->next;
        $home = $this->homeId ? User::find($this->homeId) : null;
        if (! $md || ! $home || $this->awayId === null) {
            $this->dispatch('ui-toast', text: __('Choose both teams.'), variant: 'danger');

            return;
        }

        try {
            if ($this->awayId === 0) {
                $friendly = FriendlyPairing::withBot($home, $md);
                if (! $friendly) {
                    throw new DomainException(__('No bot with a free slot, or the team has no room.'));
                }
                $friendly->update(['origin' => Friendly::ORIGIN_ADMIN]);
            } else {
                $away = User::findOrFail($this->awayId);
                $friendly = Friendlies::challenge($home, $md, $away, Friendly::ORIGIN_ADMIN);
                if ($friendly->status === Friendly::PENDING) {
                    Friendlies::accept($friendly, $away);
                    Friendlies::notifyAssigned($away, $friendly->refresh());
                }
                Friendlies::notifyAssigned($home, $friendly);
            }
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', text: $e->getMessage(), variant: 'danger');

            return;
        }

        Audit::log('friendlies.arranged', $home, [], ['friendly' => $friendly->id], $friendly->refresh()->loadMissing(['challenger', 'opponent', 'opponentBot'])->rivalName($home->id));
        $this->reset('homeId', 'awayId');
        unset($this->teams, $this->filtered);
        $this->dispatch('ui-toast', text: __('Friendly arranged.'), variant: 'success');
    }

    /** Dopisuje drużynę do puli sparingów albo ją z niej wypisuje (jak przycisk gracza na stronie Sparingi). */
    public function togglePool(int $userId): void
    {
        abort_unless(auth()->user()?->hasRole('Admin'), 403);
        $user = User::find($userId);
        if (! $user) {
            return;
        }
        $user->friendly_pool ? FriendlyPairing::leave($user) : FriendlyPairing::join($user);
        Audit::log($user->fresh()?->friendly_pool ? 'friendlies.pool_joined' : 'friendlies.pool_left', $user, [], []);
        unset($this->teams, $this->filtered);
        $this->dispatch('ui-toast', text: __('Friendly pool updated.'), variant: 'success');
    }

    /** Przydziela rywali wszystkim wolnym miejscom drużyn z puli od razu (zwykle robi to harmonogram 3 godziny przed meczem). */
    public function fillNow(): void
    {
        abort_unless(auth()->user()?->hasRole('Admin'), 403);
        $md = $this->next;
        if (! $md) {
            return;
        }
        $created = FriendlyPairing::fill($md);
        Audit::log('friendlies.filled', null, [], ['matchday' => $md->id, 'created' => $created]);
        unset($this->teams, $this->filtered);
        $this->dispatch('ui-toast', text: trans_choice(':n friendly arranged.|:n friendlies arranged.|:n friendlies arranged.', $created, ['n' => $created]), variant: 'success');
    }

    /** Odwołuje sparing przed gwizdkiem kolejki (nierozliczony). */
    public function cancelFriendly(int $id): void
    {
        abort_unless(auth()->user()?->hasRole('Admin'), 403);
        $friendly = Friendly::find($id);
        if (! $friendly || $friendly->settled_at !== null || ! $this->next || $friendly->matchday_id !== $this->next->id) {
            return;
        }
        $friendly->update(['status' => Friendly::CANCELLED]);
        Audit::log('friendlies.cancelled', $friendly->challenger, [], ['friendly' => $friendly->id]);
        unset($this->teams, $this->filtered);
        $this->dispatch('ui-toast', text: __('Friendly cancelled.'), variant: 'success');
    }

    public function updatedShow(): void
    {
        unset($this->filtered);
    }
}; ?>

@php
    $md = $this->matchday;
    $readonly = $this->readonly;
    $teams = $this->teams;
    $purple = \App\Support\CompetitionColors::style(Friendlies::COLORS);
    $arranged = collect($teams)->flatMap(fn ($t) => $t['friendlies'])->unique('id');
    $stats = [
        [__('Teams with a free slot'), collect($teams)->where('open', '>', 0)->count()],
        [__('Free slots'), collect($teams)->sum('open')],
        [__('In the pool'), collect($teams)->where('pool', true)->count()],
        [__('Arranged friendlies'), $arranged->where('status', Friendly::ACCEPTED)->count()],
    ];
    $fillAt = $md?->kickoff_at?->copy()->subMinutes(FriendlyPairing::BOT_MINUTES_BEFORE);
    $heads = [
        ['no', '#', 'end'],
        ['name', __('Team'), 'start'],
        ['open', __('Free slots'), 'center'],
        ['pool', __('Pool'), 'center'],
        ['played', __('Friendlies league'), 'center'],
        ['friendlies', __('Friendlies in this matchday'), 'start'],
    ];
@endphp

<div class="space-y-5">
    {{-- Nagłówek w barwach sparingów: kolejka, przydział z puli i liczby (13.12.2026) --}}
    <section class="comp-banner rounded-2xl p-5" style="{{ $purple }}">
        <div class="relative z-10 flex flex-col gap-4">
            <div>
                <p class="text-xs font-bold uppercase tracking-wider opacity-80">
                    @if ($md)
                        {{ __('Matchday :number', ['number' => $md->number]) }} · {{ __('kick-off :time', ['time' => $md->kickoff_at?->timezone(config('app.timezone'))->format('d.m H:i')]) }}
                        @if ($fillAt)
                            · {{ __('pool rivals assigned from :time', ['time' => $fillAt->timezone(config('app.timezone'))->format('d.m H:i')]) }}
                        @endif
                    @else
                        {{ __('No open matchday for friendlies.') }}
                    @endif
                </p>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h1 class="font-display text-3xl font-semibold uppercase leading-none">{{ __('Friendlies') }}</h1>
                    {{-- Wybór kolejki: najbliższa do zarządzania, pozostałe tylko do podglądu --}}
                    @if ($this->matchdays->isNotEmpty())
                        <select wire:model.live="matchdayId" class="h-10 rounded-xl border border-white/30 bg-black/30 px-3 text-sm font-semibold text-white">
                            @foreach ($this->matchdays as $option)
                                <option value="{{ $option->id === $this->next?->id ? '' : $option->id }}" class="text-zinc-900">
                                    {{ __('Matchday :number', ['number' => $option->number]) }}{{ $option->id === $this->next?->id ? ' · '.__('open') : ' · '.__('preview only') }}
                                </option>
                            @endforeach
                        </select>
                    @endif
                </div>
                @if ($readonly && $md)
                    <p class="mt-2 text-sm opacity-90">{{ __('Preview only: friendlies of this matchday cannot be changed.') }}</p>
                @endif
            </div>
            @if ($md && ! $readonly)
                <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                    @foreach ($stats as [$label, $value])
                        <div class="rounded-xl bg-black/25 px-3 py-2 ring-1 ring-white/15">
                            <b class="block font-display text-2xl tabular-nums leading-none">{{ $value }}</b>
                            <span class="text-[11px] font-semibold uppercase tracking-wide opacity-80">{{ $label }}</span>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </section>

    @if (! Friendlies::on())
        <x-ui.callout variant="warning">{{ __('Friendlies are turned off.') }}</x-ui.callout>
    @endif

    @if ($md && ! $readonly)
        {{-- Umawianie --}}
        <x-ui.card>
            <div class="flex flex-col gap-3">
                <x-ui.heading>{{ __('Arrange a friendly') }}</x-ui.heading>
                <div class="grid gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
                    <label class="flex flex-col gap-1 text-sm">
                        <span class="font-medium">{{ __('Team') }}</span>
                        <select wire:model.live="homeId" class="h-11 w-full rounded-xl border border-ui-line bg-ui-surface px-3 text-sm">
                            <option value="">—</option>
                            @foreach ($teams as $t)
                                @if ($t['open'] > 0)
                                    <option value="{{ $t['user']->id }}">#{{ $t['no'] }} {{ Friendlies::teamName($t['user']) }} ({{ $t['open'] }})</option>
                                @endif
                            @endforeach
                        </select>
                    </label>
                    <label class="flex flex-col gap-1 text-sm">
                        <span class="font-medium">{{ __('Rival') }}</span>
                        <select wire:model.live="awayId" class="h-11 w-full rounded-xl border border-ui-line bg-ui-surface px-3 text-sm">
                            <option value="">—</option>
                            <option value="0">{{ __('The best free bot') }}</option>
                            @foreach ($teams as $t)
                                @if ($t['open'] > 0 && $t['user']->id !== $homeId)
                                    <option value="{{ $t['user']->id }}">#{{ $t['no'] }} {{ Friendlies::teamName($t['user']) }} ({{ $t['open'] }})</option>
                                @endif
                            @endforeach
                        </select>
                    </label>
                    <button type="button" wire:click="arrange" class="comp-chip inline-flex h-11 items-center justify-center gap-2 rounded-xl px-5 text-sm font-bold" style="{{ $purple }}">
                        <x-ui.icon name="hand-raised" variant="mini" class="size-4" />{{ __('Arrange') }}
                    </button>
                </div>
                <x-ui.text class="text-xs">{{ __('The friendly is accepted at once and both teams get a notification. In brackets: free friendly slots in this matchday.') }}</x-ui.text>
                <x-ui.separator />
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <x-ui.text class="text-xs">{{ __('Assign rivals to all free slots of teams in the pool now, without waiting for the 3 hours before the match.') }}</x-ui.text>
                    <x-ui.button size="sm" variant="ghost" class="w-auto" wire:click="fillNow" wire:confirm="{{ __('Assign rivals to all free pool slots now?') }}">{{ __('Assign pool rivals now') }}</x-ui.button>
                </div>
            </div>
        </x-ui.card>
    @endif

    @if ($md)
        {{-- Zespoły: filtr, szukanie i sortowane kolumny --}}
        <x-ui.card>
            <div class="flex flex-col gap-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <x-ui.heading>{{ __('Teams') }} <span class="font-normal text-ui-muted">({{ count($this->filtered) }})</span></x-ui.heading>
                    <x-ui.input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Search')" class="max-w-xs" />
                </div>
                <div class="flex flex-wrap gap-1.5">
                    @foreach (['all' => __('All'), 'open' => __('With a free slot'), 'pool' => __('In the pool'), 'arranged' => __('With a friendly')] as $key => $label)
                        <button type="button" wire:click="$set('show', '{{ $key }}')" @class([
                            'rounded-full px-3 py-1.5 text-xs font-bold transition',
                            'comp-chip' => $show === $key,
                            'bg-ui-raised text-ui-muted hover:text-ui-ink' => $show !== $key,
                        ]) @if ($show === $key) style="{{ $purple }}" @endif>{{ $label }}</button>
                    @endforeach
                    <span class="ms-auto flex flex-wrap items-center gap-1.5">
                        <span class="text-xs text-ui-muted">{{ __('Order') }}:</span>
                        @foreach (['a' => ['open', 'desc', __('A: most free slots')], 'b' => ['no', 'asc', __('B: season list')], 'c' => ['auto', 'asc', __('C: no friendly first')]] as $key => [$by, $way, $label])
                            @php $on = $sort === $by && $dir === $way; @endphp
                            <button type="button" wire:click="order('{{ $key }}')" @class([
                                'rounded-full px-3 py-1.5 text-xs font-bold transition',
                                'comp-chip' => $on,
                                'bg-ui-raised text-ui-muted hover:text-ui-ink' => ! $on,
                            ]) @if ($on) style="{{ $purple }}" @endif>{{ $label }}</button>
                        @endforeach
                    </span>
                </div>
                <x-ui.table>
                    <x-ui.table.columns>
                        @foreach ($heads as [$key, $label, $align])
                            <x-ui.table.column :align="$align" sortable :sorted="$sort === $key" :direction="$dir" wire:click="sortBy('{{ $key }}')">{{ $label }}</x-ui.table.column>
                        @endforeach
                    </x-ui.table.columns>
                    <x-ui.table.rows>
                        @forelse ($this->filtered as $t)
                            <x-ui.table.row wire:key="fteam-{{ $t['user']->id }}">
                                <x-ui.table.cell align="end" class="tabular-nums text-ui-muted">{{ $t['no'] }}.</x-ui.table.cell>
                                <x-ui.table.cell>
                                    <span class="flex items-center gap-2">
                                        <x-crest :team="$t['user']" :size="20" />
                                        <a href="{{ route('team.show', $t['user']) }}" wire:navigate class="font-semibold hover:text-club hover:underline">{{ Friendlies::teamName($t['user']) }}</a>
                                    </span>
                                    @if ($t['blocker'] && $t['open'] === 0)
                                        <span class="mt-0.5 block text-[11px] text-ui-muted">{{ $t['blocker'] }}</span>
                                    @endif
                                </x-ui.table.cell>
                                <x-ui.table.cell align="center">
                                    <span @class(['inline-grid min-w-7 place-items-center rounded-full px-2 py-0.5 text-xs font-bold tabular-nums', 'comp-chip' => $t['open'] > 0, 'bg-ui-raised text-ui-muted' => $t['open'] === 0])
                                        @if ($t['open'] > 0) style="{{ $purple }}" @endif>{{ $t['open'] }}</span>
                                </x-ui.table.cell>
                                <x-ui.table.cell align="center">
                                    <button type="button" @disabled($readonly) wire:click="togglePool({{ $t['user']->id }})" wire:confirm="{{ $t['pool'] ? __('Remove :team from the friendly pool?', ['team' => Friendlies::teamName($t['user'])]) : __('Add :team to the friendly pool?', ['team' => Friendlies::teamName($t['user'])]) }}"
                                        class="mx-auto grid size-8 place-items-center rounded-lg hover:bg-ui-raised" title="{{ $t['pool'] ? __('Remove from the pool') : __('Add to the pool') }}">
                                        @if ($t['pool'])
                                            <x-ui.icon name="check-circle" variant="mini" class="size-5 text-emerald-500" />
                                        @else
                                            <x-ui.icon name="plus-circle" variant="mini" class="size-5 text-ui-muted" />
                                        @endif
                                    </button>
                                </x-ui.table.cell>
                                <x-ui.table.cell align="center" class="tabular-nums">{{ $t['played'] }}</x-ui.table.cell>
                                <x-ui.table.cell>
                                    <span class="flex flex-wrap gap-1.5">
                                        @foreach ($t['friendlies'] as $f)
                                            @php $score = $f->scoreFor($t['user']->id); @endphp
                                            <span class="comp-chip inline-flex items-center gap-1.5 rounded-lg px-2 py-0.5 text-xs font-semibold" style="{{ $purple }}" wire:key="ff-{{ $t['user']->id }}-{{ $f->id }}">
                                                @if ($score)
                                                    <b class="tabular-nums">{{ $score[0] }}:{{ $score[1] }}</b>
                                                @endif
                                                {{ $f->rivalName($t['user']->id) ?: __('Link for a friend') }}
                                                <span class="font-normal opacity-75">· {{ $f->status === Friendly::PENDING && ! $f->hasRival() ? __('waiting for someone to open the link') : $f->originLabel() }}</span>
                                                @if (! $readonly)
                                                    <button type="button" wire:click="cancelFriendly({{ $f->id }})" wire:confirm="{{ __('Cancel this friendly?') }}" class="opacity-75 hover:opacity-100" title="{{ __('Cancel') }}">×</button>
                                                @endif
                                            </span>
                                        @endforeach
                                    </span>
                                </x-ui.table.cell>
                            </x-ui.table.row>
                        @empty
                            <x-ui.table.row><x-ui.table.cell colspan="6" align="center" class="py-6 text-ui-muted">{{ __('No teams.') }}</x-ui.table.cell></x-ui.table.row>
                        @endforelse
                    </x-ui.table.rows>
                </x-ui.table>
            </div>
        </x-ui.card>
    @endif
</div>
