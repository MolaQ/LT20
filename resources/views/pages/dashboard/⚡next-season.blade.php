<?php

use App\Actions\Seasons\BuildListFromPrevious;
use App\Enums\CompetitionType;
use App\Enums\League;
use App\Models\Bot;
use App\Models\Competition;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Support\Backyard;
use App\Support\Promotion;
use App\Support\Standings;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Podgląd listy na nowy sezon (Rozgrywki → Nowa lista): awanse, spadki i wypychanie botów (Promotion::applyTree)
 * liczone na aktualnych tabelach bieżącego sezonu. W trakcie sezonu to prognoza, po ostatniej kolejce wynik.
 * Nic nie zapisuje; listę buduje dopiero „Zbuduj listę z poprzedniego sezonu” w sezonach.
 * Nowy wygląd (2.12.2026): baner z liczbami (gracze, boty, awanse, spadki, pauzujące boty), filtr ruchów
 * i wyszukiwarka zespołu po stronie przeglądarki.
 * Rotacja botów (13.12.2026): najsłabsze boty lig ostatniego poziomu, które zejdą do kolejki oczekujących
 * (BuildListFromPrevious::rotationSlots, liczba z ustawień nowego sezonu), z nazwą bota z kolejki, który wejdzie.
 */
new class extends Component
{
    public function render(): View
    {
        return $this->view()->title(__('Next season list'));
    }

    /**
     * Nowe ligi: nazwa i zespoły z kierunkiem zmiany (up, down, same), poprzednią ligą i znacznikiem pauzy bota.
     *
     * @return array{season: ?Season, leagues: list<array{name: string, rows: list<array{name: string, bot: bool, move: string, from: string, rests: bool, rotates: string|null}>}>, humans: int, bots: int, size: int, perLeague: int}
     */
    #[Computed]
    public function preview(): array
    {
        $season = Season::current();
        $empty = ['season' => $season, 'leagues' => [], 'humans' => 0, 'bots' => 0, 'size' => 0, 'perLeague' => 0];
        if (! $season) {
            return $empty;
        }

        $competitions = Competition::where('season_id', $season->id)
            ->whereIn('type', [CompetitionType::League->value, CompetitionType::Swiss->value])
            ->get()
            ->all();
        $tree = Standings::projectedTree($competitions);
        if ($tree === []) {
            return $empty;
        }

        $result = Promotion::applyTree($tree);
        $keys = array_map(strval(...), array_keys($tree));
        $rankOfKey = array_flip($keys);
        $fromKey = [];
        $human = [];
        foreach ($tree as $key => $league) {
            foreach ($league['teams'] as $team) {
                $fromKey[$team['id']] = (string) $key;
                $human[$team['id']] = $team['human'];
            }
        }

        $humans = count(array_filter($human));
        $size = SeasonTeam::listSize($humans);
        $teams = SeasonTeam::with(['user:id,name,team_name', 'bot:id,name'])->whereIn('id', array_keys($fromKey))->get()->keyBy('id');

        // Wolne boty z kolejki oczekujących, jak przy budowie listy: najpierw miejsca graczy, którzy już nie grają,
        // potem rotacja najsłabszych botów ostatniego poziomu (BuildListFromPrevious).
        $freeBots = Bot::whereNotIn('id', $teams->pluck('bot_id')->filter())->queue()->pluck('name')->all();
        $perLeague = Season::where('number', '>', $season->number)->orderBy('number')->value('rotated_bots')
            ?? BuildListFromPrevious::ROTATED_PER_LEAGUE;

        $leagues = [];
        $position = 0;
        $keptBots = []; // miejsce => [indeks ligi, indeks wiersza]: boty grające dalej na swoim miejscu
        foreach ($result as $key => $ids) {
            $rows = [];
            foreach ($ids as $id) {
                $position++;
                $from = $fromKey[$id] ?? (string) $key;
                $isHuman = $human[$id] ?? false;
                $rests = $position > $size;
                if (! $isHuman && ! $rests) {
                    if ($teams->get($id)?->bot_id) {
                        $keptBots[$position] = [count($leagues), count($rows)];
                    } else {
                        array_shift($freeBots);
                    }
                }
                $rows[] = [
                    'name' => (string) ($teams->get($id)?->name ?? '?'),
                    'bot' => ! $isHuman,
                    'move' => $rankOfKey[(string) $key] < $rankOfKey[$from] ? 'up' : ($rankOfKey[(string) $key] > $rankOfKey[$from] ? 'down' : 'same'),
                    'from' => $this->leagueName($from),
                    'rests' => $rests,
                    'rotates' => null,
                ];
            }
            $leagues[] = ['name' => $this->leagueName((string) $key), 'rows' => $rows];
        }

        // Rotacja: bot schodzi do kolejki, a na jego miejsce wchodzi bot czekający najdłużej (nazwa w 'rotates').
        foreach (BuildListFromPrevious::rotationSlots(array_keys($keptBots), min($position, $size), (int) $perLeague) as $slot) {
            $incoming = array_shift($freeBots);
            if ($incoming === null) {
                break;
            }
            [$league, $row] = $keptBots[$slot];
            $leagues[$league]['rows'][$row]['rotates'] = (string) $incoming;
        }

        return ['season' => $season, 'leagues' => $leagues, 'humans' => $humans, 'bots' => count($human) - $humans, 'size' => $size, 'perLeague' => (int) $perLeague];
    }

    /** Nazwa ligi z klucza drzewa: '1'..'10', '11' (stara podwórkowa), 'p1', 'p2' … */
    private function leagueName(string $key): string
    {
        return str_starts_with($key, 'p') ? Backyard::name((int) substr($key, 1)) : League::from((int) $key)->label();
    }
}; ?>

