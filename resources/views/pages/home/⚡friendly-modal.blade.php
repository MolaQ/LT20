<?php

use App\Models\BotTip;
use App\Models\Friendly;
use App\Models\SeasonTeam;
use App\Models\Tip;
use App\Support\Friendlies;
use App\Support\Rivals;
use App\Support\Scoring;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Okno szczegółów sparingu (13.12.2026), osadzone raz w layoucie publicznym obok okna pojedynku.
 * Otwiera je zdarzenie „show-friendly” z id sparingu, np. wire:click="$dispatch('show-friendly', { id: 12 })".
 * Treść: typy obu stron i punkty za typ, wystawieni zawodnicy z dorobkiem, atak i obrona. Sparingi są bez pytań,
 * więc wynik = typ + atak zawodników minus obrona rywala. Składy widać od pierwszego gwizdka, typy po rozliczeniu.
 */
new class extends Component {
    public ?int $friendlyId = null;

    #[On('show-friendly')]
    public function open(int $id): void
    {
        $this->friendlyId = $id;
        unset($this->card);
        $this->dispatch('ui-sheet', name: 'friendly-details');
    }

    /**
     * Dane sparingu: kolejka, wynik i dwie strony (nazwa, typ, punkty za typ, zawodnicy, atak, obrona).
     *
     * @return array{friendly: Friendly, matchday: \App\Models\Matchday, played: bool, phase: string, sides: list<array<string, mixed>>}|null
     */
    #[Computed]
    public function card(): ?array
    {
        $friendly = $this->friendlyId ? Friendly::with(['challenger', 'opponent', 'opponentBot', 'matchday'])->find($this->friendlyId) : null;
        $matchday = $friendly?->matchday;
        if (! $friendly || ! $matchday || $friendly->status !== Friendly::ACCEPTED) {
            return null;
        }

        $phase = Rivals::phase($matchday);
        $played = $friendly->settled_at !== null;
        $hasResult = $matchday->lech_goals !== null && $matchday->opponent_goals !== null;

        $sides = [];
        $parties = [
            ['user' => $friendly->challenger, 'user_id' => (int) $friendly->challenger_id, 'bot_id' => null, 'set' => (string) $friendly->challenger_set, 'goals' => $friendly->challenger_goals],
            ['user' => $friendly->opponent, 'user_id' => $friendly->opponent_id !== null ? (int) $friendly->opponent_id : null,
                'bot_id' => $friendly->opponent_bot_id !== null ? (int) $friendly->opponent_bot_id : null, 'set' => (string) $friendly->opponent_set, 'goals' => $friendly->opponent_goals],
        ];

        foreach ($parties as $index => $party) {
            $tip = null;
            if ($party['user_id'] !== null) {
                $tip = Tip::where('matchday_id', $matchday->id)->where('user_id', $party['user_id'])->first();
            } elseif ($party['bot_id'] !== null) {
                $teamId = SeasonTeam::where('season_id', $matchday->season_id)->where('bot_id', $party['bot_id'])->value('id');
                $tip = $teamId ? BotTip::where('matchday_id', $matchday->id)->where('season_team_id', $teamId)->first() : null;
            }
            $points = $tip && $hasResult ? Scoring::tip((int) $tip->lech_goals, (int) $tip->opponent_goals, (int) $matchday->lech_goals, (int) $matchday->opponent_goals)['points'] : null;

            // Skład od pierwszego gwizdka, dorobek z raportu meczu (Friendlies::lineup, jak przy rozliczeniu).
            $lineup = $phase === Rivals::OPEN ? ['picks' => [], 'attack' => 0, 'defense' => 0, 'own_goals' => 0]
                : Friendlies::lineup($matchday, $party['user_id'], $party['bot_id'], $party['set']);

            $sides[] = [
                'name' => $index === 0 ? Friendlies::teamName($party['user']) : $friendly->rivalName((int) $friendly->challenger_id),
                'user' => $party['user'],
                'bot' => $party['bot_id'] !== null,
                'profile' => $party['user'] && $party['bot_id'] === null ? route('team.show', $party['user']) : null,
                'goals' => $party['goals'],
                // Typ widać po rozliczeniu, wcześniej tylko czy jest.
                'tipped' => $tip !== null,
                'tip' => $tip && $played ? $matchday->orderScore($tip->lech_goals, $tip->opponent_goals) : null,
                'points' => $played ? $points : null,
                'players' => $lineup['picks'],
                'attack' => $lineup['attack'],
                'defense' => $lineup['defense'],
            ];
        }

        return ['friendly' => $friendly, 'matchday' => $matchday, 'played' => $played, 'phase' => $phase, 'sides' => $sides];
    }
}; ?>

