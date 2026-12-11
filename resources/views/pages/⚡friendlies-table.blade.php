<?php

use App\Enums\SeasonStatus;
use App\Models\Friendly;
use App\Models\Season;
use App\Support\Friendlies;
use App\Support\HallOfFame;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Tabela sparingów sezonu (11.12.2026, zakładka „Sparingi” obok Ligi Legend w wynikach): jedna tabela wszystkich,
 * którzy grali sparingi (Friendlies::ranking: 3 pkt za wygraną, 1 za remis, sparingi z botem też się liczą),
 * sparingi zalogowanego gracza w sezonie i trofeum „Król Sparingów” dla najlepszego na koniec sezonu
 * (App\Actions\Seasons\AwardHallOfFame, bez punktów Hall of Fame).
 */
new #[Layout('layouts::public')] class extends Component
{
    public int $seasonNumber = 0;

    public function mount(?string $season_slug = null): void
    {
        $this->seasonNumber = (int) str_replace('sezon-', '', (string) $season_slug);
        // Od 11.12.2026 tabela sparingów jest zakładką „Sparingi” w wynikach (jak Liga Legend): stare adresy tam prowadzą.
        $number = $this->season?->number;
        $this->redirect($number ? route('results', ['season_slug' => 'sezon-'.$number, 'competition_slug' => 'sparingi']) : route('results'), navigate: true);
    }

    public function render(): View
    {
        return $this->view()->title(__('Friendlies table'));
    }

    /** @return list<int> */
    #[Computed]
    public function seasonNumbers(): array
    {
        return Season::whereIn('status', [SeasonStatus::Active->value, SeasonStatus::Finished->value])
            ->orderBy('number')->pluck('number')->map(fn ($n) => (int) $n)->values()->all();
    }

    #[Computed]
    public function season(): ?Season
    {
        $number = in_array($this->seasonNumber, $this->seasonNumbers, true)
            ? $this->seasonNumber
            : (int) (Season::current()?->number ?? Season::where('status', SeasonStatus::Finished->value)->max('number'));

        return $number > 0 ? Season::where('number', $number)->first() : null;
    }

    /** @return list<array{user: \App\Models\User, played: int, won: int, drawn: int, lost: int, for: int, against: int, points: int}> */
    #[Computed]
    public function table(): array
    {
        return $this->season ? Friendlies::ranking($this->season->id, null) : [];
    }

    /**
     * Rozegrane sparingi zalogowanego gracza w sezonie, od najnowszych.
     *
     * @return Collection<int, Friendly>
     */
    #[Computed]
    public function mine(): Collection
    {
        $userId = auth()->id();
        if (! $userId || ! $this->season) {
            return collect();
        }

        return Friendly::of((int) $userId)->with(['challenger', 'opponent', 'opponentBot', 'matchday'])
            ->whereNotNull('settled_at')
            ->whereHas('matchday', fn ($q) => $q->where('season_id', $this->season->id))
            ->get()
            ->sortByDesc(fn (Friendly $f) => $f->matchday?->number)
            ->values();
    }

    /** Król Sparingów zakończonego sezonu (trofeum w gablocie). */
    #[Computed]
    public function champion(): ?\App\Models\HallOfFameAward
    {
        return $this->season ? \App\Models\HallOfFameAward::with('user')->where('season_id', $this->season->id)
            ->where('trophy', HallOfFame::FRIENDLIES)->first() : null;
    }
}; ?>

@php
    $season = $this->season;
    $me = auth()->id();
    $numbers = $this->seasonNumbers;
    $index = $season ? array_search($season->number, $numbers, true) : false;
    $older = $index !== false && $index > 0 ? $numbers[$index - 1] : null;
    $newer = $index !== false && $index < count($numbers) - 1 ? $numbers[$index + 1] : null;
    $icon = HallOfFame::iconUrls()[HallOfFame::FRIENDLIES] ?? null;
    $pill = 'inline-flex min-h-11 shrink-0 items-center gap-2 border-b-[3px] px-3 text-sm font-semibold transition';
@endphp

