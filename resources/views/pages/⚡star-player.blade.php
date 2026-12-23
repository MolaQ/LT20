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
 * 04.12.2026: nagłówek jak grafika (karta zawodnika, „… w #LechTYPER”, łączne liczby, moja drużyna z miejscem),
 * bramkarz i obrońca: „Gdzie broni najlepiej?”.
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
     * Łączne liczby zawodnika we wszystkich drużynach (zakres sezonu): występy, bramki, asysty, czyste konta
     * i procent wygranych meczów, w których był wystawiony.
     *
     * @return array{fielded: int, goals: int, assists: int, clean_sheets: int, win_pct: ?float}
     */
    #[Computed]
    public function totals(): array
    {
        $row = \Illuminate\Support\Facades\DB::table('star_stats')
            ->where('season_id', $this->season ?: 0)
            ->where('lech_player_id', $this->playerId)
            ->selectRaw('COALESCE(SUM(fielded), 0) as fielded, COALESCE(SUM(goals), 0) as goals, COALESCE(SUM(assists), 0) as assists,
                COALESCE(SUM(clean_sheets), 0) as clean_sheets, COALESCE(SUM(won), 0) as won, COALESCE(SUM(games), 0) as games')
            ->first();
        $games = (int) ($row->games ?? 0);

        return [
            'fielded' => (int) ($row->fielded ?? 0),
            'goals' => (int) ($row->goals ?? 0),
            'assists' => (int) ($row->assists ?? 0),
            'clean_sheets' => (int) ($row->clean_sheets ?? 0),
            'win_pct' => $games > 0 ? round(100 * (int) $row->won / $games, 1) : null,
        ];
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
    $totals = $this->totals;
@endphp

<div class="flex w-full flex-col gap-6">
    {{-- Nagłówek (04.12.2026): karta zawodnika jak na grafice, duży tytuł „… w #LechTYPER”, łączne liczby we wszystkich
         drużynach (występy, czyste konta B i O, bramki, asysty, wygrane mecze z nim) i moja drużyna z miejscem. --}}
    <section class="player-hero relative grid gap-6 overflow-hidden rounded-3xl p-5 text-white sm:p-7 lg:grid-cols-[17rem_1fr] lg:gap-9">
        <div class="player-hero-card mx-auto w-full max-w-[17rem] rounded-[20px] p-1.5">
            <div class="player-hero-card-in relative flex h-80 flex-col overflow-hidden rounded-[15px] p-6">
                <span class="pg-poster text-[8.5rem] leading-[0.85] text-(--award-gold)">{{ $player->number ?? '–' }}</span>
                <span class="mt-1 text-sm font-bold uppercase tracking-[0.22em]">{{ $player->position->label() }}</span>
                <span class="pg-poster mt-auto text-5xl leading-[0.95]">{{ $player->name }}</span>
            </div>
        </div>
        <div class="relative min-w-0">
            <div class="text-xs font-bold uppercase tracking-[0.25em] text-lech-200">{{ __('Game stars') }} · {{ $seasonTitle }}</div>
            <h1 class="pg-poster mt-2 text-5xl leading-[0.95] [text-shadow:4px_4px_0_rgb(0_0_0/0.25)] sm:text-7xl">
                {{ $player->name }} <span class="text-(--award-gold)">{{ __('in :brand', ['brand' => '#' . config('club.hashtag')]) }}</span>
            </h1>
            @php
                $tiles = [[$totals['fielded'], __('Appearances in the game'), false]];
                if ($sheets) {
                    $tiles[] = [$totals['clean_sheets'], __('Clean sheets'), true];
                }
                $tiles[] = [$totals['goals'], __('Goals'), ! $sheets];
                $tiles[] = [$totals['assists'], __('Assists'), false];
                $tiles[] = [$totals['win_pct'] === null ? '—' : $fmt($totals['win_pct']) . '%', __('Won matches with him'), false];
            @endphp
            <div class="{{ count($tiles) === 5 ? 'sm:grid-cols-5' : 'sm:grid-cols-4' }} mt-6 grid grid-cols-2 gap-3">
                @foreach ($tiles as [$value, $label, $hot])
                    <div class="skew-box rounded-2xl bg-[rgb(4_16_44/0.5)] px-4 py-3">
                        <div class="pg-poster text-4xl leading-none {{ $hot ? 'text-(--award-gold)' : '' }}">{{ $value }}</div>
                        <div class="mt-1 text-[11px] font-bold uppercase tracking-[0.14em] text-lech-200">{{ $label }}</div>
                    </div>
                @endforeach
            </div>
            @if ($mine)
                <a href="{{ $mine['url'] }}" wire:navigate class="skew-box mt-4 inline-flex items-center gap-5 rounded-2xl bg-(--award-gold) px-5 py-3 text-[#1a1300]">
                    <span>
                        <span class="block text-[11px] font-extrabold uppercase tracking-[0.16em] opacity-70">{{ __('Your team') }}</span>
                        <span class="block text-xl font-extrabold">{{ $mine['club'] }}</span>
                    </span>
                    <span class="pg-poster text-4xl leading-none">{{ __(':n. place', ['n' => $mine['rank']]) }}</span>
                </a>
            @endif
        </div>
    </section>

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
        {{-- Gdzie gra (broni) najlepiej: trzy najlepsze drużyny jako duże karty, pierwsza najszersza i najwyższa --}}
        @php
            $heights = ['sm:h-72', 'sm:h-64', 'sm:h-60'];
            $cardKeys = array_values(array_filter(['fielded', $sheets ? 'clean_sheets' : 'goals', $sheets ? null : 'assists', 'contribution']));
            $cardKeys = array_slice($cardKeys, 0, 3);
        @endphp
        <section class="space-y-3">
            <h2 class="pg-poster text-4xl leading-none">{{ $sheets ? __('Where does he defend') : __('Where does he play') }} <span class="text-amber-500">{{ __('best?') }}</span></h2>
            <div class="grid items-end gap-4 sm:grid-cols-[1.25fr_1fr_1fr]">
                @foreach (array_slice($teams, 0, 3) as $i => $team)
                    <a href="{{ $team['url'] }}" wire:navigate wire:key="top-{{ $team['user_id'] }}" class="{{ $frames[$i] }} {{ $heights[$i] }} relative block overflow-hidden rounded-[20px] p-[5px] text-white shadow-md transition hover:-translate-y-0.5">
                        <span class="award-tile-in relative flex h-full flex-col rounded-[16px] p-5 sm:p-6">
                            <span class="relative flex items-start justify-between gap-2">
                                <span class="pg-poster text-6xl leading-[0.9] text-(--award-gold) sm:text-7xl">{{ $team['rank'] }}</span>
                                <span class="text-right">
                                    <span class="pg-poster block text-5xl leading-[0.9] sm:text-6xl">{{ $fmt($team['value']) }}</span>
                                    <span class="mt-1 block text-[11px] font-bold uppercase tracking-[0.14em] text-lech-200">{{ $units[$by] }}</span>
                                </span>
                            </span>
                            <span class="pg-poster relative mt-6 block truncate leading-none {{ $i === 0 ? 'text-4xl sm:text-5xl' : 'text-3xl sm:text-4xl' }} sm:mt-auto">{{ $team['club'] }}</span>
                            <span class="relative mt-3 grid grid-cols-4 gap-2 border-t border-white/20 pt-2.5">
                                @foreach ([...$cardKeys, 'win_pct'] as $key)
                                    <span>
                                        <b class="pg-poster block text-2xl leading-none {{ $key === 'win_pct' && $i === 0 ? 'text-(--award-gold)' : '' }}">{{ $key === 'win_pct' ? ($team['win_pct'] === null ? '—' : $fmt($team['win_pct']) . '%') : $fmt($team[$key]) }}</b>
                                        <span class="text-[11px] font-bold uppercase tracking-[0.1em] text-lech-200">{{ $key === 'win_pct' ? __('Win %') : ($units[$key] ?? '') }}</span>
                                    </span>
                                @endforeach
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
                            {{-- Miejsce i drużyna stoją w miejscu przy przewijaniu w bok (24.12.2026) --}}
                            <th class="pin-cell award-head sticky start-0 z-10 w-11 min-w-11 max-w-11 py-2 ps-3 pe-1 text-left">#</th>
                            <th class="pin-cell award-head award-sticky sticky start-11 z-10 px-2 text-left">{{ __('Team') }}</th>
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
                            <tr wire:key="team-{{ $team['user_id'] }}" class="{{ $isMine ? 'bg-amber-50 dark:bg-amber-500/10' : '' }}">
                                <td class="pin-cell {{ $isMine ? 'pin-mine shadow-[inset_4px_0_0_#f59e0b]' : '' }} sticky start-0 z-10 w-11 min-w-11 max-w-11 py-2 ps-3 pe-1"><span class="{{ $team['rank'] <= 3 ? 'shirt-no' : 'bg-ui-raised text-ui-muted' }} grid size-7 place-items-center rounded-lg text-[12px] font-black tabular-nums">{{ $team['rank'] }}</span></td>
                                <td class="pin-cell {{ $isMine ? 'pin-mine' : '' }} award-sticky sticky start-11 z-10 max-w-0 px-2 py-2 max-md:min-w-40"><span class="flex min-w-0 items-center gap-1.5"><x-crest :user-id="$team['user_id']" :size="18" /><a href="{{ $team['url'] }}" wire:navigate class="block truncate font-semibold hover:text-club hover:underline">{{ $team['club'] }}</a></span></td>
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
