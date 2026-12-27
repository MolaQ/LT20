<?php

use App\Models\Competition;
use App\Models\Season;
use App\Support\AwardRace;
use App\Support\HallOfFame;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Wyścig o nagrody (/nagrody, 20.11.2026): klasyfikacje nagród indywidualnych bieżącego sezonu na żywo
 * (Support\AwardRace): MVP, Złota Piłka, Złoty But, Złote Rękawice, Boiskowi chuligani, Fair Play (11.12.2026, mniej = lepiej,
 * drużyny poza klasyfikacją pod kreską) i królowie strzelców lig.
 * Zalogowany widzi u góry swoje miejsca we wszystkich nagrodach, a tabela otwiera się na stronie z jego zespołem.
 * Tabela: 10, 20 albo 50 wierszy na stronę (?ile=, domyślnie 20), wyszukiwarka, filtry „Moja liga” i „Bez botów”, strzałki zmiany miejsca po ostatniej kolejce.
 */
new #[Layout('layouts::public')] class extends Component {
    use WithPagination;

    /** Parametr strony w adresie (?strona=3). */
    private const PAGE = 'strona';

    /** Do wyboru: ile wierszy tabeli na stronę. */
    private const PER_PAGE = [10, 20, 50];

    #[Url(as: 'ile', except: 20)]
    public int $perPage = 20;

    /** mvp, golden_ball, golden_boot, golden_gloves albo scorers (królowie strzelców lig). */
    #[Url(as: 'nagroda', except: 'mvp')]
    public string $award = 'mvp';

    /** Liga w zakładce strzelców (id rozgrywek, 0 = liga zalogowanego albo Ekstraklasa). */
    #[Url(as: 'liga', except: 0)]
    public int $league = 0;

    public string $search = '';

    /** all, league (moja liga) albo humans (bez botów). */
    public string $filter = 'all';

    /** Sortowanie pełnej tabeli po kliknięciu w nagłówek: '' = kolejność rankingu, inaczej klucz kolumny. */
    public string $sort = '';

    /** Kierunek sortowania: 1 rosnąco, -1 malejąco. */
    public int $dir = 1;

    /** Kolumny, po których można sortować tabelę. */
    private const SORTS = ['rank', 'name', 'move', 'outcomes', 'attack', 'defense', 'minutes', 'cards', 'place', 'played', 'won', 'drawn', 'lost', 'diff', 'answered', 'hits', 'tip', 'players_att', 'q_att', 'players_def', 'q_def', 'singles', 'doubles', 'red', 'exact_hits', 'diff_hits', 'outcome_hits', 'tips', 'value'];

    public function mount(?string $award_slug = null): void
    {
        abort_unless(\App\Support\Modules::enabled(\App\Support\Modules::AWARDS), 404);
        // Przyjazny adres /nagrody/golden-boot (myślniki zamiast podkreśleń); stare ?nagroda= działa dalej.
        if ($award_slug !== null) {
            $this->award = str_replace('-', '_', $award_slug);
        }
        if (! in_array($this->award, [...AwardRace::keys(), 'scorers'], true)) {
            $this->award = 'mvp';
        }
        if (! isset($this->leagues[$this->league])) {
            $this->league = $this->defaultLeague();
        }
        if (! in_array($this->perPage, self::PER_PAGE, true)) {
            $this->perPage = 20;
        }
        if (request()->query(self::PAGE) === null) {
            $this->jumpToMe();
        }
    }

    public function render(): View
    {
        // Opis dla wyszukiwarek i podglądu linku (App\Support\Seo).
        \App\Support\Seo::description(__('Who will win the Season MVP, the Golden Ball, the Golden Boot and the Golden Gloves? The tables are updated after every settled matchday. The awards go to the trophy cabinet and give Hall of Fame points.'));

        return $this->view()->title(__('Race for the awards'));
    }

    public function updated(string $property): void
    {
        if ($property === 'perPage') {
            // Zmiana liczby wierszy: od pierwszej strony, wyszukiwarka i filtry zostają.
            if (! in_array($this->perPage, self::PER_PAGE, true)) {
                $this->perPage = 20;
            }
            $this->resetPage(self::PAGE);
            unset($this->pageItems);

            return;
        }
        if ($property === 'award') {
            $this->reset('sort', 'dir');
        }
        if (in_array($property, ['award', 'league', 'search', 'filter'], true)) {
            if (! in_array($this->filter, ['all', 'league', 'humans'], true)) {
                $this->filter = 'all';
            }
            if ($property === 'league' && ! isset($this->leagues[$this->league])) {
                $this->league = $this->defaultLeague();
            }
            $this->resetPage(self::PAGE);
            unset($this->ranking, $this->filtered, $this->pageItems);
        }
    }

    public function show(string $award): void
    {
        $this->award = in_array($award, [...AwardRace::keys(), 'scorers'], true) ? $award : 'mvp';
        $this->reset('sort', 'dir');
        $this->jumpToMe();
    }

    /**
     * Sortuje tabelę po kolumnie: pierwsze kliknięcie od najlepszego (nazwa i miejsce rosnąco, liczby malejąco),
     * kolejne odwraca kierunek, trzecie wraca do kolejności rankingu.
     */
    public function sortBy(string $key): void
    {
        if (! in_array($key, self::SORTS, true)) {
            return;
        }
        $first = in_array($key, ['rank', 'name', 'place'], true) || ($key === 'value' && $this->award === 'fair_play') ? 1 : -1;
        if ($this->sort !== $key) {
            [$this->sort, $this->dir] = [$key, $first];
        } elseif ($this->dir === $first) {
            $this->dir = -$first;
        } else {
            $this->reset('sort', 'dir');
        }
        $this->resetPage(self::PAGE);
        unset($this->filtered, $this->pageItems);
    }

    /** Strona tabeli z zespołem zalogowanego gracza (czyści wyszukiwarkę, filtry i sortowanie). */
    public function jumpToMe(): void
    {
        $this->reset('search', 'filter', 'sort', 'dir');
        unset($this->ranking, $this->filtered, $this->pageItems);

        $me = $this->myTeamId();
        $index = $me ? $this->filtered->search(fn ($row) => $row['team_id'] === $me) : false;
        $this->setPage($index === false ? 1 : (int) floor($index / $this->perPage) + 1, self::PAGE);
        unset($this->pageItems);
    }

    #[Computed]
    public function season(): ?Season
    {
        return AwardRace::season();
    }

    /** @return array{last: int|null, remaining: int, rows: array<int, array<string, mixed>>} */
    #[Computed]
    public function race(): array
    {
        return $this->season ? AwardRace::data($this->season) : ['last' => null, 'remaining' => 0, 'rows' => []];
    }

    /** @return array<int, array{name: string, tier: int}> */
    #[Computed]
    public function leagues(): array
    {
        return $this->season ? AwardRace::leagues($this->season) : [];
    }

    /** Miejsce zalogowanego gracza w sezonie (id season_team) albo null. */
    public function myTeamId(): ?int
    {
        $user = auth()->id();
        if (! $user) {
            return null;
        }

        foreach ($this->race['rows'] as $row) {
            if ($row['user_id'] === $user) {
                return $row['team_id'];
            }
        }

        return null;
    }

    /** Liga zalogowanego (jego rozgrywki ligowe), inaczej pierwsza z listy (Ekstraklasa). */
    private function defaultLeague(): int
    {
        $me = $this->myTeamId();
        $own = $me && $this->season ? AwardRace::leagueOf($this->season, $me) : null;

        return $own ?? (int) array_key_first($this->leagues);
    }

    /** @return list<array<string, mixed>> */
    #[Computed]
    public function ranking(): array
    {
        if (! $this->season) {
            return [];
        }

        if ($this->award === 'scorers') {
            $competition = Competition::where('season_id', $this->season->id)->find($this->league);

            return $competition ? AwardRace::scorers($competition) : [];
        }

        return AwardRace::ranking($this->season, $this->award);
    }

    #[Computed]
    public function filtered(): Collection
    {
        $needle = mb_strtolower(trim($this->search));
        $me = $this->myTeamId();
        $tier = $me ? ($this->race['rows'][$me]['tier'] ?? null) : null;

        return collect($this->ranking)
            ->when(mb_strlen($needle) >= 2, fn ($rows) => $rows->filter(fn ($row) => str_contains(mb_strtolower($row['name']), $needle)))
            ->when($this->filter === 'humans', fn ($rows) => $rows->reject(fn ($row) => $row['bot']))
            ->when($this->filter === 'league' && $tier !== null && $this->award !== 'scorers', fn ($rows) => $rows->filter(fn ($row) => $row['tier'] === $tier))
            ->when(in_array($this->sort, self::SORTS, true), fn ($rows) => $rows->sort(function ($a, $b) {
                // Puste wartości (np. brak miejsca poza klasyfikacją) zawsze na końcu, remis według rankingu.
                $x = $this->sort === 'name' ? mb_strtolower((string) $a['name']) : ($a[$this->sort] ?? null);
                $y = $this->sort === 'name' ? mb_strtolower((string) $b['name']) : ($b[$this->sort] ?? null);
                if ($x === null || $y === null) {
                    return ($x === null) <=> ($y === null);
                }

                return ($x <=> $y) * $this->dir;
            }))
            ->values();
    }

    #[Computed]
    public function pageItems(): LengthAwarePaginator
    {
        $current = max(1, (int) $this->getPage(self::PAGE));

        return new LengthAwarePaginator($this->filtered->forPage($current, $this->perPage)->values(), $this->filtered->count(), $this->perPage, $current, ['pageName' => self::PAGE]);
    }

    /**
     * Moje miejsca we wszystkich nagrodach: miejsce, wynik, zmiana i ile brakuje do celu (podium, top 10) albo przewaga lidera.
     *
     * @return array<string, array<string, mixed>>
     */
    #[Computed]
    public function mine(): array
    {
        $me = $this->myTeamId();
        if (! $me || ! $this->season) {
            return [];
        }

        $out = [];
        foreach (AwardRace::keys() as $award) {
            $rows = AwardRace::ranking($this->season, $award);
            $index = array_search($me, array_column($rows, 'team_id'), true);
            if ($index === false) {
                continue;
            }
            $row = $rows[$index];
            if ($row['rank'] === null) {
                continue; // Fair Play: poza klasyfikacją
            }
            $rows = array_values(array_filter($rows, fn ($r) => $r['rank'] !== null));
            $fair = $award === 'fair_play';
            $target = match (true) {
                $row['rank'] === 1 => null,
                $row['rank'] <= 3 => 1,
                $row['rank'] <= 10 => 3,
                default => 10,
            };
            $out[$award] = $row + [
                'target' => $target,
                // Fair Play: mniej = lepiej, więc różnica odwrotnie.
                'gap' => AwardRace::show($award, $fair
                    ? ($target ? max(0, $row['value'] - $rows[$target - 1]['value']) : (isset($rows[1]) ? $rows[1]['value'] - $row['value'] : 0))
                    : ($target ? max(0, $rows[$target - 1]['value'] - $row['value']) : (isset($rows[1]) ? $row['value'] - $rows[1]['value'] : 0))),
                'total' => count($rows),
            ];
        }

        return $out;
    }

    /** Podium każdej nagrody. @return array<string, list<array<string, mixed>>> */
    #[Computed]
    public function podiums(): array
    {
        if (! $this->season) {
            return [];
        }

        return collect(AwardRace::keys())
            ->mapWithKeys(fn ($award) => [$award => array_values(array_filter(array_slice(AwardRace::ranking($this->season, $award), 0, 3), fn ($row) => $row['rank'] !== null && ($award === 'fair_play' || $row['value'] > 0)))])
            ->all();
    }

    #[Computed]
    public function icons(): array
    {
        $icons = HallOfFame::iconUrls();
        // Królowie strzelców nie mają własnego pucharu: puchar króla strzelców wybranej ligi,
        // a bez niego pierwszy dostępny puchar króla strzelców (zwykle najwyższej ligi).
        $tier = $this->leagues[$this->league]['tier'] ?? null;
        $scorers = collect($icons)->filter(fn ($url, $key) => str_starts_with((string) $key, 'top_scorer_'))->sortKeys(SORT_NATURAL);
        $icon = ($tier !== null ? ($icons['top_scorer_'.$tier] ?? null) : null) ?? $scorers->first();
        if ($icon !== null) {
            $icons['scorers'] = $icon;
        }

        return $icons;
    }
}; ?>