<div class="flex flex-col gap-3.5">
    <x-page-banner :eyebrow="$season?->title" :title="__('Friendlies table')"
        :subtitle="__('One table for everyone who plays friendlies: 3 points for a win, 1 for a draw. The best team at the end of the season wins the Friendlies champion trophy.')" />

    {{-- Pasek jak w wynikach: powrót do rozgrywek i aktywna zakładka „Sparingi” --}}
    <nav class="-mt-2 flex items-center gap-1 overflow-x-auto rounded-2xl bg-(--club-deep) px-2 shadow-sm [scrollbar-width:none]" aria-label="{{ __('Competition') }}">
        <a href="{{ route('results', $season ? ['season_slug' => 'sezon-' . $season->number] : []) }}" wire:navigate class="{{ $pill }} border-transparent text-white/65 hover:text-white">
            <x-ui.icon name="chevron-left" variant="micro" />{{ __('Competitions') }}
        </a>
        <span class="mx-1 h-5 w-px shrink-0 bg-white/15"></span>
        <span class="{{ $pill }} border-(--club-accent) text-white" aria-current="true">
            <span class="size-3 shrink-0 rounded-full bg-white/80"></span>{{ __('Friendlies') }}
        </span>
        <span class="ms-auto flex shrink-0 items-center gap-1 text-white/80">
            @if ($older)
                <a href="{{ route('friendlies.table', ['season_slug' => 'sezon-' . $older]) }}" wire:navigate class="rounded-lg p-1.5 hover:bg-white/10" aria-label="{{ __('Previous season') }}"><x-ui.icon name="chevron-left" variant="micro" /></a>
            @endif
            <span class="text-xs font-semibold">{{ $season?->title }}</span>
            @if ($newer)
                <a href="{{ route('friendlies.table', ['season_slug' => 'sezon-' . $newer]) }}" wire:navigate class="rounded-lg p-1.5 hover:bg-white/10" aria-label="{{ __('Next season') }}"><x-ui.icon name="chevron-right" variant="micro" /></a>
            @endif
        </span>
    </nav>

    {{-- Trofeum: zdobywca po zakończeniu sezonu, wcześniej zapowiedź --}}
    <x-ui.card class="flex items-center gap-3">
        @if ($icon)
            <img src="{{ $icon }}" alt="" class="size-14 shrink-0 object-contain" />
        @else
            <span class="grid size-14 shrink-0 place-items-center rounded-2xl bg-gold-soft"><x-ui.icon name="trophy" class="size-8 text-amber-500" /></span>
        @endif
        <div class="min-w-0 text-sm">
            <p class="font-display text-lg font-semibold uppercase">{{ __('Friendlies champion') }}</p>
            @if ($this->champion?->user)
                <p>{{ __('Won by :team.', ['team' => Friendlies::teamName($this->champion->user)]) }}</p>
            @else
                <p class="text-ui-muted">{{ __('The trophy goes to the leader of this table at the end of the season. It has no Hall of Fame points: pure prestige in your trophy cabinet.') }}</p>
            @endif
        </div>
    </x-ui.card>

    @if ($this->table === [])
        <x-ui.card class="text-sm text-ui-muted">{{ __('No friendlies played in this season yet.') }}</x-ui.card>
    @else
        <x-ui.card class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-xs uppercase tracking-wider text-ui-muted">
                    <tr>
                        <th class="py-1.5 pe-2 text-start">#</th>
                        <th class="py-1.5 pe-2 text-start">{{ __('Team') }}</th>
                        <th class="px-1.5 py-1.5 text-end">{{ __('Pl') }}</th>
                        <th class="px-1.5 py-1.5 text-end">{{ __('W–D–L') }}</th>
                        <th class="px-1.5 py-1.5 text-end">{{ __('Goals') }}</th>
                        <th class="ps-1.5 py-1.5 text-end">{{ __('Pts') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-ui-line">
                    @foreach ($this->table as $i => $row)
                        <tr wire:key="ft-{{ $row['user']->id }}" @class(['font-bold text-club' => $row['user']->id === $me])>
                            <td class="py-2 pe-2 tabular-nums">
                                @if ($i === 0)
                                    <x-ui.icon name="trophy" variant="micro" class="inline size-4 text-amber-500" />
                                @else
                                    {{ $i + 1 }}.
                                @endif
                            </td>
                            <td class="max-w-[14rem] truncate py-2 pe-2">
                                <a href="{{ route('team.show', $row['user']) }}" wire:navigate class="hover:underline">{{ Friendlies::teamName($row['user']) }}</a>
                            </td>
                            <td class="px-1.5 py-2 text-end tabular-nums">{{ $row['played'] }}</td>
                            <td class="whitespace-nowrap px-1.5 py-2 text-end tabular-nums">{{ $row['won'] }}–{{ $row['drawn'] }}–{{ $row['lost'] }}</td>
                            <td class="whitespace-nowrap px-1.5 py-2 text-end tabular-nums">{{ $row['for'] }}:{{ $row['against'] }}</td>
                            <td class="ps-1.5 py-2 text-end font-bold tabular-nums">{{ $row['points'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-ui.card>
    @endif

    {{-- Moje sparingi w sezonie --}}
    @auth
        <x-ui.section-title>{{ __('Your friendlies this season') }}</x-ui.section-title>
        @if ($this->mine->isEmpty())
            <x-ui.card class="flex flex-wrap items-center justify-between gap-2 text-sm">
                <span class="text-ui-muted">{{ __('You have not played a friendly this season yet.') }}</span>
                <x-ui.btn size="sm" variant="primary" :href="route('friendlies')" wire:navigate>{{ __('Arrange a friendly') }}</x-ui.btn>
            </x-ui.card>
        @else
            <x-ui.card class="divide-y divide-ui-line">
                @foreach ($this->mine as $friendly)
                    @php [$mine, $theirs] = $friendly->scoreFor((int) $me) ?? [0, 0]; @endphp
                    <div class="flex items-center gap-3 py-2.5" wire:key="mf-{{ $friendly->id }}">
                        <x-ui.chip :variant="$mine > $theirs ? 'good' : ($mine < $theirs ? 'bad' : 'default')">{{ $mine }}:{{ $theirs }}</x-ui.chip>
                        <div class="min-w-0 flex-1">
                            <p class="truncate font-semibold">{{ $friendly->rivalName((int) $me) }}</p>
                            <p class="text-xs text-ui-muted">{{ __('Matchday :number', ['number' => $friendly->matchday?->number]) }}</p>
                        </div>
                    </div>
                @endforeach
            </x-ui.card>
            <div><x-ui.btn size="sm" :href="route('friendlies')" wire:navigate>{{ __('Arrange a friendly') }}</x-ui.btn></div>
        @endif
    @endauth
</div>