<div>
    <x-ui.sheet name="friendly-details" wide>
        @if ($card = $this->card)
            @php
                [$home, $away] = $card['sides'];
                $md = $card['matchday'];
            @endphp
            <div class="space-y-4">
                {{-- Nagłówek w barwach sparingów: kolejka, obie drużyny i wynik --}}
                <section class="comp-banner rounded-2xl p-4" style="{{ \App\Support\CompetitionColors::style(\App\Support\Friendlies::COLORS) }}">
                    <div class="relative z-10 space-y-3">
                        <div class="text-xs font-bold uppercase tracking-wider opacity-80">{{ __('Friendly matches') }} · {{ __('Matchday :number', ['number' => $md->number]) }} · {{ $md->opponent }}</div>
                        <div class="grid grid-cols-[1fr_auto_1fr] items-center gap-3">
                            @foreach ([$home, null, $away] as $i => $side)
                                @if ($side === null)
                                    <span class="comp-badge rounded-lg px-3 py-1 text-center text-2xl font-black tabular-nums">
                                        {{ $card['played'] ? (int) $home['goals'].':'.(int) $away['goals'] : '–:–' }}
                                    </span>
                                @else
                                    <div class="{{ $i === 0 ? 'items-end text-right' : 'items-start text-left' }} flex min-w-0 flex-col gap-1">
                                        @if ($side['bot'])
                                            <x-crest :bot="true" :size="32" />
                                        @else
                                            <x-crest :team="$side['user']" :size="32" />
                                        @endif
                                        @if ($side['profile'])
                                            <a href="{{ $side['profile'] }}" wire:navigate class="break-words font-bold leading-tight hover:underline">{{ $side['name'] }}</a>
                                        @else
                                            <span class="break-words font-bold italic leading-tight">{{ $side['name'] }}</span>
                                        @endif
                                    </div>
                                @endif
                            @endforeach
                        </div>
                    </div>
                </section>

                @if ($card['phase'] === \App\Support\Rivals::OPEN)
                    <x-ui.text class="text-sm">{{ __('Squads are visible from the kick-off, score tips after the friendly is settled.') }}</x-ui.text>
                @endif

                {{-- Dwie strony: typ, zawodnicy, atak i obrona --}}
                <div class="grid gap-3 sm:grid-cols-2">
                    @foreach ($card['sides'] as $side)
                        <section class="space-y-2 rounded-2xl border border-ui-line bg-ui-surface p-3">
                            <div class="truncate text-sm font-bold">{{ $side['name'] }}</div>
                            <div class="flex items-center justify-between rounded-lg bg-ui-raised px-2.5 py-1.5 text-sm">
                                <span class="text-ui-muted">{{ __('Score tip') }}</span>
                                <span class="font-bold tabular-nums">
                                    @if ($side['tip'] !== null)
                                        {{ $side['tip'] }} <span class="text-xs font-semibold text-ui-muted">(+{{ (int) $side['points'] }})</span>
                                    @else
                                        {{ $side['tipped'] ? __('given') : __('none') }}
                                    @endif
                                </span>
                            </div>
                            @if ($card['phase'] !== \App\Support\Rivals::OPEN)
                                <div class="flex flex-col gap-1">
                                    @forelse ($side['players'] as $pick)
                                        <div class="flex items-center gap-1.5 rounded-md bg-ui-raised/60 px-2 py-1 text-xs">
                                            <span class="w-5 shrink-0 text-right tabular-nums text-ui-muted">{{ $pick['number'] }}</span>
                                            <span class="{{ $pick['counted'] ? '' : 'line-through opacity-60' }} min-w-0 flex-1 truncate font-semibold">{{ $pick['name'] }}</span>
                                            @if ($card['played'])
                                                @if ($pick['attack'] > 0)
                                                    <span class="rounded bg-emerald-500/15 px-1.5 font-bold tabular-nums text-emerald-700 dark:text-emerald-300" title="{{ __('Attack') }}">+{{ $pick['attack'] }} {{ __('Att.') }}</span>
                                                @endif
                                                @if ($pick['defense'] > 0)
                                                    <span class="rounded bg-sky-500/15 px-1.5 font-bold tabular-nums text-sky-700 dark:text-sky-300" title="{{ __('Defence') }}">+{{ $pick['defense'] }} {{ __('Def.') }}</span>
                                                @endif
                                            @endif
                                        </div>
                                    @empty
                                        <span class="text-xs text-ui-muted">{{ __('Nobody was fielded.') }}</span>
                                    @endforelse
                                </div>
                                @if ($card['played'])
                                    <div class="flex justify-between border-t border-ui-line pt-2 text-xs font-semibold">
                                        <span>{{ __('Attack') }}: {{ (int) $side['points'] + $side['attack'] }} <span class="font-normal text-ui-muted">({{ __('tip :tip + players :players', ['tip' => (int) $side['points'], 'players' => $side['attack']]) }})</span></span>
                                        <span>{{ __('Defence') }}: {{ $side['defense'] }}</span>
                                    </div>
                                @endif
                            @endif
                        </section>
                    @endforeach
                </div>

                <x-ui.text class="text-xs">{{ __('Friendlies have no questions: goals = your attack (tip points plus your players\' attack) minus the rival\'s defence, never below zero.') }}</x-ui.text>
            </div>
        @endif
    </x-ui.sheet>
</div>
