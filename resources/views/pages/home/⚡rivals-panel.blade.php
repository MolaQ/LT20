<?php

use App\Models\Matchday;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Support\Players;
use App\Support\Premium;
use App\Support\Rivals;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Prawy panel: rywale gracza w kolejce (App\Support\Rivals), jako rozwijane karty z rozgrywkami, typem,
 * ryzykiem (gwiazdki) i bilansem bezpośrednim (premium). Na stronie typowania pokazuje wybraną tam kolejkę
 * (zdarzenie matchday-selected), gdzie indziej bieżącą: otwartą do typowania, a gdy takiej nie ma, ostatnią.
 */
new class extends Component {
    public int $number = 0;

    /** Czy panel jest na stronie typowania (wtedy bez linku do niej). */
    public bool $onTips = false;

    public function mount(): void
    {
        $this->onTips = request()->routeIs('tips');
        $requested = (int) request()->query('matchday', 0);

        if ($this->onTips && $requested > 0) {
            $this->number = $requested;
        }
    }

    #[On('matchday-selected')]
    public function select(int $number): void
    {
        $this->number = $number;
        unset($this->matchday, $this->rivals);
    }

    #[Computed]
    public function matchday(): ?Matchday
    {
        $user = auth()->user();
        $season = Season::current();

        if (!$user || !$season || !Players::canPlay($user) || !SeasonTeam::where('season_id', $season->id)->where('user_id', $user->id)->exists()) {
            return null;
        }

        $matchdays = Matchday::where('season_id', $season->id)->orderBy('number')->get();

        return $matchdays->firstWhere('number', $this->number)
            ?? $matchdays->first(fn($m) => $m->isOpenForTips())
            ?? $matchdays->filter(fn($m) => $m->kickoff_at && $m->kickoff_at->isPast())->last()
            ?? $matchdays->first();
    }

    #[Computed]
    public function rivals(): array
    {
        return $this->matchday ? Rivals::forUser(auth()->user(), $this->matchday) : [];
    }
}; ?>