@php
    $meta = \App\Support\AwardRace::meta();
    // Król Sparingów (12.12.2026): obok nagród, tabela sparingów sezonu (AwardRace::ranking z kluczem friendlies).
    if (\App\Support\Friendlies::on()) {
        $meta[\App\Support\AwardRace::FRIENDLIES] = ['label' => __('Friendlies champion'), 'icon' => 'trophy', 'grad' => 'from-fuchsia-700 to-purple-900',
            'short' => __('Points in friendlies: 3 for a win, 1 for a draw'),
            'rule' => __('One table for everyone who plays friendlies: 3 points for a win, 1 for a draw. The best team at the end of the season wins the Friendlies champion trophy.'), 'unit' => __('Pts')];
    }
    $tabs = $meta + ['scorers' => ['label' => __('Top scorers'), 'icon' => 'flag', 'grad' => 'from-sky-500 to-blue-700', 'rule' => __('Most goals in the league table. On a tie the higher place wins.')]];
    $current = $tabs[$award];
    $myTeam = $this->myTeamId();
    $race = $this->race;
    $leader = ($this->ranking[0]['rank'] ?? null) !== null ? $this->ranking[0]['value'] : 0;
    // Fair Play: próg minut do klasyfikacji liczony od najbardziej zapracowanej drużyny.
    $fairMax = $award === 'fair_play' ? max(array_column($this->ranking, 'minutes') ?: [0]) : 0;
    $leagueName = fn (int $tier) => \App\Enums\League::tryFrom($tier)?->label() ?? '';
    $myRow = $myTeam ? collect($this->ranking)->firstWhere('team_id', $myTeam) : null;
    $myOnPage = $myRow && $this->pageItems->contains('team_id', $myTeam);
@endphp

