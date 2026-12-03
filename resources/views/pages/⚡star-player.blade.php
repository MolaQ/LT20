<?php

use App\Enums\MatchdayStatus;
use App\Models\LechPlayer;
use App\Models\Matchday;
use App\Models\Season;
use App\Support\GameStars;
use App\Support\PlayerGraphics;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Strona zawodnika w grze (/stars/{id-nazwisko}, 03.12.2026): „Gdzie gra najlepiej?”. Każda drużyna ma tego samego
 * zawodnika Lecha, ale wystawia go inaczej, więc ranking drużyn według kryterium (domyślnie doświadczenie, potem
 * % wygranych, dorobek i mniej występów). Zastępuje okno „Kto ma zawodnika” z /stars. Na górze trzy najlepsze drużyny
 * jako karty, niżej cała tabela; przycisk udostępniania robi grafikę 4:5 (x-player-graphic).
 */
new #[Layout('layouts::public')] class extends Component {
    public int $playerId = 0;

    /** 0 = wszystkie sezony. */
    #[Url(except: 0)]
    public int $season = 0;

    #[Url(except: 'experience')]
    public string $by = 'experience';

    public function mount(string $slug): void
    {
        $this->playerId = (int) $slug;
        abort_unless(LechPlayer::whereKey($this->playerId)->exists(), 404);
        if (! in_array($this->by, PlayerGraphics::CRITERIA, true)) {
            $this->by = 'experience';
        }
    }

    public function updatedBy(): void
    {
        if (! in_array($this->by, PlayerGraphics::CRITERIA, true)) {
            $this->by = 'experience';
        }
    }

    public function render(): View
    {
        \App\Support\Seo::description(__(':name in the game: where does he play best? The ranking of teams that field him.', ['name' => $this->player->name]));

        return $this->view()->title(__(':name: where does he play best?', ['name' => $this->player->name]));
    }

    #[Computed]
    public function player(): LechPlayer
    {
        return LechPlayer::findOrFail($this->playerId);
    }

    /** Sezony z rozliczonymi kolejkami, od najnowszego. @return Collection<int, Season> */
    #[Computed]
    public function seasons(): Collection
    {
        $ids = Matchday::where('status', MatchdayStatus::Played->value)->distinct()->pluck('season_id');

        return Season::whereIn('id', $ids)->orderByDesc('number')->get();
    }

    /**
     * Drużyny z zawodnikiem: kryterium, potem doświadczenie, % wygranych, dorobek i mniej występów.
     *
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function teams(): array
    {
        $by = in_array($this->by, PlayerGraphics::CRITERIA, true) ? $this->by : 'experience';

        $rows = GameStars::query($this->season ?: null)
            ->where('s.lech_player_id', $this->playerId)
            ->orderByDesc('s.'.$by)
            ->orderByDesc('s.experience')
            ->orderByRaw('CASE WHEN s.win_pct IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('s.win_pct')->orderByDesc('s.contribution')->orderBy('s.fielded')->orderBy('club')
            ->limit(300)->get();

        return array_values($rows->values()->map(fn (object $r, int $i): array => [
            'rank' => $i + 1,
            'user_id' => (int) $r->user_id,
            'url' => route('team.show', (int) $r->user_id),
            'club' => (string) $r->club,
            'fielded' => (int) $r->fielded,
            'goals' => (int) $r->goals,
            'assists' => (int) $r->assists,
            'clean_sheets' => (int) $r->clean_sheets,
            'contribution' => (float) $r->contribution,
            'experience' => (float) $r->experience,
            'won' => (int) $r->won,
            'games' => (int) $r->games,
            'win_pct' => $r->win_pct !== null ? (float) $r->win_pct : null,
            'value' => (float) $r->{$by},
        ])->all());
    }
}; ?>

@php
    $player = $this->player;
    $teams = $this->teams;
    $me = (int) auth()->id();
    $fmt = fn ($v) => PlayerGraphics::format((float) $v);
    $criteria = PlayerGraphics::criteria();
    $units = PlayerGraphics::units();
    $sheets = in_array($player->position->value, ['goalkeeper', 'defender'], true);
    $seasonTitle = $season ? ($this->seasons->firstWhere('id', $season)?->title ?? __('Season')) : __('All seasons');
    $frames = ['award-tile', 'award-tile award-tile-silver', 'award-tile award-tile-bronze'];
    $mine = $me ? collect($teams)->firstWhere('user_id', $me) : null;
@endphp

<div class="flex w-full flex-col gap-6">
    <x-page-banner :eyebrow="($player->number ? '#' . $player->number . ' · ' : '') . $player->position->label()" :title="$player->name"
        :subtitle="__('Every team has the same player, but each one fields him differently. Where does he play best? The teams ranked by the chosen criterion.')">
        <x-slot:aside>
            <div class="grid grid-cols-2 gap-2 text-center">
                <div class="rounded-xl bg-white/10 px-4 py-2">
                    <div class="text-2xl font-black tabular-nums">{{ count($teams) }}</div>
                    <div class="text-[10px] font-semibold uppercase tracking-wider opacity-75">{{ __('Teams') }}</div>
                </div>
                <div class="rounded-xl bg-white/10 px-4 py-2">
                    <div class="text-2xl font-black tabular-nums">{{ $mine ? $mine['rank'] . '.' : '–' }}</div>
                    <div class="text-[10px] font-semibold uppercase tracking-wider opacity-75">{{ __('My place') }}</div>
                </div>
            </div>
        </x-slot:aside>
    </x-page-banner>

    <div class="flex flex-wrap items-center gap-3">
        <a href="{{ route('stars') }}" wire:navigate class="inline-flex items-center gap-1 text-sm font-semibold text-club hover:underline">
            <x-ui.icon name="chevron-left" variant="micro" />{{ __('Game stars') }}
        </a>
        <div class="flex flex-wrap gap-1 rounded-full bg-ui-raised p-1 text-xs font-bold">
            <button type="button" wire:click="$set('season', 0)" class="{{ $season === 0 ? 'bg-club text-club-ink shadow' : 'text-ui-muted hover:text-ui-ink' }} rounded-full px-3 py-1">{{ __('All seasons') }}</button>
            @foreach ($this->seasons as $option)
                <button type="button" wire:click="$set('season', {{ $option->id }})" wire:key="season-{{ $option->id }}" class="{{ $season === $option->id ? 'bg-club text-club-ink shadow' : 'text-ui-muted hover:text-ui-ink' }} rounded-full px-3 py-1">{{ $option->title }}</button>
            @endforeach
        </div>
        <div class="flex flex-wrap gap-1 rounded-full bg-ui-raised p-1 text-xs font-bold">
            @foreach ($criteria as $key => $label)
                @continue(in_array($key, ['clean_sheets'], true) && ! $sheets)
                <button type="button" wire:click="$set('by', '{{ $key }}')" class="{{ $by === $key ? 'bg-club text-club-ink shadow' : 'text-ui-muted hover:text-ui-ink' }} rounded-full px-3 py-1">{{ $units[$key] }}</button>
            @endforeach
        </div>
        @if ($teams !== [])
            <x-share-image :title="__(':name: where does he play best?', ['name' => $player->name])" data-share-for="#player-graphic" class="ms-auto text-ui-muted" />
        @endif
    </div>

    @if ($teams === [])
        <x-ui.card>
            <x-ui.text>{{ __('No team has fielded this player yet.') }}</x-ui.text>
        </x-ui.card>
    @else
        {{-- Gdzie gra najlepiej: trzy najlepsze drużyny jako karty --}}
        <section class="space-y-3">
            <h2 class="pg-poster text-3xl leading-none">{{ __('Where does he play') }} <span class="text-amber-500">{{ __('best?') }}</span></h2>
            <div class="grid gap-3 sm:grid-cols-3">
                @foreach (array_slice($teams, 0, 3) as $i => $team)
                    <a href="{{ $team['url'] }}" wire:navigate wire:key="top-{{ $team['user_id'] }}" class="{{ $frames[$i] }} relative block overflow-hidden rounded-2xl p-[3px] text-white shadow-md transition hover:-translate-y-0.5">
                        <span class="award-tile-in relative block h-full rounded-[13px] p-4">
                            <span class="relative flex items-start justify-between gap-2">
                                <span class="pg-poster text-4xl leading-none text-(--award-gold)">{{ $team['rank'] }}</span>
                                <span class="text-right">
                                    <span class="pg-poster block text-3xl leading-none">{{ $fmt($team['value']) }}</span>
                                    <span class="text-[10px] font-bold uppercase tracking-wider text-lech-200">{{ $units[$by] }}</span>
                                </span>
                            </span>
                            <span class="relative mt-3 block truncate text-lg font-bold">{{ $team['club'] }}</span>
                            <span class="relative mt-2 grid grid-cols-3 gap-2 text-[11px] text-lech-200">
                                <span><b class="block text-base text-white">{{ $fmt($team['experience']) }}</b>{{ __('Exp.') }}</span>
                                <span><b class="block text-base text-white">{{ $team['win_pct'] === null ? '—' : $fmt($team['win_pct']) . '%' }}</b>{{ __('Win %') }}</span>
                                <span><b class="block text-base text-white">{{ $fmt($team['fielded']) }}</b>{{ __('Apps') }}</span>
                            </span>
                        </span>
                    </a>
                @endforeach
            </div>
        </section>

        <x-lech-panel :title="__('All teams with :name', ['name' => $player->name])" :subtitle="$seasonTitle . ' · ' . $criteria[$by]" icon="users" flush :share="false">
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-zinc-50 text-[11px] font-bold uppercase tracking-wider text-ui-muted dark:bg-white/5">
                        <tr>
                            <th class="w-12 py-2 ps-4 text-left">#</th>
                            <th class="px-2 text-left">{{ __('Team') }}</th>
                            <th class="px-2 text-right" title="{{ __('Experience') }}">{{ __('Exp.') }}</th>
                            <th class="px-2 text-right" title="{{ __('Won matches of the club in which the player was fielded') }}">{{ __('Win %') }}</th>
                            <th class="px-2 text-right" title="{{ __('Attack points + defence points') }}">{{ __('Contr.') }}</th>
                            @if ($sheets)
                                <th class="hidden px-2 text-right sm:table-cell" title="{{ __('Clean sheets') }}">{{ __('CS') }}</th>
                            @else
                                <th class="hidden px-2 text-right sm:table-cell" title="{{ __('Goals') }}">G</th>
                                <th class="hidden px-2 text-right sm:table-cell" title="{{ __('Assists') }}">A</th>
                            @endif
                            <th class="pe-4 ps-2 text-right" title="{{ __('Appearances: matches in which the club fielded the player') }}">{{ __('Apps') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-ui-line">
                        @foreach ($teams as $team)
                            @php $isMine = $me && $team['user_id'] === $me; @endphp
                            <tr wire:key="team-{{ $team['user_id'] }}" class="{{ $isMine ? 'bg-amber-50 shadow-[inset_4px_0_0_#f59e0b] dark:bg-amber-500/10' : '' }}">
                                <td class="py-2 ps-4"><span class="{{ $team['rank'] <= 3 ? 'shirt-no' : 'bg-ui-raised text-ui-muted' }} grid size-7 place-items-center rounded-lg text-[12px] font-black tabular-nums">{{ $team['rank'] }}</span></td>
                                <td class="max-w-0 px-2 py-2"><a href="{{ $team['url'] }}" wire:navigate class="block truncate font-semibold hover:text-club hover:underline">{{ $team['club'] }}</a></td>
                                <td class="{{ $by === 'experience' ? 'font-black text-club' : '' }} px-2 text-right tabular-nums">{{ $fmt($team['experience']) }}</td>
                                <td class="px-2 text-right tabular-nums" title="{{ __(':won of :games', ['won' => $team['won'], 'games' => $team['games']]) }}">{{ $team['win_pct'] === null ? '—' : $fmt($team['win_pct']) . '%' }}</td>
                                <td class="{{ $by === 'contribution' ? 'font-black text-club' : '' }} px-2 text-right tabular-nums">{{ $fmt($team['contribution']) }}</td>
                                @if ($sheets)
                                    <td class="{{ $by === 'clean_sheets' ? 'font-black text-club' : '' }} hidden px-2 text-right tabular-nums sm:table-cell">{{ $team['clean_sheets'] }}</td>
                                @else
                                    <td class="{{ $by === 'goals' ? 'font-black text-club' : '' }} hidden px-2 text-right tabular-nums sm:table-cell">{{ $team['goals'] }}</td>
                                    <td class="{{ $by === 'assists' ? 'font-black text-club' : '' }} hidden px-2 text-right tabular-nums sm:table-cell">{{ $team['assists'] }}</td>
                                @endif
                                <td class="pe-4 ps-2 text-right tabular-nums text-ui-muted">{{ $team['fielded'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-lech-panel>

        {{-- Grafika 4:5 do udostępnienia (poza ekranem), przycisk wyżej wskazuje ją przez data-share-for --}}
        <div class="pointer-events-none fixed top-0 -left-[20000px] w-[540px]" aria-hidden="true">
            <x-player-graphic id="player-graphic" :star="$player" :rows="array_slice($teams, 0, PlayerGraphics::OWNERS + 1)" :owners="count($teams)" :by="$by" :scope="$seasonTitle"
                wire:key="player-graphic-{{ $season }}-{{ $by }}">
                <div data-share-hide><x-share-image :title="__(':name: where does he play best?', ['name' => $player->name])" /></div>
            </x-player-graphic>
        </div>
    @endif
</div>
