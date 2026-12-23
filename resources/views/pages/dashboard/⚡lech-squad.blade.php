<?php

use App\Enums\Permission;
use App\Enums\PlayerPosition;
use App\Enums\PlayerStatus;
use App\Models\LechPlayer;
use App\Support\Audit;
use App\Support\Departures;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Kadra Lecha: zawodnicy z pozycją, numerem, wychowankiem i statusem (zmiana statusu od razu z listy).
 * Statusy (19.12.2026): dostępny / niedostępny (powód i data powrotu w formularzu) / odszedł z klubu. Odejście przenosi
 * doświadczenie z klubów graczy do Hall of Fame („Weterani”, Support\Departures), pomyłkę cofa przycisk przy zawodniku.
 * Filtr statusu domyślnie pokazuje dostępnych.
 * Z tej kadry gracze desygnują zawodników do gry. Obok sumy dokonań z raportów meczów (mecze, skład, czas gry, gole,
 * asysty, samobóje, czyste konta, kartki, doświadczenie). Podgląd: season-list, zmiany: season-edit.
 */
new class extends Component {
    use \App\Livewire\Concerns\ImportsRoster;

    #[Url(except: '')]
    public string $search = '';

    #[Url(as: 'position', except: '')]
    public string $positionFilter = '';

    /** Filtr statusu: domyślnie dostępni, '' = wszyscy. */
    #[Url(as: 'status', except: 'available')]
    public string $statusFilter = 'available';

    /** id zawodnika => status (lista wyboru w tabeli zapisuje się od razu) */
    public array $statuses = [];

    // Formularz zawodnika
    public ?int $playerId = null;
    public string $name = '';
    public string $number = '';
    public string $position = 'midfielder';
    public bool $isAcademy = false;
    public string $status = 'available';
    public string $statusNote = '';
    public string $returnsOn = '';

    public ?int $deleteId = null;

    public ?int $undoId = null;

    /** Wiadomość do graczy przy cofnięciu odejścia (domyślny tekst, admin może go zmienić). */
    public string $undoMessage = '';

    /** Zawodnik czekający na potwierdzenie odejścia (23.12.2026) i powód odejścia z okna potwierdzenia. */
    public ?int $departId = null;
    public string $departNote = '';

    public function mount(): void
    {
        $this->loadStatuses();
    }

    public function render(): View
    {
        return $this->view()->title(__('Lech squad'));
    }

    private function loadStatuses(): void
    {
        $this->statuses = LechPlayer::pluck('status', 'id')->map(fn($s) => $s->value)->all();
    }

    /** Zawodnicy według pozycji (bramkarze pierwsi), numeru i nazwiska. */
    #[Computed]
    public function players()
    {
        $order = PlayerPosition::values();

        return LechPlayer::query()
            ->when(trim($this->search) !== '', fn($q) => $q->where('name', 'like', '%' . trim($this->search) . '%'))
            ->when(PlayerPosition::tryFrom($this->positionFilter), fn($q, $p) => $q->where('position', $p->value))
            ->when(PlayerStatus::tryFrom($this->statusFilter), fn($q, $s) => $q->where('status', $s->value))
            ->get()
            ->sortBy(fn($p) => [array_search($p->position->value, $order, true), $p->number ?? 999, $p->name])
            ->values();
    }

    /** Dorobek zawodników ze wszystkich raportów meczów (także archiwalnych), Support\MatchReport::playerTotals. */
    #[Computed]
    public function totals(): array
    {
        return \App\Support\MatchReport::playerTotals();
    }

    /** Forma: doświadczenie z ostatnich 10 meczów Lecha z raportem, Support\MatchReport::form. */
    #[Computed]
    public function formStats(): array
    {
        return \App\Support\MatchReport::form();
    }

    /** Liczba zawodników w każdym statusie (kafelki nad tabelą), '' = wszyscy. */
    #[Computed]
    public function statusCounts(): array
    {
        $counts = LechPlayer::selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all();

        return ['' => array_sum($counts)] + $counts;
    }

    /**
     * Zmiana statusu z listy albo z formularza. Odejście idzie przez Departures (punkty „Weteranów”), powrót
     * po odejściu to zwykła zmiana statusu: punkty w Hall of Fame zostają, zawodnik zbiera doświadczenie od zera.
     */
    private function applyStatus(LechPlayer $player, PlayerStatus $status, ?string $note = null, ?string $returnsOn = null): void
    {
        $old = $player->status;
        $note = filled($note) ? trim($note) : null;

        if ($status === PlayerStatus::Departed && $old !== PlayerStatus::Departed) {
            $departure = Departures::depart($player, $note);
            Audit::log('lech_player.status', null, ['status' => $old->label()], ['status' => $status->label(), 'veterans' => Departures::total($departure)], $player->name);

            return;
        }

        $player->update([
            'status' => $status,
            'status_note' => $status === PlayerStatus::Available ? null : $note,
            'returns_on' => $status === PlayerStatus::Unavailable && filled($returnsOn) ? $returnsOn : null,
        ]);

        if ($old !== $status) {
            Audit::log('lech_player.status', null, ['status' => $old->label()], ['status' => $status->label()], $player->name);
        }
    }

    /* ==================================================================
     | STATUS Z LISTY
     * ================================================================*/

    public function updatedStatuses(mixed $value, string $key): void
    {
        $this->authorizeEdit();

        $player = LechPlayer::findOrFail((int) $key);
        $status = PlayerStatus::from((string) $value);

        // Odejście dopiero po potwierdzeniu w oknie (punkty Weteranów i push idą od razu), lista wraca do starego statusu.
        if ($status === PlayerStatus::Departed && $player->status !== PlayerStatus::Departed) {
            $this->statuses[$player->id] = $player->status->value;
            $this->askDeparture($player, $player->status_note);

            return;
        }
        // Z listy bez powodu: niedostępny zachowuje dotychczasowy opis, powód i datę powrotu ustawia formularz.
        $this->applyStatus($player, $status, $player->status_note, $player->returns_on?->toDateString());

        unset($this->players, $this->statusCounts);
        $this->dispatch('ui-toast', variant: 'success', text: __('Status of :name: :status.', ['name' => $player->name, 'status' => $status->label()]));
    }

    /* ==================================================================
     | FORMULARZ ZAWODNIKA
     * ================================================================*/

    public function create(): void
    {
        $this->authorizeEdit();
        $this->resetForm();
        $this->dispatch('ui-sheet', name: 'player-form');
    }

    public function edit(int $id): void
    {
        $this->authorizeEdit();
        $player = LechPlayer::findOrFail($id);

        $this->resetValidation();
        $this->playerId = $player->id;
        $this->name = $player->name;
        $this->number = (string) ($player->number ?? '');
        $this->position = $player->position->value;
        $this->isAcademy = $player->is_academy;
        $this->status = $player->status->value;
        $this->statusNote = (string) $player->status_note;
        $this->returnsOn = (string) $player->returns_on?->toDateString();

        $this->dispatch('ui-sheet', name: 'player-form');
    }

    public function save(): void
    {
        $this->authorizeEdit();

        $this->name = trim($this->name);
        $this->validate([
            'name' => ['required', 'string', 'min:3', 'max:80', Rule::unique('lech_players', 'name')->ignore($this->playerId)],
            'number' => ['nullable', 'integer', 'min:1', 'max:99'],
            'position' => ['required', Rule::enum(PlayerPosition::class)],
            'status' => ['required', Rule::enum(PlayerStatus::class)],
            'statusNote' => ['nullable', 'string', 'max:120'],
            'returnsOn' => ['nullable', 'date'],
        ], [], [
            'name' => __('Name'),
            'number' => __('Number'),
            'position' => __('Position'),
            'status' => __('Status'),
            'statusNote' => __('Reason'),
            'returnsOn' => __('Back on'),
        ]);

        $player = $this->playerId ? LechPlayer::findOrFail($this->playerId) : new LechPlayer();
        $before = $player->exists ? $player->only(['name', 'number']) : [];

        $player->fill([
            'name' => $this->name,
            'number' => $this->number !== '' ? (int) $this->number : null,
            'position' => $this->position,
            'is_academy' => $this->isAcademy,
        ]);
        // Nowy zawodnik startuje jako dostępny, status ustawia applyStatus (odejście z punktami „Weteranów”).
        if (! $player->exists) {
            $player->status = PlayerStatus::Available;
        }
        $player->save();
        $target = PlayerStatus::from($this->status);
        // Odejście z formularza też wymaga potwierdzenia: zapisujemy resztę zmian, a status po potwierdzeniu w oknie.
        $departing = $target === PlayerStatus::Departed && $player->status !== PlayerStatus::Departed;
        if (! $departing) {
            $this->applyStatus($player, $target, $this->statusNote, $this->returnsOn);
        }
        $note = $this->statusNote;

        Audit::log($before === [] ? 'lech_player.created' : 'lech_player.updated', null, $before, $player->only(['name', 'number']), $player->name);

        $this->dispatch('ui-sheet', name: 'player-form', open: false);
        $this->resetForm();
        $this->loadStatuses();
        unset($this->players, $this->statusCounts);
        $this->dispatch('ui-toast', variant: 'success', text: __('Player saved.'));

        if ($departing) {
            $this->askDeparture($player, $note);
        }
    }

    /* ==================================================================
     | POTWIERDZENIE ODEJŚCIA (23.12.2026)
     * ================================================================*/

    private function askDeparture(LechPlayer $player, ?string $note): void
    {
        $this->departId = $player->id;
        $this->departNote = (string) $note;
        unset($this->departurePreview);
        $this->dispatch('ui-sheet', name: 'confirm-departure');
    }

    /**
     * Skutki odejścia, gdyby zawodnik odszedł teraz: ile klubów (gracze i boty) dostanie punkty Weteranów i ile razem.
     *
     * @return array{name: string, clubs: int, users: int, points: float}|null
     */
    #[Computed]
    public function departurePreview(): ?array
    {
        $player = $this->departId ? LechPlayer::find($this->departId) : null;
        if ($player === null) {
            return null;
        }

        $clubs = Departures::stintExperience(new \App\Models\LechPlayerDeparture(['lech_player_id' => $player->id, 'departed_at' => now()]));

        return [
            'name' => $player->name,
            'clubs' => count($clubs),
            'users' => count(array_filter(array_keys($clubs), fn (string $club) => $club[0] === 'u')),
            'points' => round(array_sum($clubs), 1),
        ];
    }

    public function confirmDeparture(): void
    {
        $this->authorizeEdit();
        $this->validate(['departNote' => ['nullable', 'string', 'max:120']], [], ['departNote' => __('Reason')]);
        $player = LechPlayer::findOrFail((int) $this->departId);

        $this->applyStatus($player, PlayerStatus::Departed, $this->departNote);

        $this->dispatch('ui-sheet', name: 'confirm-departure', open: false);
        $this->reset('departId', 'departNote');
        $this->loadStatuses();
        unset($this->players, $this->statusCounts);
        $this->dispatch('ui-toast', variant: 'success', text: __('Status of :name: :status.', ['name' => $player->name, 'status' => PlayerStatus::Departed->label()]));
    }

    public function resetForm(): void
    {
        $this->reset('playerId', 'name', 'number', 'position', 'isAcademy', 'status', 'statusNote', 'returnsOn');
        $this->resetValidation();
    }

    /* ==================================================================
     | COFNIĘCIE ODEJŚCIA (pomyłka)
     * ================================================================*/

    public function confirmUndo(int $id): void
    {
        $this->authorizeEdit();
        $player = LechPlayer::findOrFail($id);
        $this->undoId = $player->id;
        $this->undoMessage = __(':player does not leave :club after all: the transfer did not happen. We have undone his departure: the Veterans points for him have been removed from your Hall of Fame and his experience in your club is back as it was. Sorry for the confusion!', ['player' => $player->name]);
        $this->resetValidation();
        $this->dispatch('ui-sheet', name: 'undo-departure');
    }

    public function undoDeparture(): void
    {
        $this->authorizeEdit();
        $this->validate(['undoMessage' => ['required', 'string', 'min:10', 'max:2000']], [], ['undoMessage' => __('Message to the players')]);
        $player = LechPlayer::findOrFail((int) $this->undoId);

        // Gracze, którym zabieramy punkty, dostają od gry wiadomość z wyjaśnieniem (Wiadomości, z pushem).
        $notified = Departures::undo($player, auth()->user(), $this->undoMessage);
        if ($notified !== null) {
            Audit::log('lech_player.departure_undone', null, ['status' => PlayerStatus::Departed->label()], ['status' => PlayerStatus::Available->label(), 'notified' => $notified], $player->name);
            $this->dispatch('ui-toast', variant: 'success', text: __('Departure of :name undone. Players informed: :count.', ['name' => $player->name, 'count' => $notified]));
        }

        $this->dispatch('ui-sheet', name: 'undo-departure', open: false);
        $this->reset('undoId', 'undoMessage');
        $this->loadStatuses();
        unset($this->players, $this->statusCounts);
    }

    /* ==================================================================
     | USUWANIE
     * ================================================================*/

    public function confirmDelete(int $id): void
    {
        $this->authorizeEdit();
        $this->deleteId = LechPlayer::findOrFail($id)->id;
        $this->dispatch('ui-sheet', name: 'delete-player');
    }

    public function delete(): void
    {
        $this->authorizeEdit();
        $player = LechPlayer::findOrFail((int) $this->deleteId);

        $player->delete();
        Audit::log('lech_player.deleted', null, ['name' => $player->name], [], $player->name);

        $this->dispatch('ui-sheet', name: 'delete-player', open: false);
        $this->reset('deleteId');
        $this->loadStatuses();
        unset($this->players, $this->statusCounts);
        $this->dispatch('ui-toast', variant: 'success', text: __('Player deleted.'));
    }

    protected function importKind(): string
    {
        return 'squad';
    }

    protected function afterImport(): void
    {
        unset($this->players, $this->statusCounts, $this->totals);
        $this->loadStatuses();
    }

    private function authorizeEdit(): void
    {
        abort_unless(auth()->user()?->can(Permission::SeasonEdit->value), 403);
    }
}; ?>