<div class="flex w-full flex-col gap-6">
    <x-page-banner :eyebrow="$this->season ? ($race['last'] ? __(':season · after matchday :number', ['season' => $this->season->title, 'number' => $race['last']]) : $this->season->title) : __('Individual awards')"
        :title="__('Race for the awards')"
        :subtitle="__('Who will win the Season MVP, the Golden Ball, the Golden Boot and the Golden Gloves? The tables are updated after every settled matchday. The awards go to the trophy cabinet and give Hall of Fame points.')">
        <x-slot:aside>
            <div class="grid grid-cols-2 gap-2 text-center">
                <div class="rounded-xl bg-white/10 px-4 py-2">
                    <div class="text-2xl font-black tabular-nums">{{ $race['remaining'] }}</div>
                    <div class="text-[11px] font-semibold uppercase tracking-wider opacity-75">{{ __('Matchdays left') }}</div>
                </div>
                <div class="rounded-xl bg-white/10 px-4 py-2">
                    <div class="text-2xl font-black tabular-nums">{{ count($race['rows']) }}</div>
                    <div class="text-[11px] font-semibold uppercase tracking-wider opacity-75">{{ __('Teams in the race') }}</div>
                </div>
            </div>
        </x-slot:aside>
    </x-page-banner>

    @if (! $race['last'])
        <x-ui.card>
            <x-ui.text>{{ __('The race starts after the first settled matchday of the season.') }}</x-ui.text>
        </x-ui.card>
    @else
        {{-- Moje miejsca: bez szukania i przewijania --}}
        @if ($this->mine !== [])
            <section data-share-target class="rounded-2xl border-2 border-amber-300 bg-amber-50 p-4 dark:border-amber-400/40 dark:bg-amber-500/10">
                <div class="mb-3 flex items-center gap-2 text-sm font-bold text-amber-900 dark:text-amber-200">
                    <x-ui.icon name="user" variant="mini" class="size-5" />
                    <span class="min-w-0 flex-1">{{ __('Your places: :team', ['team' => $race['rows'][$myTeam]['name']]) }}</span>
                    <x-share-image :title="__('My places in the race for the awards')" />
                </div>
                {{-- Siatka (27.12.2026, po dodaniu trofeum pory roku 10 nagród nie mieściło się w jednym rzędzie): na telefonie po dwie,
                     na tablecie po trzy, na komputerze po pięć w rzędzie, karty równej szerokości. --}}
                <div class="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-5">
                    @foreach ($this->mine as $key => $row)
                        <button type="button" wire:click="show('{{ $key }}')" wire:key="mine-{{ $key }}"
                            class="flex min-w-0 flex-col items-stretch justify-start rounded-xl bg-ui-surface p-3 text-left shadow-sm ring-1 ring-amber-200 transition hover:ring-amber-400 dark:ring-amber-400/20">
                            {{-- Karty wyrównane do góry (11.12.2026): ikona, miejsce i opis w tej samej linii w każdej karcie --}}
                            <span class="flex min-h-8 items-center gap-2">
                                @if (isset($this->icons[$key]))
                                    <img loading="lazy" decoding="async" src="{{ $this->icons[$key] }}" alt="{{ __('Trophy') }}" class="size-9 shrink-0 object-contain drop-shadow">
                                @else
                                    <span class="grid size-7 shrink-0 place-items-center rounded-lg bg-(--club-primary) text-white"><x-ui.icon :name="$meta[$key]['icon']" variant="micro" /></span>
                                @endif
                                <span class="line-clamp-2 text-xs font-semibold leading-tight text-ui-muted" title="{{ $meta[$key]['label'] }}">{{ $meta[$key]['label'] }}</span>
                            </span>
                            <span class="mt-2 flex items-baseline gap-2">
                                <span class="text-2xl font-black tabular-nums text-ui-ink">{{ $row['rank'] }}.</span>
                                <span class="text-xs text-ui-muted">{{ __('of :count', ['count' => $row['total']]) }}</span>
                                @include('partials.award-move', ['move' => $row['move'], 'class' => 'ms-auto'])
                            </span>
                            <span class="mt-1 block text-xs text-ui-muted">
                                @if ($key === 'fair_play')
                                    {{ __(':value pts/1000 min', ['value' => \App\Support\AwardRace::show($key, $row['value'])]) }} ·
                                @else
                                    {{ trans_choice(':count pt|:count pts', $row['value'], ['count' => $row['value']]) }} ·
                                @endif
                                <span class="font-semibold text-ui-ink">
                                    @if ($row['target'] === null)
                                        {{ __('leader, :gap ahead', ['gap' => $row['gap']]) }}
                                    @elseif ($row['target'] === 1)
                                        {{ __(':gap to the lead', ['gap' => $row['gap']]) }}
                                    @elseif ($row['target'] === 3)
                                        {{ __(':gap to the podium', ['gap' => $row['gap']]) }}
                                    @else
                                        {{ __(':gap to the top 10', ['gap' => $row['gap']]) }}
                                    @endif
                                </span>
                            </span>
                        </button>
                    @endforeach
                </div>
            </section>
        @endif

        {{-- Podium nagród (z ikonami pucharów z panelu, bez nich z domyślnym pucharem), z przyciskiem obrazka na sociale --}}
        <section data-share-target class="space-y-2">
        <div class="flex items-center justify-between gap-2">
            <h2 class="text-sm font-bold uppercase tracking-wider text-ui-muted">{{ __('Race leaders') }}</h2>
            <x-share-image :title="__('Race for the awards')" class="text-ui-muted" />
        </div>
        {{-- Wszystkie nagrody naraz: 9 nagród to trzy rzędy po trzy (17.12.2026); klik pokazuje pełną tabelę niżej. --}}
        <div data-rotate-grid class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($this->podiums as $key => $podium)
                <button type="button" wire:click="show('{{ $key }}')" wire:key="podium-{{ $key }}" data-rotate-item
                    x-on:click="setTimeout(() => document.getElementById('pelna-tabela')?.scrollIntoView({ behavior: 'smooth', block: 'start' }), 350)"
                    class="award-tile relative overflow-hidden rounded-2xl p-[3px] text-left text-white shadow-md transition hover:-translate-y-0.5">
                    {{-- Styl kart kolekcjonerskich (03.12.2026): wszystkie nagrody w barwach klubu w złotej ramce, różni je nazwa i puchar --}}
                    <span class="award-tile-in relative block h-full rounded-[13px] p-4">
                    {{-- Nagłówek: opis z lewej, puchar z prawej we własnej kolumnie, żeby nie nachodził na tekst (26.11.2026) --}}
                    <span class="relative flex items-start gap-2">
                        <span class="min-w-0 flex-1">
                            <span class="pg-poster block text-xl leading-none">{{ $meta[$key]['label'] }}</span>
                            <span class="mt-1 block text-[11px] text-lech-200">{{ $meta[$key]['short'] }}</span>
                        </span>
                        @if (isset($this->icons[$key]))
                            <img loading="lazy" decoding="async" src="{{ $this->icons[$key] }}" alt="{{ __('Trophy') }}" title="{{ __('Trophy') }}" class="pointer-events-none -mt-1 size-14 shrink-0 object-contain drop-shadow-lg">
                        @else
                            <x-ui.icon name="trophy" class="pointer-events-none -mt-1 size-12 shrink-0 text-white/25" />
                        @endif
                    </span>
                    <span class="relative mt-3 block space-y-1.5">
                        @forelse ($podium as $i => $row)
                            <span class="{{ $i === 0 ? 'text-base font-bold' : 'text-sm text-lech-100' }} flex items-center gap-2">
                                <span class="pg-poster w-4 shrink-0 text-center {{ $i === 0 ? 'text-lg text-(--award-gold)' : 'text-white/60' }}">{{ $row['rank'] }}</span>
                                <x-crest :user-id="$row['user_id'] ?? null" :bot="$row['bot'] ?? false" :size="18" />
                                <span class="{{ $row['bot'] ? 'italic' : '' }} min-w-0 flex-1 truncate">{{ $row['name'] }}</span>
                                <span class="pg-poster tabular-nums {{ $i === 0 ? 'text-xl text-(--award-gold)' : '' }}">{{ \App\Support\AwardRace::show($key, $row['value']) }}</span>
                            </span>
                        @empty
                            <span class="block text-sm text-white/80">{{ __('No points yet.') }}</span>
                        @endforelse
                    </span>
                    </span>
                </button>
            @endforeach
        </div>
        </section>

        {{-- Zdobywcy pór roku (27.12.2026): ostatnie zakończone pory roku z trofeum i zwycięzcą (YearSeasons::honours),
             obok grafika najnowszego zdobywcy na sociale (poza ekranem, trafia też do galerii grafik w panelu). --}}
        @php
            $honours = array_slice(\App\Support\YearSeasons::honours(), 0, 4);
        @endphp
        @if ($honours !== [])
            <section class="space-y-2">
                <h2 class="text-sm font-bold uppercase tracking-wider text-ui-muted">{{ __('Seasons of the year winners') }}</h2>
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    @foreach ($honours as $honour)
                        <div class="flex items-start gap-3 rounded-2xl border border-ui-line bg-ui-surface p-3 shadow-sm" wire:key="honour-{{ $honour['trophy'] }}-{{ $honour['period']['year'] }}">
                            @if (isset($this->icons[$honour['trophy']]))
                                <img loading="lazy" decoding="async" src="{{ $this->icons[$honour['trophy']] }}" alt="{{ __('Trophy') }}" class="size-14 shrink-0 object-contain drop-shadow">
                            @else
                                <span class="grid size-14 shrink-0 place-items-center rounded-xl bg-ui-raised text-ui-muted"><x-ui.icon name="trophy" /></span>
                            @endif
                            <span class="min-w-0 flex-1">
                                <span class="block font-bold leading-tight text-ui-ink">{{ $honour['name'] }}</span>
                                <span class="block text-xs text-ui-muted">{{ $honour['label'] }}</span>
                                @foreach ($honour['winners'] as $winner)
                                    <a href="{{ route('team.show', ['user' => $winner['user_id']]) }}" wire:navigate class="mt-1.5 flex items-center gap-1.5 text-sm font-semibold text-ui-ink hover:text-club">
                                        <x-crest :user-id="$winner['user_id']" :size="18" />
                                        <span class="min-w-0 flex-1 truncate">{{ $winner['name'] }}</span>
                                        <span class="shrink-0 tabular-nums text-club">{{ trans_choice(':count pt|:count pts', $winner['points'], ['count' => $winner['points']]) }}</span>
                                    </a>
                                @endforeach
                            </span>
                        </div>
                    @endforeach
                </div>
            </section>

            @php
                $latest = $honours[0];
                $latestIcon = $this->icons[$latest['trophy']] ?? null;
            @endphp
            <div class="pointer-events-none fixed top-0 -left-[20000px] w-[540px]" aria-hidden="true">
                <div id="award-graphic-season-winner" class="pg" data-share-target data-share-size="1080" wire:key="award-graphic-season-winner-{{ $latest['trophy'] }}-{{ $latest['period']['year'] }}">
                    <div class="pg-head">
                        <span class="pg-tag">{{ $latest['label'] }}</span>
                        <x-app-logo-icon class="pg-logo" />
                    </div>
                    @if ($latestIcon)
                        <img src="{{ $latestIcon }}" alt="" class="pg-trophy">
                    @endif
                    <div class="pg-title {{ $latestIcon ? 'pg-with-trophy' : '' }}">
                        <div class="pg-eyebrow">{{ trans_choice('Trophy winner|Trophy winners', count($latest['winners'])) }}</div>
                        <div class="pg-poster {{ mb_strlen($latest['name']) > ($latestIcon ? 11 : 16) ? 'pg-long' : '' }}">{{ $latest['name'] }}</div>
                    </div>
                    <div class="pg-cards">
                        @foreach (array_slice($latest['winners'], 0, 3) as $winner)
                            <div class="pg-card pg-gold" style="flex: 0 1 32cqw">
                                <div class="pg-card-in">
                                    <div class="pg-poster pg-rank">1</div>
                                    <x-crest :user-id="$winner['user_id']" :size="44" class="mt-[0.8cqw] [&>svg]:h-auto [&>svg]:w-[5cqw]" />
                                    <div class="pg-poster pg-name" style="margin-top: 2cqw">{{ $winner['name'] }}</div>
                                    <div class="pg-club">{{ __(':tips tips · 3×:exact 2×:diff 1×:outcome', ['tips' => $winner['tips'], 'exact' => $winner['exact'], 'diff' => $winner['diff'], 'outcome' => $winner['outcome']]) }}</div>
                                    <div class="pg-poster pg-value">{{ $winner['points'] }} <span class="pg-unit">{{ __('Pts') }}</span></div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                    <div class="pg-foot">
                        <span>{{ config('club.hashtag') ? '#' . config('club.hashtag') : '' }}</span>
                        <span class="pg-site">{{ parse_url((string) config('app.url'), PHP_URL_HOST) ?: config('app.name') }}</span>
                    </div>
                    <div data-share-hide><x-share-image :title="$latest['name'].' · '.$latest['label']" /></div>
                </div>
            </div>
        @endif

        {{-- Obrazek na sociale tabeli (03.12.2026): zamiast zdjęcia tabeli grafika 4:5 w stylu kart (podium i miejsca 4–9),
             leży poza ekranem; przycisk w belce panelu wskazuje ją przez data-share-for. Od 07.12.2026 poza ekranem są grafiki
             wszystkich nagród (galeria w panelu mediów pokazuje każdą), a strzelcy tylko wybranej ligi. --}}
        @php
            $top = array_slice($this->ranking, 0, 9);
            $graphics = [];
            foreach (\App\Support\AwardRace::keys() as $key) {
                $rows = $key === $award ? $top : array_slice(\App\Support\AwardRace::ranking($this->season, $key), 0, 9);
                $rows = array_values(array_filter($rows, fn ($row) => $row['rank'] !== null && ($key === 'fair_play' || $row['value'] > 0)));
                if ($rows !== []) {
                    $graphics[$key] = ['rows' => $rows, 'label' => $meta[$key]['label'], 'unit' => $meta[$key]['unit'] ?? __('Pts'), 'scope' => $this->season?->title];
                }
            }
            if ($award === 'scorers' && $top !== []) {
                $graphics['scorers'] = ['rows' => $top, 'label' => $current['label'], 'unit' => __('Goals'), 'scope' => $this->leagues[$this->league]['name'] ?? ''];
            }
            $hasGraphic = isset($graphics[$award]);
        @endphp
        @if ($graphics !== [])
            <div class="pointer-events-none fixed top-0 -left-[20000px] w-[540px] space-y-4" aria-hidden="true">
                @foreach ($graphics as $key => $graphic)
                    <div id="award-graphic-{{ $key }}" class="pg" data-share-target data-share-size="1080" wire:key="award-graphic-{{ $key }}-{{ $league }}">
                        <div class="pg-head">
                            <span class="pg-tag">{{ $race['last'] ? __('After matchday :number', ['number' => $race['last']]) : $graphic['scope'] }}</span>
                            <x-app-logo-icon class="pg-logo" />
                        </div>
                        @php
                            $graphicTrophy = $this->icons[$key] ?? null;
                        @endphp
                        @if ($graphicTrophy)
                            <img src="{{ $graphicTrophy }}" alt="" class="pg-trophy">
                        @endif
                        <div class="pg-title {{ $graphicTrophy ? 'pg-with-trophy' : '' }}">
                            <div class="pg-eyebrow">{{ $graphic['scope'] }}</div>
                            <div class="pg-poster {{ mb_strlen($graphic['label']) > ($graphicTrophy ? 11 : 16) ? 'pg-long' : '' }}">{{ $graphic['label'] }}</div>
                        </div>
                        <div class="pg-cards">
                            @foreach ([1, 0, 2] as $place)
                                @if ($row = $graphic['rows'][$place] ?? null)
                                    <div class="pg-card {{ ['pg-gold', 'pg-silver', 'pg-bronze'][$place] }}">
                                        <div class="pg-card-in">
                                            <div class="pg-poster pg-rank">{{ $row['rank'] }}</div>
                                            <x-crest :user-id="$row['user_id'] ?? null" :bot="$row['bot'] ?? false" :size="44" class="mt-[0.8cqw] [&>svg]:h-auto [&>svg]:w-[5cqw]" />
                                            <div class="pg-poster pg-name" style="margin-top: 2cqw">{{ $row['name'] }}</div>
                                            <div class="pg-club">{{ $leagueName((int) ($row['tier'] ?? 0)) }}</div>
                                            <div class="pg-poster pg-value">{{ \App\Support\AwardRace::show($key, $row['value']) }} <span class="pg-unit">{{ $graphic['unit'] }}</span></div>
                                        </div>
                                    </div>
                                @endif
                            @endforeach
                        </div>
                        <div class="pg-list">
                            @foreach (array_slice($graphic['rows'], 3) as $row)
                                <div class="pg-row">
                                    <span class="pg-poster pg-rank">{{ $row['rank'] }}</span>
                                    <x-crest :user-id="$row['user_id'] ?? null" :bot="$row['bot'] ?? false" :size="26" class="[&>svg]:h-auto [&>svg]:w-[4cqw]" />
                                    <span class="pg-row-text"><b>{{ $row['name'] }}</b><span>{{ $leagueName((int) ($row['tier'] ?? 0)) }}</span></span>
                                    <span class="pg-poster pg-value">{{ \App\Support\AwardRace::show($key, $row['value']) }}</span>
                                </div>
                            @endforeach
                        </div>
                        <div class="pg-foot">
                            <span>{{ config('club.hashtag') ? '#' . config('club.hashtag') : '' }}</span>
                            <span class="pg-site">{{ parse_url((string) config('app.url'), PHP_URL_HOST) ?: config('app.name') }}</span>
                        </div>
                        {{-- Dla galerii w panelu mediów: grafika z własnym przyciskiem (niewidocznym, poza ekranem) --}}
                        <div data-share-hide><x-share-image :title="$graphic['label']" /></div>
                    </div>
                @endforeach
            </div>
        @endif

        {{-- Kategorie po lewej i tabela (16.12.2026): na komputerze dwie kolumny, na telefonie jedna pod drugą --}}
        <div class="mx-auto grid w-full max-w-6xl items-start gap-4 lg:grid-cols-[17rem_minmax(0,1fr)]">
            {{-- Zakładki nagród --}}
            {{-- Od 16.12.2026 na komputerze kolumna po lewej stronie tabeli (przyklejona przy przewijaniu), większe kafle z pucharem
                 nagrody (obrazek z gabloty, bez niego ikona w kolorze nagrody). Na telefonie siatka po dwie nad tabelą.
                 Tokeny motywu (ui-*, club), więc działa w jasnym i ciemnym. --}}
            <div id="pelna-tabela" class="grid scroll-mt-20 grid-cols-2 gap-2 sm:grid-cols-3 lg:sticky lg:top-20 lg:grid-cols-1" role="tablist">
                @foreach ($tabs as $key => $tab)
                    @php $on = $award === $key; $tabTrophy = $this->icons[$key] ?? null; @endphp
                    <button type="button" role="tab" wire:click="show('{{ $key }}')" aria-selected="{{ $on ? 'true' : 'false' }}" wire:key="tab-{{ $key }}"
                        @class([
                            'group flex min-w-0 items-center gap-3 rounded-2xl border px-2.5 py-2 text-left text-sm font-bold transition sm:px-3 lg:py-2.5 lg:text-[15px]',
                            'border-club bg-club text-club-ink shadow-md shadow-club/25 ring-2 ring-club/30' => $on,
                            'border-ui-line bg-ui-surface text-ui-ink shadow-sm hover:-translate-y-0.5 hover:border-club/50 hover:shadow-md' => !$on,
                        ])>
                        @if ($tabTrophy)
                            <span @class([
                                'grid size-11 shrink-0 place-items-center rounded-xl lg:size-14',
                                'bg-white/15 ring-1 ring-white/25' => $on,
                                'bg-ui-raised' => !$on,
                            ])>
                                <img loading="lazy" decoding="async" src="{{ $tabTrophy }}" alt="" class="size-9 object-contain drop-shadow-md transition group-hover:scale-110 lg:size-12">
                            </span>
                        @else
                            <span @class([
                                'grid size-11 shrink-0 place-items-center rounded-xl text-white shadow-sm lg:size-14',
                                'bg-white/20 ring-1 ring-white/30' => $on,
                                'bg-gradient-to-br '.($tab['grad'] ?? 'from-zinc-500 to-zinc-700') => !$on,
                            ])>
                                <x-ui.icon :name="$tab['icon']" class="size-6 transition group-hover:scale-110 lg:size-7" />
                            </span>
                        @endif
                        <span class="min-w-0 flex-1 truncate">{{ $tab['label'] }}</span>
                        @if ($on)
                            <x-ui.icon name="check-circle" variant="mini" class="hidden size-5 shrink-0 opacity-90 sm:block" />
                        @else
                            <x-ui.icon name="chevron-right" variant="micro" class="hidden size-4 shrink-0 text-ui-muted transition group-hover:translate-x-0.5 group-hover:text-club sm:block" />
                        @endif
                    </button>
                @endforeach
            </div>

        {{-- Tabela (16.12.2026): medale dla podium, pasek do lidera --}}
        <div class="flex min-w-0 flex-col gap-4">
        <x-lech-panel :title="$current['label']" :subtitle="$current['rule']" :icon="$current['icon']" flush :share="! $hasGraphic">
            @if ($hasGraphic)
                <x-slot:actions>
                    <x-share-image :title="$current['label']" data-share-for="#award-graphic-{{ $award }}" class="text-white" />
                </x-slot:actions>
            @endif
            <div class="flex flex-wrap items-center gap-3 border-b border-ui-line p-3">
                <div class="min-w-56 flex-1 basis-full md:basis-0">
                    <x-ui.input wire:model.live.debounce.300ms="search" icon="magnifying-glass" clearable :placeholder="__('Search team (min. 2 letters)')" />
                </div>
                @if ($award === 'scorers')
                    <div class="w-full sm:w-56">
                        <x-ui.select wire:model.live="league">
                            @foreach ($this->leagues as $id => $item)
                                <x-ui.select.option :value="$id">{{ $item['name'] }}</x-ui.select.option>
                            @endforeach
                        </x-ui.select>
                    </div>
                @endif
                <div class="flex gap-1 rounded-full bg-ui-raised p-1 text-xs font-bold">
                    @foreach (array_filter(['all' => __('Everyone'), 'league' => ($myTeam && $award !== 'scorers') ? __('My league') : null, 'humans' => __('Without bots')]) as $value => $label)
                        <button type="button" wire:click="$set('filter', '{{ $value }}')"
                            class="{{ $filter === $value ? 'bg-club text-club-ink shadow' : 'text-ui-muted hover:text-ui-ink' }} rounded-full px-3 py-1 transition">{{ $label }}</button>
                    @endforeach
                </div>
                {{-- Ile wierszy na stronę: Top 10 / 20 / 50 --}}
                <div class="flex items-center gap-1 rounded-full bg-ui-raised p-1 text-xs font-bold" role="group" aria-label="{{ __('Rows per page') }}">
                    <span class="ps-2 pe-1 text-ui-muted">{{ __('Top') }}</span>
                    @foreach ([10, 20, 50] as $size)
                        <button type="button" wire:click="$set('perPage', {{ $size }})" aria-pressed="{{ $perPage === $size ? 'true' : 'false' }}"
                            class="{{ $perPage === $size ? 'bg-club text-club-ink shadow' : 'text-ui-muted hover:text-ui-ink' }} rounded-full px-2.5 py-1 tabular-nums transition">{{ $size }}</button>
                    @endforeach
                </div>
                @if ($myRow)
                    <x-ui.btn size="sm" icon="map-pin" wire:click="jumpToMe">{{ __('My place') }}</x-ui.btn>
                @endif
            </div>

            @php
                // Tabela 2.0 (21.12.2026): kolumna drużyny przyklejona z lewej, za nią wynik, potem składniki (przewijane
                // w bok na telefonie). Składniki mają krótkie etykiety, a pod tabelą legendę. Strzałka zmiany pod miejscem.
                // [etykieta, opis do legendy i podpowiedzi]
                $parts = match ($award) {
                    'mvp' => [
                        'outcomes' => [__('Outcomes, one letter'), __('Correct outcomes in all competitions')],
                        'attack' => [__('Attack, one letter'), __('Attack points')],
                        'defense' => [__('Defence, one letter'), __('Defence points')],
                    ],
                    'golden_ball' => [
                        'tip' => [__('Tip'), __('Points for the tip')],
                        'players_att' => [__('Squad pts'), __('Attack points of your players (goals and assists)')],
                        'q_att' => [__('Quest.'), __('Correct attack questions')],
                    ],
                    'golden_boot' => [
                        'players_att' => [__('Squad pts'), __('Attack points of your players (goals and assists)')],
                        'q_att' => [__('Quest.'), __('Correct attack questions')],
                    ],
                    'golden_gloves' => [
                        'players_def' => [__('Squad pts'), __('Defence points of your players (clean sheets)')],
                        'q_def' => [__('Quest.'), __('Correct defence questions')],
                    ],
                    'hooligans' => [
                        'singles' => [__('YC'), __('Yellow cards')],
                        'doubles' => [__('2×YC'), __('Two yellow cards in one match')],
                        'red' => [__('RC'), __('Red cards')],
                    ],
                    'fair_play' => [
                        'minutes' => [__('Minutes'), __('Minutes played by the designated players')],
                        'cards' => [__('Card points'), ''],
                    ],
                    'scorers' => [
                        'place' => [__('Place'), __('Place in the league table')],
                        'played' => [__('Matches'), __('Matches played')],
                    ],
                    \App\Support\Oracle::KEY => [
                        'answered' => [__('Answers'), __('Answers to settled questions')],
                        'hits' => [__('Hits'), __('Correct answers')],
                    ],
                    'friendlies' => [
                        'played' => [__('Matches'), __('Matches played')],
                        'won' => [__('W'), __('Won')],
                        'drawn' => [__('D'), __('Drawn')],
                        'lost' => [__('L'), __('Lost')],
                        'diff' => [__('Goals'), __('Goals scored and conceded')],
                    ],
                    // Trofeum bieżącej pory roku (27.12.2026): typy (remis: mniej typów wygrywa) i rozbicie punktów, które się sumuje:
                    // dokładny wynik 3 pkt, różnica bramek 2 pkt, samo rozstrzygnięcie 1 pkt.
                    default => \App\Support\YearSeasons::isTrophy($award) ? [
                        'tips' => [__('Tips'), __('Settled tips in this season of the year. On a tie more exact scores win, then more goal differences, then fewer tips.')],
                        'exact_hits' => [__('Exact · 3'), __('Exact scores, 3 pts each')],
                        'diff_hits' => [__('Diff. · 2'), __('Correct goal differences (not exact), 2 pts each')],
                        'outcome_hits' => [__('Outcome · 1'), __('Only the outcome right, 1 pt each')],
                    ] : [],
                };
                $partValue = fn (array $row, string $key) => match ($key) {
                    'place' => $row['place'] . '.',
                    'minutes' => number_format($row['minutes'], 0, ',', ' '),
                    'diff' => $row['for'] . ':' . $row['against'],
                    default => $row[$key] ?? 0,
                };
                $unit = $current['unit'] ?? __('Goals');
                // Przycisk sortowania w nagłówku: aktywny w kolorze klubu ze strzałką kierunku.
                $sortBtn = fn (string $key, string $label, bool $end = true) => [$key, $label, $end];
            @endphp
            {{--
                Przewijanie w bok (telefon): kolumna drużyny stoi, liczby jadą. Poświata przy prawej krawędzi (najmocniejsza
                w połowie wysokości; w ciemnym motywie w kolorze klubu) i strzałka w nagłówku, dopóki coś jest dalej.
                Po przewinięciu kolumna drużyny rzuca cień na liczby.
            --}}
            <div class="relative" x-data="{ more: false, moved: false, check() { const s = this.$refs.scroller; this.more = s.scrollLeft + s.clientWidth < s.scrollWidth - 2; this.moved = s.scrollLeft > 2 } }"
                x-init="$nextTick(() => check())" @resize.window.debounce.150ms="check()">
                <div class="overflow-x-auto [scrollbar-width:none] [&::-webkit-scrollbar]:hidden" x-ref="scroller" @scroll.passive="check()">
                    <table class="w-full border-separate border-spacing-0 text-sm">
                        <thead class="whitespace-nowrap text-[11px] font-bold uppercase tracking-wider text-ui-muted">
                            <tr>
                                <th class="award-head sticky start-0 z-20 border-b border-ui-line py-2.5 ps-3 pe-2 text-start award-sticky transition-shadow" :class="moved && 'award-moved'">
                                    <span class="inline-flex items-center gap-2">
                                        @foreach ([['rank', '#'], ['name', __('Team')]] as [$key, $label])
                                            <button type="button" wire:click="sortBy('{{ $key }}')" class="{{ $sort === $key ? 'text-club' : '' }} inline-flex items-center gap-1 uppercase tracking-wider hover:text-club">
                                                {{ $label }}@if ($sort === $key)<span class="text-[11px]">{{ $dir > 0 ? '▲' : '▼' }}</span>@endif
                                            </button>
                                            @if ($loop->first)<span aria-hidden="true">·</span>@endif
                                        @endforeach
                                    </span>
                                </th>
                                @foreach (['value' => [$unit, '']] + $parts as $key => [$label, $hint])
                                    <th class="award-head border-b border-ui-line {{ $loop->last ? 'pe-4' : '' }} {{ $key === 'value' ? 'px-3' : 'px-2.5' }} text-end {{ $sort === $key ? 'bg-club/[0.07]' : '' }}" @if ($hint) title="{{ $hint }}" @endif>
                                        <button type="button" wire:click="sortBy('{{ $key }}')"
                                            class="{{ $sort === $key || ($key === 'value' && $sort === '') ? 'text-club' : '' }} inline-flex flex-row-reverse items-center gap-1 uppercase tracking-wider hover:text-club">
                                            <span>{{ $label }}</span>
                                            @if ($sort === $key || ($key === 'value' && $sort === ''))
                                                <span class="text-[11px]">{{ ($sort === '' ? ($award === 'fair_play' ? 1 : -1) : $dir) > 0 ? '▲' : '▼' }}</span>
                                            @endif
                                        </button>
                                    </th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($this->pageItems as $row)
                                @php
                                    $mine = $myTeam && $row['team_id'] === $myTeam;
                                    $outside = $row['rank'] === null;
                                    $medal = $outside ? null : match ($row['rank']) {
                                        1 => 'bg-gradient-to-br from-amber-300 to-amber-500 text-zinc-900 shadow-md shadow-amber-500/30',
                                        2 => 'bg-gradient-to-br from-zinc-200 to-zinc-400 text-zinc-900 shadow-md shadow-zinc-500/20',
                                        3 => 'bg-gradient-to-br from-orange-300 to-orange-500 text-orange-950 shadow-md shadow-orange-500/25',
                                        default => null,
                                    };
                                    // Pasek: ile wyniku lidera ma drużyna (Fair Play: mniej = lepiej, więc bez paska).
                                    $share = ($outside || $award === 'fair_play' || $leader <= 0) ? null : max(0, min(1, $row['value'] / $leader));
                                    $lc = \App\Support\CompetitionColors::for('league_' . (int) $row['tier']);
                                    // Kolumna drużyny musi mieć pełne tło (przykrywa przewijane liczby): barwy ligi zmieszane z tłem karty.
                                    $teamBg = $mine
                                        ? 'background: color-mix(in srgb, #f59e0b 14%, var(--ui-surface));'
                                        : 'background: linear-gradient(90deg, color-mix(in srgb, ' . $lc['bg2'] . ' 20%, var(--ui-surface)), color-mix(in srgb, ' . $lc['bg2'] . ' 6%, var(--ui-surface)) 75%, var(--ui-surface));';
                                @endphp
                                {{-- Fair Play i Wyrocznia: drużyny poza klasyfikacją pod kreską --}}
                                @if ($sort === '' && $outside && ($loop->first || $this->pageItems[$loop->index - 1]['rank'] !== null))
                                    <tr wire:key="race-outside-{{ $loop->index }}">
                                        <td colspan="12" class="bg-zinc-50 px-4 py-2.5 text-xs font-bold text-ui-muted dark:bg-white/5">{{ $award === \App\Support\Oracle::KEY ? __('Outside the ranking: too few answers to the questions') : __('Outside the ranking: too few minutes played by the designated players') }}</td>
                                    </tr>
                                @endif
                                <tr wire:key="race-{{ $award }}-{{ $row['team_id'] }}" @class(['group', 'bg-amber-50/60 dark:bg-amber-500/[0.06]' => $mine]) @if ($mine) id="moje-miejsce" @endif>
                                    <td class="sticky start-0 z-10 border-b border-ui-line/70 p-0 award-sticky transition-shadow" :class="moved && 'award-moved'" style="{{ $teamBg }}">
                                        <div class="relative flex w-[13.75rem] items-center gap-2.5 overflow-hidden py-2.5 ps-3 pe-2 sm:w-[18rem]">
                                            <span class="absolute inset-y-0 start-0 w-1" style="background: {{ $mine ? '#f59e0b' : $lc['bg2'] }}"></span>
                                            {{-- Herb w tle (jak na kartach meczów): duży, przechylony, półprzezroczysty --}}
                                            <x-crest :user-id="$row['user_id'] ?? null" :bot="$row['bot'] ?? false" :size="76" class="pointer-events-none absolute -bottom-5 end-1 -rotate-12 opacity-[0.17]" />
                                            <span class="relative flex w-8 shrink-0 flex-col items-center gap-0.5">
                                                <span @class([
                                                    'grid size-8 place-items-center rounded-full text-xs font-black tabular-nums',
                                                    $medal => $medal,
                                                    'bg-ui-raised text-ui-muted ring-1 ring-ui-line' => !$medal,
                                                    'ring-2 ring-amber-400' => $mine,
                                                ])>{{ $row['rank'] ?? '–' }}</span>
                                                @if ($award !== 'scorers')
                                                    @include('partials.award-move', ['move' => $row['move'], 'class' => 'text-[10px] leading-none'])
                                                @endif
                                            </span>
                                            <span class="relative min-w-0 flex-1">
                                                {{--
                                                    Nazwa (wariant B, 21.12.2026): miejsce na dwa wiersze w każdym wierszu tabeli, więc wszystkie wiersze
                                                    mają równą wysokość, a plakietki lig stoją na tej samej linii; krótka nazwa wyśrodkowana w pionie.
                                                --}}
                                                <span class="flex h-[2.3em] items-center gap-1.5 text-[13.5px] leading-[1.15]">
                                                    @if ($row['url'])
                                                        <a href="{{ $row['url'] }}" wire:navigate title="{{ $row['name'] }}" class="{{ $row['bot'] ? 'italic' : '' }} line-clamp-2 font-semibold text-ui-ink hover:text-club hover:underline">{{ $row['name'] }}</a>
                                                    @else
                                                        <span title="{{ $row['name'] }}" class="{{ $row['bot'] ? 'italic' : '' }} line-clamp-2 font-semibold">{{ $row['name'] }}</span>
                                                    @endif
                                                    @if ($mine)
                                                        <span class="shrink-0 rounded bg-amber-400 px-1 py-px text-[10px] font-black uppercase text-zinc-900">{{ __('You') }}</span>
                                                    @endif
                                                    @if ($row['bot'])
                                                        <span class="shrink-0 rounded bg-ui-raised px-1 py-px text-[10px] font-bold uppercase text-ui-muted">{{ __('Bot') }}</span>
                                                    @endif
                                                </span>
                                                {{-- Plakietka ligi o stałej szerokości (I liga i Liga podwórkowa równe), mniejsza od nazwy; w tabeli jednej ligi bez plakietki --}}
                                                @if ($award !== 'scorers' && $filter !== 'league')
                                                    <span class="mt-1 block w-[6.25rem] truncate rounded-md px-1.5 py-px text-center text-[10px] font-bold shadow-sm" style="background: linear-gradient(120deg, {{ $lc['bg1'] }}, {{ $lc['bg2'] }}); color: {{ $lc['ink'] }};">{{ $leagueName($row['tier']) }}</span>
                                                @endif
                                                @if ($outside && $award === \App\Support\Oracle::KEY)
                                                    <span class="mt-0.5 block truncate text-[11px] font-semibold text-amber-700 dark:text-amber-300">
                                                        {{ __(':answered of :need answers needed', ['answered' => $row['answered'], 'need' => $row['need']]) }}
                                                    </span>
                                                @elseif ($outside)
                                                    <span class="mt-0.5 block truncate text-[11px] font-semibold text-amber-700 dark:text-amber-300">
                                                        {{ __(':minutes of :need min needed', ['minutes' => number_format($row['minutes'], 0, ',', ' '), 'need' => number_format((int) ceil(\App\Support\HallOfFame::FAIR_PLAY_SHARE * $fairMax), 0, ',', ' ')]) }}
                                                    </span>
                                                @endif
                                            </span>
                                        </div>
                                    </td>
                                    <td class="border-b border-ui-line/70 px-3 text-end {{ $parts ? '' : 'pe-4' }} group-hover:bg-ui-raised/40">
                                        <span class="{{ $outside ? '' : 'text-club' }} font-display text-lg font-black tabular-nums leading-none">{{ \App\Support\AwardRace::show($award, $row['value']) }}</span>
                                        @if ($share !== null)
                                            <span class="ms-auto mt-1 block h-1 w-10 overflow-hidden rounded-full bg-ui-raised"><span class="block h-full rounded-full {{ $medal ? 'bg-amber-400' : 'bg-club' }}" style="width: {{ round($share * 100) }}%"></span></span>
                                        @endif
                                    </td>
                                    @foreach ($parts as $key => $part)
                                        <td class="border-b border-ui-line/70 px-2.5 {{ $loop->last ? 'pe-4' : '' }} whitespace-nowrap text-end tabular-nums text-ui-muted group-hover:bg-ui-raised/40">{{ $partValue($row, $key) }}</td>
                                    @endforeach
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="12" class="px-4 py-8 text-center text-sm text-ui-muted">{{ __('No teams match the filters.') }}</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                {{-- Poświata i strzałka przy prawej krawędzi: widać je, dopóki w prawo jest coś do przewinięcia --}}
                <div x-show="more" x-cloak x-transition.opacity class="award-edge pointer-events-none absolute hidden md:block inset-y-0 end-0 w-12"></div>
                <div x-show="more" x-cloak x-transition.opacity class="award-head pointer-events-none absolute end-0 top-0 flex h-[2.65rem] w-9 items-center justify-end pe-1 text-club [mask-image:linear-gradient(to_left,#000_60%,transparent)]">
                    <x-ui.icon name="chevron-right" variant="mini" class="size-5" />
                </div>
            </div>

            {{-- Legenda skrótów kolumn (21.12.2026) --}}
            @if ($parts)
                <div class="flex flex-wrap gap-x-4 gap-y-1.5 border-t border-ui-line bg-ui-raised/50 px-4 py-3 text-xs text-ui-muted">
                    @foreach ($parts as [$label, $hint])
                        @if ($hint)<span><b class="text-ui-ink">{{ $label }}</b> {{ $hint }}</span>@endif
                    @endforeach
                    <span><b class="text-ui-ink">{{ $unit }}</b> {{ $current['short'] ?? __('total') }}</span>
                </div>
            @endif
        </x-lech-panel>

        {{ $this->pageItems->links() }}

        @if (in_array($award, ['hooligans', 'fair_play'], true))
            {{-- Jak liczone są punkty za kartki (AwardRace::cardPoints) --}}
            <div class="flex flex-wrap items-center gap-2 rounded-2xl border border-ui-line bg-ui-surface px-4 py-3 text-sm">
                <span class="font-semibold">{{ __('Card points:') }}</span>
                <span class="inline-flex items-center gap-1.5 rounded-lg bg-ui-raised px-2 py-1"><span class="h-4 w-3 rounded-sm bg-yellow-400"></span>{{ trans_choice(':count point|:count points', \App\Support\AwardRace::YELLOW_POINTS, ['count' => \App\Support\AwardRace::YELLOW_POINTS]) }}</span>
                <span class="inline-flex items-center gap-1.5 rounded-lg bg-ui-raised px-2 py-1"><span class="h-4 w-3 rounded-sm bg-yellow-400"></span><span class="-ms-1 h-4 w-3 rounded-sm bg-yellow-400 ring-2 ring-ui-raised"></span>{{ trans_choice(':count point|:count points', \App\Support\AwardRace::SECOND_YELLOW_POINTS, ['count' => \App\Support\AwardRace::SECOND_YELLOW_POINTS]) }}</span>
                <span class="inline-flex items-center gap-1.5 rounded-lg bg-ui-raised px-2 py-1"><span class="h-4 w-3 rounded-sm bg-red-600"></span>{{ trans_choice(':count point|:count points', \App\Support\AwardRace::RED_POINTS, ['count' => \App\Support\AwardRace::RED_POINTS]) }}</span>
                <span class="text-xs text-ui-muted">{{ __('Cards of your designated players who played, in all competitions. Two yellow cards in one match count once as a second yellow.') }}</span>
            </div>
        @endif

        <x-ui.text class="text-xs">{{ __('During the season a tie is decided by the higher league and then the higher place on the list. After the season, as in the rules, more trophies of the season decide first, then the higher place in the league table.') }}</x-ui.text>
        </div>
        </div>

        {{-- Pasek z moim miejscem, gdy mój wiersz nie jest na tej stronie tabeli --}}
        @if ($myRow && ! $myOnPage)
            <div class="sticky bottom-3 z-20 mx-auto flex w-full max-w-xl items-center gap-3 rounded-2xl bg-zinc-900 px-4 py-2.5 text-white shadow-xl ring-1 ring-white/10">
                <span class="grid size-8 shrink-0 place-items-center rounded-full bg-amber-400 text-xs font-black text-zinc-900">{{ $myRow['rank'] ?? '–' }}</span>
                <span class="min-w-0 flex-1 text-sm">
                    <span class="block truncate font-bold">{{ $myRow['name'] }} · {{ \App\Support\AwardRace::show($award, $myRow['value']) }}</span>
                    <span class="block text-xs text-white/70">{{ $current['label'] }}</span>
                </span>
                <button type="button" wire:click="jumpToMe" class="rounded-full bg-white/10 px-3 py-1 text-xs font-bold hover:bg-white/20">{{ __('Show') }}</button>
            </div>
        @endif
    @endif
</div>
