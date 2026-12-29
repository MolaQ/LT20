<?php

use App\Enums\SeasonStatus;
use App\Models\Season;
use App\Models\User;
use App\Support\Friendlies;
use App\Support\HallOfFame;
use App\Support\Modules;
use App\Support\Pennant;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Niebieski proporzec (27.12.2026, menu „Więcej”): kto ma proporzec teraz i z kim go broni, za co są oba trofea,
 * wędrówka proporca kolejka po kolejce (obrona, przejęcie, walkower) i zestawienie kolejek w sezonie oraz dni łącznie.
 * Dane z App\Support\Pennant (pennant_rounds), strona wyłączonego modułu zwraca 404.
 */
new #[Layout('layouts::public')] class extends Component
{
    public int $seasonNumber = 0;

    /** Strona wędrówki (28.12.2026): od najnowszej kolejki, po 10 na stronie. */
    public const JOURNEY_PER_PAGE = 10;

    public int $journeyPage = 1;

    /** Kierunek wędrówki: domyślnie od najnowszej kolejki, przełącznik w nagłówku. */
    public bool $journeyNewest = true;

    public function flipJourney(): void
    {
        $this->journeyNewest = ! $this->journeyNewest;
        $this->journeyPage = 1;
    }

    public function shiftJourney(int $step): void
    {
        $pages = max(1, (int) ceil(count($this->matches) / self::JOURNEY_PER_PAGE));
        $this->journeyPage = max(1, min($pages, $this->journeyPage + $step));
    }

    public function mount(?string $season_slug = null): void
    {
        abort_unless(Modules::enabled(Modules::PENNANT), 404);
        $this->seasonNumber = (int) str_replace('sezon-', '', (string) $season_slug);
    }

    public function render(): View
    {
        return $this->view()->title(__('Blue pennant'));
    }

    /** @return list<int> sezony z historią proporca, rosnąco */
    #[Computed]
    public function seasonNumbers(): array
    {
        return DB::table('pennant_rounds')->join('seasons', 'seasons.id', '=', 'pennant_rounds.season_id')
            ->distinct()->orderBy('seasons.number')->pluck('seasons.number')->map(fn ($n) => (int) $n)->values()->all();
    }

    #[Computed]
    public function season(): ?Season
    {
        $numbers = $this->seasonNumbers;
        $number = in_array($this->seasonNumber, $numbers, true)
            ? $this->seasonNumber
            : (int) (Season::current()?->number ?? ($numbers === [] ? 0 : $numbers[count($numbers) - 1]));

        return $number > 0 ? Season::where('number', $number)->first() : null;
    }

    /** @return list<array<string, mixed>> */
    #[Computed]
    public function matches(): array
    {
        Pennant::state(); // pierwsze wejście po włączeniu modułu albo zmianie w kalendarzu przelicza historię

        return $this->season ? Pennant::matches((int) $this->season->id) : [];
    }

    /**
     * Zestawienie: kolejki z proporcem w wybranym sezonie i dni łącznie (wszystkie sezony), od najlepszego.
     *
     * @return list<array{user: User, rounds: int, days: int, live: bool}>
     */
    #[Computed]
    public function ranking(): array
    {
        $rounds = $this->season ? Pennant::ranking((int) $this->season->id) : [];
        $held = Pennant::daysHeld();
        $seasonUsers = collect($this->matches)->flatMap(fn ($m) => [$m['holder_user'], $m['outcome'] === Pennant::CAPTURED ? $m['rival_user'] : null])->filter()->unique()->all();
        $ids = array_values(array_unique(array_merge(array_keys($rounds), $seasonUsers)));
        $users = User::whereIn('id', $ids)->get()->keyBy('id');

        return collect($ids)->filter(fn ($id) => $users->has($id) && isset($held['days'][$id]))
            ->map(fn ($id) => ['user' => $users[$id], 'rounds' => (int) ($rounds[$id] ?? 0), 'days' => (int) ($held['days'][$id] ?? 0), 'live' => $held['live'] === (int) $id])
            ->sortBy([['rounds', 'desc'], ['days', 'desc']])->values()->all();
    }
}; ?>