<div class="flex h-full w-full flex-1 flex-col gap-6">
    {{-- Baner (2.12.2026): zawodnicy w statusach (kliknięcie ustawia filtr) i przycisk nowego zawodnika --}}
    <x-admin-hero :title="__('Lech squad')" icon="users" :subtitle="__('Lech players that players will designate for the matchday.')">
        {{-- Filtr statusu (19.12.2026): domyślnie dostępni, „Wszyscy” pokazuje całą kadrę razem z tymi, którzy odeszli --}}
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            @foreach (['' => __('All')] + collect(\App\Enums\PlayerStatus::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()])->all() as $value => $label)
                <button type="button" wire:click="$set('statusFilter', '{{ $value }}')" class="text-start">
                    <x-admin-hero-stat :label="$label" :value="$this->statusCounts[$value] ?? 0"
                        :class="'h-full transition hover:bg-white/[0.12]' . ($statusFilter === $value ? ' ring-2! ring-(--club-accent)!' : '')" />
                </button>
            @endforeach
        </div>
        @can(\App\Enums\Permission::SeasonEdit->value)
            <div class="flex flex-wrap gap-2"><button type="button" wire:click="create" class="inline-flex items-center gap-1.5 rounded-xl bg-(--club-accent) px-3 py-2 text-sm font-bold text-(--club-deep) transition hover:brightness-105"><x-ui.icon name="plus" variant="mini" class="size-4" />{{ __('New player') }}</button><button type="button" wire:click="openImport" class="inline-flex items-center gap-1.5 rounded-xl bg-white/10 px-3 py-2 text-sm font-semibold ring-1 ring-white/15 transition hover:bg-white/20"><x-ui.icon name="arrow-up-tray" variant="mini" class="size-4" />{{ __('Import') }}</button></div>
        @endcan
    </x-admin-hero>

    <div class="flex flex-col gap-3 rounded-2xl border border-ui-line bg-ui-surface p-3 sm:p-4">
        <div class="w-full sm:w-64">
            <x-ui.input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Search player...')" />
        </div>
        <x-ui.filter-pills model="positionFilter" :value="$positionFilter" :label="__('Position')" class="w-full"
            :options="['' => __('All positions')] + collect(\App\Enums\PlayerPosition::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()])->all()" />
    </div>

    @php
        // Sumy z raportów meczów: skrót kolumny i opis w podpowiedzi.
        $statCols = [
            'matches' => [__('M'), __('Matches')],
            'starts' => [__('XI'), __('Starting eleven')],
            'subs' => [__('Sub'), __('On the bench')],
            'play_time' => [__('Time'), __('Playing time in halves')],
            'goals' => ['G', __('Goals')],
            'assists' => ['A', __('Assists')],
            'own_goals' => [__('OG'), __('Own goals')],
            'clean_sheets' => [__('CS'), __('Clean sheets')],
            'experience' => [__('Exp.'), __('Experience')],
        ];
    @endphp

    <x-ui.table>
        <x-ui.table.columns>
            {{-- Numer i nazwisko stoją w miejscu przy przewijaniu w bok (23.12.2026), żeby było widać, kogo dotyczą liczby --}}
            <x-ui.table.column class="pin-cell pin-page sticky start-0 z-10 w-12 min-w-12 max-w-12">#</x-ui.table.column>
            <x-ui.table.column class="pin-cell pin-page award-sticky sticky start-12 z-10 max-md:w-36 max-md:min-w-36 max-md:max-w-36">{{ __('Player') }}</x-ui.table.column>
            <x-ui.table.column>{{ __('Position') }}</x-ui.table.column>
            @foreach ($statCols as [$short, $long])
                <x-ui.table.column align="center"><span title="{{ $long }}">{{ $short }}</span></x-ui.table.column>
            @endforeach
            <x-ui.table.column><span title="{{ __('Form: experience from the last :count Lech matches', ['count' => \App\Support\MatchReport::FORM_MATCHES]) }}">{{ __('Form') }}</span></x-ui.table.column>
            <x-ui.table.column align="center">{{ __('Cards') }}</x-ui.table.column>
            <x-ui.table.column>{{ __('Status') }}</x-ui.table.column>
            <x-ui.table.column />
        </x-ui.table.columns>

        <x-ui.table.rows>
            @forelse ($this->players as $player)
                <x-ui.table.row :key="$player->id">
                    <x-ui.table.cell class="pin-cell pin-page sticky start-0 z-10 w-12 min-w-12 max-w-12 tabular-nums text-ui-muted">{{ $player->number ?? '–' }}</x-ui.table.cell>
                    <x-ui.table.cell class="pin-cell pin-page award-sticky sticky start-12 z-10 max-md:w-36 max-md:min-w-36 max-md:max-w-36">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-medium">{{ $player->name }}</span>
                            @if ($player->is_academy)
                                <x-ui.badge size="sm" color="blue" icon="academic-cap">{{ __('Academy') }}</x-ui.badge>
                            @endif
                        </div>
                    </x-ui.table.cell>
                    <x-ui.table.cell>{{ $player->position->label() }}</x-ui.table.cell>
                    @php
                        $total = $this->totals[$player->id] ?? null;
                    @endphp
                    @foreach (array_keys($statCols) as $col)
                        <x-ui.table.cell align="center" class="tabular-nums {{ $col === 'experience' ? 'font-semibold' : '' }} {{ ($total[$col] ?? 0) ? '' : 'text-zinc-300 dark:text-zinc-600' }}">
                            {{ $col === 'experience' ? \App\Support\ClubStats::experience($total[$col] ?? 0) : \App\Support\ClubStats::format($total[$col] ?? 0) }}
                        </x-ui.table.cell>
                    @endforeach
                    <x-ui.table.cell>
                        @include('partials.form-bars', ['row' => $this->formStats['players'][$player->id] ?? null, 'matches' => $this->formStats['matches']])
                    </x-ui.table.cell>
                    <x-ui.table.cell align="center" class="text-xs tabular-nums">
                        @include('partials.card-counts', ['yellow' => $total['yellow'] ?? 0, 'red' => $total['red'] ?? 0])
                    </x-ui.table.cell>
                    <x-ui.table.cell>
                        <x-ui.select size="sm" wire:model.live="statuses.{{ $player->id }}" class="min-w-44"
                            :disabled="! auth()->user()->can(\App\Enums\Permission::SeasonEdit->value)">
                            @foreach (\App\Enums\PlayerStatus::cases() as $case)
                                <x-ui.select.option :value="$case->value">{{ $case->label() }}</x-ui.select.option>
                            @endforeach
                        </x-ui.select>
                        @if ($player->status !== \App\Enums\PlayerStatus::Available && ($player->status_note || $player->returns_on))
                            <div class="mt-1 max-w-56 truncate text-xs text-ui-muted" title="{{ $player->statusDescription() }}">
                                {{ collect([$player->status_note, $player->status === \App\Enums\PlayerStatus::Unavailable && $player->returns_on ? __('back on :date', ['date' => $player->returns_on->format('d.m.Y')]) : null])->filter()->implode(', ') }}
                            </div>
                        @endif
                    </x-ui.table.cell>
                    <x-ui.table.cell class="text-right">
                        @can(\App\Enums\Permission::SeasonEdit->value)
                            <div class="flex justify-end gap-1">
                                @if ($player->status === \App\Enums\PlayerStatus::Departed)
                                    <x-ui.btn size="xs" variant="ghost" icon="arrow-uturn-left" wire:click="confirmUndo({{ $player->id }})" :aria-label="__('Undo departure')" :title="__('Undo departure (a mistake)')" />
                                @endif
                                <x-ui.btn size="xs" variant="ghost" icon="pencil" wire:click="edit({{ $player->id }})" :aria-label="__('Edit')" />
                                <x-ui.btn size="xs" variant="ghost" icon="trash" wire:click="confirmDelete({{ $player->id }})" :aria-label="__('Delete')" />
                            </div>
                        @endcan
                    </x-ui.table.cell>
                </x-ui.table.row>
            @empty
                <x-ui.table.row>
                    <x-ui.table.cell colspan="16">
                        <x-ui.text>{{ __('No players. Add them here or run the squad seeder.') }}</x-ui.text>
                        <code class="mt-1 block text-xs">php artisan db:seed --class=LechSquadSeeder</code>
                    </x-ui.table.cell>
                </x-ui.table.row>
            @endforelse
        </x-ui.table.rows>
    </x-ui.table>

    <x-ui.modal name="player-form" class="w-full md:w-[32rem]" @close="$wire.resetForm()">
        <form wire:submit="save" class="space-y-5">
            <x-ui.heading size="lg">{{ $playerId ? __('Edit player') : __('New player') }}</x-ui.heading>

            <div class="grid gap-4 sm:grid-cols-[1fr_6rem]">
                <x-ui.input wire:model="name" :label="__('Name')" maxlength="80" />
                <x-ui.input wire:model="number" type="number" min="1" max="99" :label="__('Number')" />
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <x-ui.select wire:model="position" :label="__('Position')">
                    @foreach (\App\Enums\PlayerPosition::cases() as $case)
                        <x-ui.select.option :value="$case->value">{{ $case->label() }}</x-ui.select.option>
                    @endforeach
                </x-ui.select>

                <x-ui.select wire:model.live="status" :label="__('Status')">
                    @foreach (\App\Enums\PlayerStatus::cases() as $case)
                        <x-ui.select.option :value="$case->value">{{ $case->label() }}</x-ui.select.option>
                    @endforeach
                </x-ui.select>
            </div>

            @if ($status !== 'available')
                <div class="grid gap-4 {{ $status === 'unavailable' ? 'sm:grid-cols-[1fr_10rem]' : '' }}">
                    <x-ui.input wire:model="statusNote" :label="__('Reason')" maxlength="120"
                        :placeholder="$status === 'unavailable' ? __('e.g. on loan to Wisła, injury') : __('e.g. sold to Celtic, end of career')" />
                    @if ($status === 'unavailable')
                        <x-ui.input wire:model="returnsOn" type="date" :label="__('Back on')" />
                    @endif
                </div>
                @if ($status === 'unavailable')
                    <x-ui.text class="text-xs">{{ __('On the return date the player becomes available again by himself.') }}</x-ui.text>
                @elseif ($status === 'departed' && ($statuses[$playerId] ?? null) !== 'departed')
                    <x-ui.text class="text-xs">{{ __('The experience he collected in each club goes to its Hall of Fame (Veterans) and his experience in the clubs starts from zero. If he comes back, he collects it again.') }}</x-ui.text>
                @endif
            @endif

            <x-ui.switch wire:model="isAcademy" :label="__('Lech Academy graduate')" />

            <div class="flex justify-end gap-2">
                <x-ui.modal.close>
                    <x-ui.btn variant="ghost" type="button">{{ __('Cancel') }}</x-ui.btn>
                </x-ui.modal.close>
                <x-ui.btn variant="primary" type="submit">{{ __('Save') }}</x-ui.btn>
            </div>
        </form>
    </x-ui.modal>

    {{-- Potwierdzenie odejścia (23.12.2026): skutki widać przed zapisem --}}
    <x-ui.modal name="confirm-departure" class="w-full md:w-[30rem]" @close="$wire.set('departId', null)">
        @php $preview = $this->departurePreview; @endphp
        <form wire:submit="confirmDeparture" class="space-y-4">
            <x-ui.heading size="lg">{{ __(':name leaves the club?', ['name' => $preview['name'] ?? '']) }}</x-ui.heading>
            <x-ui.text>{{ __('After you confirm:') }}</x-ui.text>
            <ul class="list-disc space-y-1 ps-5 text-sm text-ui-ink">
                <li>{{ __('the experience he collected goes to the Hall of Fame as Veterans points: :clubs clubs, :points points in total,', ['clubs' => $preview['clubs'] ?? 0, 'points' => \App\Support\HallOfFame::format((float) ($preview['points'] ?? 0))]) }}</li>
                <li>{{ __(':count players get a push notification about it right away (it cannot be taken back),', ['count' => $preview['users'] ?? 0]) }}</li>
                <li>{{ __('he leaves the line-ups of matchdays before kickoff and his experience in the clubs starts from zero.') }}</li>
            </ul>
            <x-ui.input wire:model="departNote" :label="__('Reason')" maxlength="120" :placeholder="__('e.g. sold to Celtic, end of career')" />
            <x-ui.text class="text-xs">{{ __('If the transfer falls through, use Undo departure next to the player: the points disappear and the players get a message explaining why.') }}</x-ui.text>
            <div class="flex justify-end gap-2">
                <x-ui.modal.close>
                    <x-ui.btn variant="ghost" type="button">{{ __('Cancel') }}</x-ui.btn>
                </x-ui.modal.close>
                <x-ui.btn variant="danger" type="submit">{{ __('Confirm departure') }}</x-ui.btn>
            </div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="undo-departure" class="w-full md:w-[30rem]">
        <div class="space-y-4">
            <x-ui.heading size="lg">{{ __('Undo departure') }}</x-ui.heading>
            <x-ui.text>{{ __('Use it for a mistake or a transfer that fell through: the Veterans points from this departure disappear from the Hall of Fame and the player is available again with the experience he had. A player who comes back after a real spell elsewhere should get the status Available instead: his points stay and he collects experience from zero.') }}</x-ui.text>
            <x-ui.textarea wire:model="undoMessage" rows="5" maxlength="2000" :label="__('Message to the players')" />
            <x-ui.error name="undoMessage" />
            <x-ui.text class="text-xs">{{ __('Every player who got Veterans points for him receives it in Messages (with a push), so they know why the points are gone.') }}</x-ui.text>
            <div class="flex justify-end gap-2">
                <x-ui.modal.close>
                    <x-ui.btn variant="ghost">{{ __('Cancel') }}</x-ui.btn>
                </x-ui.modal.close>
                <x-ui.btn variant="danger" wire:click="undoDeparture">{{ __('Undo departure') }}</x-ui.btn>
            </div>
        </div>
    </x-ui.modal>

    <x-ui.modal name="delete-player" class="w-full md:w-[28rem]">
        <div class="space-y-4">
            <x-ui.heading size="lg">{{ __('Delete player') }}</x-ui.heading>
            <x-ui.text>{{ __('Delete this player from the squad?') }}</x-ui.text>
            <div class="flex justify-end gap-2">
                <x-ui.modal.close>
                    <x-ui.btn variant="ghost">{{ __('Cancel') }}</x-ui.btn>
                </x-ui.modal.close>
                <x-ui.hold-btn x-on:held="$wire.delete()">{{ __('Delete') }}</x-ui.hold-btn>
            </div>
        </div>
    </x-ui.modal>

    @can(\App\Enums\Permission::SeasonEdit->value)
        @include('partials.roster-import', ['kind' => 'squad'])
    @endcan
</div>