@php
    $preview = $this->preview;
    $rows = collect($preview['leagues'])->pluck('rows')->collapse();
    $ups = $rows->where('move', 'up')->count();
    $downs = $rows->where('move', 'down')->count();
    $resting = $rows->where('rests', true)->count();
    $rotating = $rows->whereNotNull('rotates')->count();
@endphp

<div class="flex w-full flex-col gap-6" x-data="{ show: 'all', q: '' }">
    <x-admin-hero :title="__('Next season list')" icon="arrows-up-down" :eyebrow="$preview['season']?->title"
        :subtitle="__('Promotions, relegations and pushing out the bots, counted on the current tables. During the season it is a forecast, after the last matchday the result. Nothing is saved here.')">
        @if ($preview['leagues'] !== [])
            <div class="grid grid-cols-2 gap-3 lg:grid-cols-5">
                <x-admin-hero-stat :label="__('List size')" :value="$preview['size']" />
                <x-admin-hero-stat :label="__('Players')" :value="$preview['humans']" tone="good" />
                <x-admin-hero-stat :label="__('Promotions') . ' / ' . __('Relegations')" :value="$ups . ' / ' . $downs" />
                <x-admin-hero-stat :label="__('Bots resting a season')" :value="$resting" :tone="$resting > 0 ? 'warn' : null" />
                <x-admin-hero-stat :label="__('Bots rotating with the queue')" :value="$rotating . ' (' . __(':count per league', ['count' => $preview['perLeague']]) . ')'" />
            </div>
        @endif
    </x-admin-hero>

    @if ($preview['leagues'] === [])
        <x-ui.callout icon="information-circle">{{ __('No league tables in the current season yet.') }}</x-ui.callout>
    @else
        {{-- Filtr ruchów i wyszukiwarka zespołu (bez zapytań do serwera) --}}
        <div class="flex flex-wrap items-center gap-2 rounded-2xl border border-ui-line bg-ui-surface p-3">
            <div class="flex flex-wrap gap-1.5" role="radiogroup" aria-label="{{ __('Show') }}">
                @foreach (['all' => [__('All'), $rows->count()], 'up' => [__('Promotion'), $ups], 'down' => [__('Relegation'), $downs], 'rests' => [__('rests a season'), $resting], 'rotates' => [__('rotates with the queue'), $rotating]] as $key => [$label, $count])
                    <button type="button" role="radio" x-on:click="show = @js($key)" :aria-checked="show === @js($key)"
                        class="rounded-full px-3 py-1.5 text-sm font-semibold transition first-letter:uppercase"
                        :class="show === @js($key) ? 'bg-(--club-deep) text-white' : 'bg-ui-raised text-ui-muted hover:text-ui-ink'">
                        {{ $label }} <span class="ms-0.5 tabular-nums opacity-70">{{ $count }}</span>
                    </button>
                @endforeach
            </div>
            <div class="w-full sm:ms-auto sm:w-64">
                <x-ui.input x-model="q" icon="magnifying-glass" :placeholder="__('Find a team...')" :aria-label="__('Find a team')" />
            </div>
        </div>

        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
            @foreach ($preview['leagues'] as $league)
                @php($leagueUps = collect($league['rows'])->where('move', 'up')->count())
                @php($leagueDowns = collect($league['rows'])->where('move', 'down')->count())
                @php($leagueRotations = collect($league['rows'])->whereNotNull('rotates')->count())
                <section class="overflow-hidden rounded-2xl border border-ui-line bg-ui-surface" wire:key="next-{{ $loop->index }}">
                    <header class="relative flex items-center gap-3 overflow-hidden bg-(--club-deep) px-4 py-2.5 text-white">
                        <span class="ui-stripes pointer-events-none absolute inset-0"></span>
                        <span class="relative grid size-7 place-items-center rounded-lg bg-white/10 text-xs font-bold tabular-nums">{{ $loop->iteration }}</span>
                        <h2 class="relative min-w-0 flex-1 truncate font-display text-sm font-bold">{{ $league['name'] }}</h2>
                        <span class="relative flex gap-2 text-xs font-semibold tabular-nums">
                            @if ($leagueUps)<span class="text-emerald-300">▲ {{ $leagueUps }}</span>@endif
                            @if ($leagueDowns)<span class="text-red-300">▼ {{ $leagueDowns }}</span>@endif
                            @if ($leagueRotations)<span class="text-amber-300" title="{{ __('Bots going to the waiting queue') }}">↻ {{ $leagueRotations }}</span>@endif
                        </span>
                    </header>
                    <ol class="divide-y divide-ui-line text-sm">
                        @foreach ($league['rows'] as $row)
                            <li class="flex items-center gap-2 px-4 py-1.5 transition"
                                x-show="(show === 'all' || show === @js($row['move']) || (show === 'rests' && @js($row['rests'])) || (show === 'rotates' && @js($row['rotates'] !== null))) && (q.length < 2 || @js(mb_strtolower($row['name'])).includes(q.toLowerCase()))"
                                @class(['bg-green-500/5' => $row['move'] === 'up', 'bg-red-500/5' => $row['move'] === 'down'])>
                                <span class="w-5 shrink-0 text-right text-xs tabular-nums text-ui-muted">{{ $loop->iteration }}.</span>
                                <span @class(['min-w-0 flex-1 truncate', 'italic text-ui-muted' => $row['bot'], 'font-medium' => !$row['bot'], 'line-through' => $row['rests'] || $row['rotates'] !== null])>{{ $row['name'] }}</span>
                                @if ($row['bot'])
                                    <x-ui.badge size="sm" color="zinc">{{ __('Bot') }}</x-ui.badge>
                                @endif
                                @if ($row['rotates'] !== null)
                                    <span class="flex shrink-0 items-center gap-1 rounded-md bg-amber-500/10 px-1.5 py-0.5 text-[11px] font-semibold text-amber-700 dark:text-amber-300" title="{{ __('Goes to the waiting queue, :bot comes in', ['bot' => $row['rotates']]) }}">
                                        ↻ <span class="max-w-24 truncate">{{ $row['rotates'] }}</span>
                                    </span>
                                @endif
                                @if ($row['move'] !== 'same')
                                    <span @class(['flex shrink-0 items-center gap-1 rounded-md px-1.5 py-0.5 text-[11px] font-semibold', 'bg-green-500/10 text-green-700 dark:text-green-400' => $row['move'] === 'up', 'bg-red-500/10 text-red-700 dark:text-red-400' => $row['move'] === 'down']) title="{{ $row['from'] }}">
                                        <x-ui.icon :name="$row['move'] === 'up' ? 'arrow-up' : 'arrow-down'" variant="micro" class="size-3" />
                                        <span class="max-w-24 truncate">{{ $row['from'] }}</span>
                                    </span>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                </section>
            @endforeach
        </div>
    @endif
</div>