@php
    $season = $this->season;
    $state = Pennant::state();
    $matches = $this->matches;
    $numbers = $this->seasonNumbers;
    $index = $season ? array_search($season->number, $numbers, true) : false;
    $older = $index !== false && $index > 0 ? $numbers[$index - 1] : null;
    $newer = $index !== false && $index < count($numbers) - 1 ? $numbers[$index + 1] : null;
    $icons = HallOfFame::iconUrls();
    $names = HallOfFame::trophies();
    $held = Pennant::daysHeld();
    $isCurrent = $season && $season->status === SeasonStatus::Active;
    $holder = $isCurrent && $state ? \App\Models\SeasonTeam::find($state['holder_team_id']) : null;
    $journeyAll = $this->journeyNewest ? array_reverse($matches) : $matches;
    $journeyPages = max(1, (int) ceil(count($journeyAll) / $this::JOURNEY_PER_PAGE));
    $journeyPage = min($this->journeyPage, $journeyPages);
    $journey = array_slice($journeyAll, ($journeyPage - 1) * $this::JOURNEY_PER_PAGE, $this::JOURNEY_PER_PAGE);
    $pending = $isCurrent ? collect($matches)->last(fn ($m) => $m['outcome'] === Pennant::PENDING && $m['fixture_id'] && $m['rival']) : null;
    $ranking = $this->ranking;
    $record = $ranking[0] ?? null;
    $outcomes = [
        Pennant::DEFENDED => [__('Defended'), 'bg-green-600/15 text-green-700 ring-green-600/30 dark:text-green-400'],
        Pennant::CAPTURED => [__('Taken over'), 'bg-blue-600/15 text-blue-700 ring-blue-600/30 dark:text-blue-300'],
        Pennant::WALKOVER => [__('Walkover'), 'bg-zinc-500/15 text-zinc-600 ring-zinc-500/30 dark:text-zinc-300'],
        Pennant::REST => [__('No match'), 'bg-zinc-500/10 text-zinc-500 ring-zinc-500/20'],
        Pennant::PENDING => [__('To be played'), 'bg-amber-500/15 text-amber-700 ring-amber-500/30 dark:text-amber-300'],
    ];
@endphp

