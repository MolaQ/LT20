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
        {{-- Tabela sparingów (16.12.2026): węższa na środku, herby, medale dla podium, podświetlony mój wiersz --}}
        <div class="mx-auto w-full max-w-4xl overflow-hidden rounded-2xl border border-ui-line bg-ui-surface shadow-sm">
            <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="border-b border-ui-line bg-ui-raised/60 text-[11px] font-bold uppercase tracking-wider text-ui-muted">
                    <tr>
                        {{-- Miejsce i drużyna stoją w miejscu przy przewijaniu w bok (24.12.2026) --}}
                        <th class="pin-cell award-head sticky start-0 z-10 w-12 min-w-12 max-w-12 py-2.5 ps-3 pe-1 text-start">#</th>
                        <th class="pin-cell award-head award-sticky sticky start-12 z-10 px-2 py-2.5 text-start max-md:max-w-44">{{ __('Team') }}</th>
                        <th class="px-2 py-2.5 text-end">{{ __('Pl') }}</th>
                        <th class="hidden px-2 py-2.5 text-end sm:table-cell">{{ __('W–D–L') }}</th>
                        <th class="hidden px-2 py-2.5 text-end sm:table-cell">{{ __('Goals') }}</th>
                        <th class="py-2.5 pe-4 ps-2 text-end">{{ __('Pts') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-ui-line/70">
                    @foreach ($this->table as $i => $row)
                        @php
                            $isMe = $row['user']->id === $me;
                            $medal = match ($i) {
                                0 => 'bg-gradient-to-br from-amber-300 to-amber-500 text-zinc-900 shadow-md shadow-amber-500/30',
                                1 => 'bg-gradient-to-br from-zinc-200 to-zinc-400 text-zinc-900 shadow-md shadow-zinc-500/20',
                                2 => 'bg-gradient-to-br from-orange-300 to-orange-500 text-orange-950 shadow-md shadow-orange-500/25',
                                default => null,
                            };
                        @endphp
                        <tr wire:key="ft-{{ $row['user']->id }}" @class([
                            'transition-colors',
                            'bg-amber-50 dark:bg-amber-500/10' => $isMe,
                            'bg-amber-500/[0.04]' => !$isMe && $medal,
                            'hover:bg-ui-raised/60' => !$isMe,
                        ])>
                            {{-- Przyklejone komórki z pełnym tłem; mój wiersz: barwa i pasek na nich (zakryłyby barwę wiersza) --}}
                            <td @class(['pin-cell sticky start-0 z-10 w-12 min-w-12 max-w-12 py-2.5 ps-3 pe-1', 'pin-mine shadow-[inset_4px_0_0_#f59e0b]' => $isMe])>
                                <span @class(['grid size-8 place-items-center rounded-full text-xs font-black tabular-nums', $medal => $medal, 'bg-ui-raised text-ui-muted ring-1 ring-ui-line' => !$medal])>{{ $i + 1 }}</span>
                            </td>
                            <td @class(['pin-cell award-sticky sticky start-12 z-10 px-2 py-2.5 max-md:max-w-44', 'pin-mine' => $isMe])>
                                <a href="{{ route('team.show', $row['user']) }}" wire:navigate class="group flex min-w-0 items-center gap-2.5">
                                    <x-crest :team="$row['user']" :size="28" class="shrink-0" />
                                    <span class="min-w-0 truncate font-semibold group-hover:text-club group-hover:underline">{{ Friendlies::teamName($row['user']) }}</span>
                                    @if ($isMe)<span class="shrink-0 rounded-full bg-amber-400 px-1.5 py-0.5 text-[11px] font-bold text-amber-950">{{ __('You') }}</span>@endif
                                </a>
                                <span class="mt-0.5 block ps-[38px] text-xs text-ui-muted sm:hidden">{{ $row['won'] }}–{{ $row['drawn'] }}–{{ $row['lost'] }} · {{ $row['for'] }}:{{ $row['against'] }}</span>
                            </td>
                            <td class="px-2 py-2.5 text-end tabular-nums text-ui-muted">{{ $row['played'] }}</td>
                            <td class="hidden whitespace-nowrap px-2 py-2.5 text-end tabular-nums sm:table-cell">
                                <span class="text-good">{{ $row['won'] }}</span>–<span class="text-ui-muted">{{ $row['drawn'] }}</span>–<span class="text-bad">{{ $row['lost'] }}</span>
                            </td>
                            <td class="hidden whitespace-nowrap px-2 py-2.5 text-end tabular-nums text-ui-muted sm:table-cell">{{ $row['for'] }}:{{ $row['against'] }}</td>
                            <td class="py-2.5 pe-4 ps-2 text-end"><span class="font-display text-lg font-black tabular-nums {{ $medal ? 'text-gold' : 'text-club' }}">{{ $row['points'] }}</span></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
        </div>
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