<div>
    @if ($this->matchday && count($this->rivals) > 0)
        @php
            $phase = \App\Support\Rivals::phase($this->matchday);
            $isPremium = \App\Support\Premium::isActive(auth()->user());
            $trophyIcons = \App\Support\HallOfFame::iconUrls();
            // Stan kolejki jako pigułka z kropką (02.12.2026): przy otwartym typowaniu od razu termin zamknięcia.
            $kickoff = $this->matchday->kickoff_at?->timezone(config('app.timezone'));
            $phaseBadge = match ($phase) {
                \App\Support\Rivals::OPEN => ['bg-green-500/15 text-green-700 dark:text-green-300', 'bg-green-500', true,
                    $kickoff ? __('Tips until :time', ['time' => $kickoff->isToday() ? $kickoff->format('H:i') : $kickoff->translatedFormat('D H:i')]) : __('Tipping open')],
                \App\Support\Rivals::CLOSED => ['bg-amber-400/20 text-amber-800 dark:text-amber-300', 'bg-amber-500', false, __('Tipping closed')],
                default => ['bg-ui-raised text-ui-muted', 'bg-zinc-400', false, __('Settled')],
            };
            $formClasses = ['W' => 'bg-green-600', 'D' => 'bg-zinc-400', 'L' => 'bg-red-600'];
        @endphp
        <section class="space-y-3">
            <div class="space-y-1">
                <div class="flex items-center justify-between gap-2">
                    <x-ui.heading>{{ __('Your rivals') }}</x-ui.heading>
                    <span class="{{ $phaseBadge[0] }} inline-flex shrink-0 items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-bold"
                        @if ($kickoff) title="{{ $kickoff->translatedFormat('l, j F, H:i') }}" @endif>
                        <span class="relative flex size-2">
                            @if ($phaseBadge[2])<span class="{{ $phaseBadge[1] }} absolute inline-flex size-full animate-ping rounded-full opacity-60"></span>@endif
                            <span class="{{ $phaseBadge[1] }} relative inline-flex size-2 rounded-full"></span>
                        </span>
                        {{ $phaseBadge[3] }}
                    </span>
                </div>
                <x-ui.text size="sm">
                    {{ __('Matchday :number', ['number' => $this->matchday->number]) }}: {{ $this->matchday->fixture }}
                </x-ui.text>
            </div>

            <div class="space-y-2">
                @foreach ($this->rivals as $rival)
                    <details wire:key="rp-{{ $this->matchday->id }}-{{ $loop->index }}"
                        class="group overflow-hidden rounded-xl border border-ui-line bg-ui-surface transition open:border-club/30">
                        <summary class="flex cursor-pointer list-none items-center gap-3 p-3 [&::-webkit-details-marker]:hidden">
                            <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-ui-raised">
                                @if (isset($trophyIcons[$rival['trophy']]))
                                    <img loading="lazy" decoding="async" src="{{ $trophyIcons[$rival['trophy']] }}" alt="{{ __('Trophy') }}" title="{{ __('Trophy') }}" class="size-6 object-contain">
                                @else
                                    <x-ui.icon name="trophy" variant="micro" class="text-amber-500" />
                                @endif
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-[11px] font-semibold uppercase tracking-wide text-club">{{ $rival['competition'] }}</span>
                                <span class="block truncate text-sm font-medium {{ $rival['bot'] ? 'italic' : '' }}">{{ $rival['rival'] }}</span>
                                {{-- Premium: ilu zawodników rywal wystawił (bez nazwisk) i ilu mu odpoczywa --}}
                                @if ($rival['players'] !== null || $rival['resting'])
                                    <span class="mt-0.5 flex flex-wrap gap-x-2 text-[11px] text-ui-muted">
                                        @if ($rival['players'] !== null)
                                            <span>{{ __('Players: :count/:max', ['count' => $rival['players'], 'max' => \App\Support\Designation::value('max_players')]) }}</span>
                                        @endif
                                        @if ($rival['resting'])
                                            <span>{{ __('Resting: :count', ['count' => $rival['resting']]) }}</span>
                                        @endif
                                    </span>
                                @endif
                            </span>
                            <span class="shrink-0">
                                @if ($rival['virtual'])
                                    <x-ui.badge size="sm" color="zinc">{{ __('Lech') }}</x-ui.badge>
                                @elseif ($rival['bot'] && $phase !== \App\Support\Rivals::PLAYED)
                                    <x-ui.badge size="sm" color="zinc">{{ __('Bot') }}</x-ui.badge>
                                @elseif ($rival['tip'])
                                    <x-ui.badge size="sm">{{ $rival['tip'] }}</x-ui.badge>
                                @elseif ($rival['tipped'])
                                    <x-ui.badge size="sm" color="green">{{ __('Tipped') }}</x-ui.badge>
                                @else
                                    <x-ui.badge size="sm" color="zinc">{{ __('No tip') }}</x-ui.badge>
                                @endif
                            </span>
                            <x-ui.icon name="chevron-down" variant="micro" class="shrink-0 text-ui-muted transition group-open:rotate-180" />
                        </summary>

                        <div class="space-y-3 border-t border-ui-line bg-ui-raised/40 p-3 text-sm">
                            @if ($rival['virtual'])
                                <x-ui.text size="sm">{{ __('Scores as many as Lech in the real match.') }}</x-ui.text>
                            @elseif ($rival['bot'] && $phase !== \App\Support\Rivals::PLAYED)
                                <x-ui.text size="sm">{{ __('Bot: random tip at the kick-off.') }}</x-ui.text>
                            @else
                                {{-- Typ --}}
                                <div class="flex items-center justify-between gap-2">
                                    <span class="text-ui-muted">{{ __('Tip') }}</span>
                                    <span class="font-semibold">
                                        @if ($rival['tip'])
                                            {{ $rival['tip'] }}
                                        @elseif ($rival['outcome'])
                                            {{ $rival['outcome'] }}
                                        @elseif ($rival['tipped'])
                                            {{ __('Tipped') }}
                                        @else
                                            {{ __('No tip') }}
                                        @endif
                                    </span>
                                </div>

                                {{-- Pytania: ile z odpowiedzią, premium też ile ataków i obron --}}
                                @if (isset($rival['questions']['items']))
                                    <details class="group">
                                        <summary class="flex cursor-pointer list-none items-center justify-between gap-2 [&::-webkit-details-marker]:hidden">
                                            <span class="inline-flex items-center gap-1 text-ui-muted">
                                                {{ __('Questions') }}
                                                <x-ui.icon name="chevron-down" variant="micro" class="size-3 transition group-open:rotate-180" />
                                            </span>
                                            <x-question-sides :info="$rival['questions']" class="justify-end" />
                                        </summary>
                                        <x-question-results :info="$rival['questions']" class="mt-2 text-xs" />
                                    </details>
                                @elseif ($rival['questions'])
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-ui-muted">{{ __('Questions') }}</span>
                                        <x-question-sides :info="$rival['questions']" class="justify-end" />
                                    </div>
                                @endif

                                @if (!$isPremium && $phase === \App\Support\Rivals::OPEN)
                                    <div class="flex items-center gap-2 text-xs text-ui-muted">
                                        <x-premium-badge />
                                        {{ __('Outcome of the tip while tipping is open') }}
                                    </div>
                                @endif

                                @if ($rival['bonus'])
                                    <div class="text-xs text-ui-muted">{{ $rival['bonus'] }}</div>
                                @endif
                            @endif

                            @if ($rival['score'])
                                <div class="flex items-center justify-between gap-2 rounded-lg bg-ui-raised px-3 py-1.5 text-club">
                                    <span class="text-xs">{{ __('Match') }}</span>
                                    <span class="font-bold tabular-nums">{{ $rival['score'] }}</span>
                                </div>
                            @endif

                            {{-- Bilans bezpośredni (premium) --}}
                            @if (!$rival['virtual'])
                                @if ($rival['h2h'])
                                    @php
                                        $h2h = $rival['h2h'];
                                    @endphp
                                    <div class="space-y-1.5 border-t border-ui-line pt-2">
                                        <div class="flex items-center justify-between gap-2">
                                            <span class="text-ui-muted">{{ __('Head to head') }}</span>
                                            <span class="text-xs font-semibold tabular-nums">
                                                <span class="text-green-600">{{ $h2h['won'] }}</span> –
                                                <span>{{ $h2h['drawn'] }}</span> –
                                                <span class="text-red-600">{{ $h2h['lost'] }}</span>
                                            </span>
                                        </div>
                                        @forelse (array_slice($h2h['meetings'], 0, 5) as $meeting)
                                            <div class="flex items-center gap-2 text-xs">
                                                <span class="{{ $formClasses[$meeting['outcome']] }} flex size-5 shrink-0 items-center justify-center rounded text-[10px] font-bold text-white">{{ __($meeting['outcome']) }}</span>
                                                <span class="w-9 shrink-0 font-semibold tabular-nums">{{ $meeting['score'] }}</span>
                                                <span class="truncate text-ui-muted">{{ $meeting['season'] }} · {{ $meeting['competition'] }}</span>
                                            </div>
                                        @empty
                                            <div class="text-xs text-ui-muted">{{ __('First meeting') }}</div>
                                        @endforelse
                                    </div>
                                @elseif (!$isPremium)
                                    <div class="flex items-center gap-2 border-t border-ui-line pt-2 text-xs text-ui-muted">
                                        <x-premium-badge />
                                        {{ __('Head to head and meeting history') }}
                                    </div>
                                @endif
                            @endif
                        </div>
                    </details>
                @endforeach
            </div>

            @if (!$onTips)
                <a href="{{ route('tips') }}" wire:navigate class="text-sm font-semibold text-club underline-offset-2 hover:underline">{{ __('Go to tipping') }}</a>
            @endif
        </section>
        <hr class="border-ui-line mt-4">
    @endif
</div>