<div class="flex flex-col gap-4">
    <x-page-banner :eyebrow="$season?->title" :title="__('Blue pennant')"
        :subtitle="__('A fan flag in Lech colours travels between teams. Every matchday the holder defends it in one drawn match: a win or a draw keeps it, a defeat hands it to the rival.')">
        @if (count($numbers) > 1)
            <div class="mt-3 flex items-center gap-1 text-sm text-white/85">
                @if ($older)
                    <a href="{{ route('pennant', ['season_slug' => 'sezon-' . $older]) }}" wire:navigate class="rounded-lg p-1.5 hover:bg-white/10" aria-label="{{ __('Previous season') }}"><x-ui.icon name="chevron-left" variant="micro" /></a>
                @endif
                <span class="font-semibold">{{ $season?->title }}</span>
                @if ($newer)
                    <a href="{{ route('pennant', ['season_slug' => 'sezon-' . $newer]) }}" wire:navigate class="rounded-lg p-1.5 hover:bg-white/10" aria-label="{{ __('Next season') }}"><x-ui.icon name="chevron-right" variant="micro" /></a>
                @endif
            </div>
        @endif
        <x-slot:aside>
            <span class="block w-28 sm:w-36">{!! Pennant::flag() !!}</span>
        </x-slot:aside>
    </x-page-banner>

    {{-- Teraz: posiadacz i jego najbliższy mecz o proporzec --}}
    @if ($holder)
        <div class="grid gap-4 lg:grid-cols-2">
            <x-ui.card class="flex items-center gap-4">
                <x-crest :team="$holder" :size="72" class="shrink-0" />
                <div class="min-w-0">
                    <p class="text-[11px] font-bold uppercase tracking-widest text-ui-muted">{{ __('Holds the pennant now') }}</p>
                    @if ($holder->user)
                        <a href="{{ route('team.show', $holder->user) }}" wire:navigate class="block truncate font-display text-2xl font-bold hover:text-club hover:underline">{{ $holder->name }}</a>
                    @else
                        <p class="truncate font-display text-2xl font-bold">{{ $holder->name }}</p>
                    @endif
                    <p class="mt-1 text-sm text-ui-muted">
                        {{ __('Since matchday :number', ['number' => $state['since']]) }}
                        &middot; {{ trans_choice(':count matchday in this season|:count matchdays in this season', $state['rounds'], ['count' => $state['rounds']]) }}
                        &middot; {{ trans_choice(':count day in total|:count days in total', $held['days'][$state['holder_user_id']] ?? 0, ['count' => $held['days'][$state['holder_user_id']] ?? 0]) }}
                    </p>
                </div>
            </x-ui.card>
            @if ($pending)
                @include('partials.pennant-duel', ['match' => $pending, 'compact' => true])
            @endif
        </div>
    @endif

    {{-- Za co są trofea: złote koziołki dla rekordzisty sezonu, srebrne na pamiątkę dla każdego posiadacza --}}
    <div class="grid gap-4 md:grid-cols-2">
        @foreach ([
            [Pennant::TROPHY, __('The golden goats go to the team that held the pennant for the most matchdays in a season. Until the season ends the trophy is a challenge trophy: it moves to whoever takes the lead. The display shows the matchdays.'),
                $record && $record['rounds'] > 0 ? __('Leader now: :team, :count', ['team' => Friendlies::teamName($record['user']), 'count' => trans_choice(':count matchday|:count matchdays', $record['rounds'], ['count' => $record['rounds']])]) : null],
            [Pennant::KEEPSAKE, __('The silver goats stay in the cabinet of every team that has ever held the pennant. The display counts the days with the pennant, including the break between seasons.'), null],
        ] as [$key, $text, $extra])
            <x-ui.card class="flex items-center gap-4">
                @if (isset($icons[$key]))
                    <img src="{{ $icons[$key] }}" alt="{{ $names[$key] ?? $key }}" class="h-24 w-24 shrink-0 object-contain drop-shadow-md" />
                @endif
                <div class="min-w-0 text-sm">
                    <p class="font-display text-lg font-semibold">{{ $names[$key] ?? $key }}</p>
                    <p class="text-ui-muted">{{ $text }}</p>
                    @if ($extra)
                        <p class="mt-1 font-semibold">{{ $extra }}</p>
                    @endif
                </div>
            </x-ui.card>
        @endforeach
    </div>

    {{-- Wędrówka proporca: kolejka po kolejce --}}
    <section class="overflow-hidden rounded-2xl border border-ui-line bg-ui-surface shadow-sm">
        <div class="flex items-center justify-between gap-3 border-b border-ui-line px-4 py-3">
            <h2 class="font-display text-lg font-semibold">{{ __('The pennant’s journey') }}</h2>
            @if (count($matches) > 1)
                <button type="button" wire:click="flipJourney" class="flex items-center gap-1 rounded-lg px-2 py-1 text-xs font-semibold text-ui-muted transition hover:bg-ui-raised hover:text-ui-ink">
                    <x-ui.icon name="arrows-up-down" variant="micro" />
                    {{ $this->journeyNewest ? __('Newest first') : __('Oldest first') }}
                </button>
            @endif
        </div>
        @if ($matches === [])
            <p class="px-4 py-4 text-sm text-ui-muted">{{ __('No pennant matches in this season yet.') }}</p>
        @else
            <ol class="divide-y divide-ui-line/70">
                @foreach ($journey as $m)
                    @php
                        [$label, $tone] = $outcomes[$m['outcome']] ?? [$m['outcome'], ''];
                        $played = $m['holder_goals'] !== null && $m['rival_goals'] !== null;
                    @endphp
                    {{-- Bez kraty w tle (28.12.2026): wiersze jak reszta strony, co drugi lekko przyciemniony --}}
                    <li wire:key="pm-{{ $m['number'] }}" class="grid grid-cols-[2.5rem_minmax(0,1fr)] items-center gap-x-3 gap-y-1 px-4 py-3 transition-colors even:bg-ui-raised/30 hover:bg-ui-raised/60 sm:grid-cols-[2.5rem_minmax(0,1fr)_8rem]">
                        <span class="grid size-9 place-items-center rounded-full bg-ui-raised font-display text-sm font-black tabular-nums ring-1 ring-ui-line" title="{{ __('Matchday :number', ['number' => $m['number']]) }}">{{ $m['number'] }}</span>
                        <div class="min-w-0">
                            <div class="grid grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] items-center gap-2 text-sm">
                                <span class="flex min-w-0 items-center justify-end gap-2 text-right">
                                    <span @class(['truncate', 'font-bold' => $m['outcome'] !== Pennant::CAPTURED])>{{ $m['holder']?->name ?? '—' }}</span>
                                    @if ($m['holder'])<x-crest :team="$m['holder']" :size="24" class="shrink-0" />@endif
                                </span>
                                @if ($m['rival'])
                                    <span class="min-w-12 rounded-md bg-ui-raised px-1.5 py-0.5 text-center font-display font-bold tabular-nums">{{ $played ? $m['holder_goals'] . ':' . $m['rival_goals'] : '–:–' }}</span>
                                    <span class="flex min-w-0 items-center gap-2">
                                        <x-crest :team="$m['rival']" :size="24" class="shrink-0" />
                                        <span @class(['truncate', 'font-bold' => $m['outcome'] === Pennant::CAPTURED])>{{ $m['rival']->name }}</span>
                                    </span>
                                @else
                                    <span class="text-ui-muted">&middot;</span>
                                    <span class="truncate text-ui-muted">{{ $m['outcome'] === Pennant::WALKOVER && $m['new_holder'] ? __('Passed to :team', ['team' => $m['new_holder']->name]) : __('No match for the pennant') }}</span>
                                @endif
                            </div>
                            <p class="mt-0.5 text-center text-xs text-ui-muted">
                                {{ $m['competition'] ?: '' }}{{ $m['decided_by_time'] ? ' · ' . __('decided by tip time') : '' }}
                                @if ($m['outcome'] === Pennant::WALKOVER)
                                    {{ __('The holder no longer runs the team, so the pennant changed hands without a match.') }}
                                @endif
                            </p>
                        </div>
                        <span class="col-start-2 justify-self-center sm:col-start-3 sm:justify-self-end">
                            <span class="inline-flex w-28 justify-center whitespace-nowrap rounded-full px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide ring-1 {{ $tone }}">{{ $label }}</span>
                        </span>
                    </li>
                @endforeach
            </ol>
            @if ($journeyPages > 1)
                <div class="flex items-center justify-between gap-2 border-t border-ui-line px-4 py-2">
                    <button type="button" wire:click="shiftJourney(-1)" @disabled($journeyPage <= 1)
                        class="flex size-8 items-center justify-center rounded-full bg-ui-raised transition hover:bg-ui-raised/70 disabled:opacity-30" aria-label="{{ __('Previous') }}">
                        <x-ui.icon name="chevron-left" variant="micro" />
                    </button>
                    <span class="text-xs tabular-nums text-ui-muted">{{ __('Page :current of :last', ['current' => $journeyPage, 'last' => $journeyPages]) }}</span>
                    <button type="button" wire:click="shiftJourney(1)" @disabled($journeyPage >= $journeyPages)
                        class="flex size-8 items-center justify-center rounded-full bg-ui-raised transition hover:bg-ui-raised/70 disabled:opacity-30" aria-label="{{ __('Next') }}">
                        <x-ui.icon name="chevron-right" variant="micro" />
                    </button>
                </div>
            @endif
        @endif
    </section>

    {{-- Zestawienie: kolejki w sezonie i dni łącznie --}}
    @if ($ranking !== [])
        <section class="overflow-hidden rounded-2xl border border-ui-line bg-ui-surface shadow-sm">
            <h2 class="border-b border-ui-line px-4 py-3 font-display text-lg font-semibold">{{ __('Pennant holders') }}</h2>
            {{-- Na telefonie tabela przewija się w bok, a miejsce i drużyna stoją w miejscu (29.12.2026), jak w tabelach rozgrywek --}}
            <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="border-b border-ui-line bg-ui-raised/60 text-[11px] font-bold uppercase tracking-wider text-ui-muted">
                    <tr>
                        <th class="pin-cell award-head sticky start-0 z-10 w-12 min-w-12 max-w-12 py-2.5 ps-4 pe-1 text-start">#</th>
                        <th class="pin-cell award-head award-sticky sticky start-12 z-10 px-2 py-2.5 text-start max-md:max-w-44">{{ __('Team') }}</th>
                        <th class="whitespace-nowrap px-2 py-2.5 text-end" title="{{ __('Matchdays with the pennant in this season') }}">{{ __('Matchdays') }}</th>
                        <th class="whitespace-nowrap py-2.5 pe-4 ps-2 text-end" title="{{ __('Days with the pennant in all seasons') }}">{{ __('Days') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-ui-line/70">
                    @foreach ($ranking as $i => $row)
                        <tr wire:key="pr-{{ $row['user']->id }}" @class(['pennant-row' => $row['live']])>
                            <td class="pin-cell sticky start-0 z-10 w-12 min-w-12 max-w-12 py-2.5 ps-4 pe-1 tabular-nums text-ui-muted">{{ $i + 1 }}.</td>
                            <td class="pin-cell award-sticky sticky start-12 z-10 px-2 py-2.5 max-md:max-w-44">
                                <a href="{{ route('team.show', $row['user']) }}" wire:navigate class="group flex min-w-0 items-center gap-2.5">
                                    <x-crest :team="$row['user']" :size="26" class="shrink-0" />
                                    <span class="min-w-0 truncate font-semibold group-hover:text-club group-hover:underline">{{ Friendlies::teamName($row['user']) }}</span>
                                </a>
                            </td>
                            <td class="whitespace-nowrap px-2 py-2.5 text-end font-display text-lg font-black tabular-nums {{ $i === 0 && $row['rounds'] > 0 ? 'text-gold' : 'text-club' }}">{{ $row['rounds'] }}</td>
                            <td class="whitespace-nowrap py-2.5 pe-4 ps-2 text-end tabular-nums">{{ $row['days'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
        </section>
    @endif
</div>
