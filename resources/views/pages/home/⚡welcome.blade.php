<?php

use App\Enums\MatchdayStatus;
use App\Enums\SeasonStatus;
use App\Models\MatchEvent;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\Tip;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Strona główna z banerem sezonu (etap 13): duża cyfra rzymska, hasło sezonu i sponsor („powered by”,
 * logo z linkiem do strony sponsora), a pod spodem najbliższa kolejka z odliczaniem do pierwszego gwizdka.
 * Bez aktywnego sezonu: „Sezon wkrótce”, jeśli kolejny sezon jest już w przygotowaniu, w przeciwnym razie nic.
 */
new #[Layout('layouts::public')] class extends Component {
    public function render(): View
    {
        // Podgląd linku do strony głównej (SEO 24.12.2026): najbliższy mecz Lecha z rywalem i datą (albo ostatni z wynikiem)
        // w opisie i na obrazku, więc każde udostępnienie promuje mecz i nazwę rywala.
        if ($match = \App\Support\Seo::match($this->matchday)) {
            $next = $this->matchday->status !== MatchdayStatus::Played;
            \App\Support\Seo::description(($next ? __('Next match: :match.', ['match' => $match]) : __('Last match: :match.', ['match' => $match]))
                . ' ' . __('Tip the score, pick your squad of Lech players and play in leagues and cups with other fans. Free.'));
            \App\Support\Seo::ogImage(route('og.match', $this->matchday));
        }

        // Tytuł z frazą, której szukają kibice; nazwa gry dochodzi w partials/head.
        return $this->view()->title(__('Lech Poznań match predictor'));
    }

    #[Computed]
    public function season(): ?Season
    {
        return Season::current();
    }

    /** Sezon w przygotowaniu (szkic albo zatwierdzony), pokazywany jako „wkrótce”, gdy nie ma aktywnego. */
    #[Computed]
    public function upcoming(): ?Season
    {
        return $this->season
            ? null
            : Season::whereIn('status', [SeasonStatus::Draft->value, SeasonStatus::Approved->value])->orderBy('number')->first();
    }

    /** Najbliższa kolejka bez wyniku (z rywalem i datą), a gdy wszystkie rozegrane, to ostatnia. */
    #[Computed]
    public function matchday(): ?Matchday
    {
        if (!$this->season) {
            return null;
        }

        $matchdays = Matchday::where('season_id', $this->season->id)->orderBy('number')->get();

        return $matchdays->first(fn($m) => $m->status !== MatchdayStatus::Played && $m->isReady())
            ?? $matchdays->last(fn($m) => $m->status === MatchdayStatus::Played);
    }

    /** Pojedynek kolejki (App\Support\MatchdayGraphics::duel), w pamięci 10 minut. */
    #[Computed]
    public function duel(): ?array
    {
        $matchday = $this->matchday;
        if (!$matchday) {
            return null;
        }

        return \Illuminate\Support\Facades\Cache::remember('home.duel.' . $matchday->id . '.' . $matchday->status->value, 600, fn() => \App\Support\MatchdayGraphics::duel($matchday));
    }

    /**
     * Pojedynek o Niebieski proporzec w tej kolejce (27.12.2026, App\Support\Pennant::matchOf), karta obok Pojedynku kolejki.
     *
     * @return array<string, mixed>|null
     */
    #[Computed]
    public function pennantMatch(): ?array
    {
        return $this->matchday ? \App\Support\Pennant::matchOf($this->matchday) : null;
    }

    /**
     * Pasek meczów nad tablicą: wszystkie kolejki sezonu (1–9) w równych kafelkach, do przewijania w bok.
     * Kolejka bez wpisanego meczu (brak rywala albo godziny, albo szkic) ma wartość null i wychodzi jako wyszarzony kafelek.
     *
     * @return \Illuminate\Support\Collection<int, Matchday|null> numer kolejki => kolejka
     */
    #[Computed]
    public function strip()
    {
        if (!$this->season) {
            return collect();
        }

        $matchdays = Matchday::where('season_id', $this->season->id)->get()->keyBy('number');

        return collect(range(1, Matchday::PER_SEASON))->mapWithKeys(function (int $number) use ($matchdays) {
            $matchday = $matchdays->get($number);

            return [$number => $matchday?->isReady() ? $matchday : null];
        });
    }

    /** Ostatnia rozegrana kolejka, gdy w tablicy jest już następna (wynik i protokół pod spodem). */
    #[Computed]
    public function lastPlayed(): ?Matchday
    {
        if (!$this->matchday || $this->matchday->status === MatchdayStatus::Played) {
            return null;
        }

        return Matchday::where('season_id', $this->matchday->season_id)->where('status', MatchdayStatus::Played->value)->orderByDesc('number')->first();
    }

    /**
     * Protokół meczu Lecha (gole, kartki, zmiany zawodników Lecha) rozegranej kolejki.
     *
     * @return \Illuminate\Support\Collection<int, MatchEvent>
     */
    public function protocolOf(?Matchday $matchday)
    {
        if (!$matchday || $matchday->status !== MatchdayStatus::Played || !$matchday->lech_match_id) {
            return collect();
        }

        return MatchEvent::with(['player:id,name', 'other:id,name'])->where('lech_match_id', $matchday->lech_match_id)->orderBy('id')->get();
    }

    /** Ciekawostki sezonu (celność typów, najskuteczniejsi) albo null przed pierwszą rozegraną kolejką. */
    #[Computed]
    public function seasonStats(): ?array
    {
        return $this->season ? \App\Support\HomeStats::season($this->season) : null;
    }

    /** Rotujące rankingi ciekawostek sezonu (wyniki, rozstrzygnięcia, serie, zawodnicy, czyste konta, pytania). */
    #[Computed]
    public function boards(): array
    {
        return $this->season ? \App\Support\HomeStats::boards($this->season) : [];
    }

    /** Ostatni mistrzowie najważniejszych rozgrywek (App\Support\CompetitionHistory). */
    #[Computed]
    public function champions(): array
    {
        return \App\Support\CompetitionHistory::latestChampions();
    }

    /**
     * Stan typu zalogowanego gracza w tej kolejce: odpowiedzi na pytania jego zestawów i wystawieni zawodnicy (wszystkie typy rozgrywek).
     *
     * @return array{answered: int, questions: int, players: int}|null
     */
    #[Computed]
    public function myTipStatus(): ?array
    {
        if (!$this->matchday || !auth()->check()) {
            return null;
        }

        // Pytania z zestawów rozgrywek, w których gracz jeszcze gra (każdy typ rozgrywek ma osobny zestaw).
        $sets = collect(\App\Support\PlayerCompetitions::types(auth()->id(), $this->matchday->season_id, $this->matchday->number))->map(fn ($set) => $set->value)->all();
        $questionIds = \App\Models\MatchdayQuestion::where('matchday_id', $this->matchday->id)->whereIn('score_set', $sets)->pluck('id');

        return [
            'answered' => $questionIds->isEmpty() ? 0 : \App\Models\QuestionAnswer::whereIn('matchday_question_id', $questionIds)->where('user_id', auth()->id())->count(),
            'questions' => $questionIds->count(),
            'players' => \App\Models\DesignatedPlayer::where('matchday_id', $this->matchday->id)->where('user_id', auth()->id())->count(),
        ];
    }

    /**
     * Liga gracza w bieżącym sezonie: pięć miejsc wokół gracza (cała tabela pod linkiem). Gość albo gracz
     * bez ligi widzi czołówkę Ekstraklasy. Przy każdym miejscu strefa (awans, spadek), zmiana miejsca po ostatniej
     * kolejce i forma z pięciu ostatnich meczów; pod tabelą najbliższa kolejka z rywalem gracza (18.11.2026).
     *
     * @return array{name: string, key: string, url: string, round: int, mine: ?array<string, mixed>, rows: array<int, array<string, mixed>>, rival: ?array{name: string, url: ?string, bot: bool}}|null
     */
    #[Computed]
    public function myLeague(): ?array
    {
        if (!$this->season) {
            return null;
        }

        $team = auth()->check() ? \App\Models\SeasonTeam::where('season_id', $this->season->id)->where('user_id', auth()->id())->first() : null;
        $entry = $team ? \App\Models\CompetitionEntry::with('competition')->where('season_team_id', $team->id)
            ->whereHas('competition', fn($q) => $q->where('season_id', $this->season->id)->whereIn('type', [\App\Enums\CompetitionType::League->value, \App\Enums\CompetitionType::Swiss->value]))
            ->first() : null;

        $competition = $entry?->competition ?? \App\Models\Competition::where('season_id', $this->season->id)
            ->where('type', \App\Enums\CompetitionType::League->value)->where('tier', \App\Enums\League::Ekstraklasa->value)->first();

        if (!$competition) {
            return null;
        }

        // Tabela ligi z formą i zmianą miejsc jest wspólna dla wszystkich graczy i zmienia się dopiero po rozliczeniu
        // kolejki, więc liczymy ją raz (PageCache, 09.12.2026: szybkość strony głównej); „me” dokładamy osobno.
        // W pamięci podręcznej trzymamy tylko tablice i liczby (cache.serializable_classes = false: model zapisany w cache
        // wraca jako __PHP_Incomplete_Class i strona główna dawała błąd 500 od drugiego odczytu, 10.12.2026); drużyny
        // doczytujemy poniżej jednym zapytaniem.
        $league = \App\Support\PageCache::remember('home:league:v2:' . $competition->id, function () use ($competition): array {
            // Rozegrane mecze ligi od najnowszych: ostatnia kolejka z wynikiem, forma i zmiana miejsc.
            $played = \App\Models\Fixture::where('competition_id', $competition->id)->whereNotNull('home_goals')
                ->orderByDesc('round')->toBase()->get(['round', 'home_entry_id', 'away_entry_id', 'home_goals', 'away_goals']);
            $round = (int) ($played->first()->round ?? 0);
            $table = \App\Support\Standings::for($competition)->values();
            $before = $round >= 2 ? \App\Support\Standings::for($competition, null, $round - 1)->pluck('entry_id')->flip() : collect();

            $rows = $table->map(fn($row, $index) => [
                'place' => $index + 1,
                'entry' => $row['entry_id'],
                'team_id' => $row['team']?->id,
                'name' => $row['team']?->name ?? '—',
                'bot' => (bool) $row['team']?->is_bot,
                'goals' => $row['for'] . ':' . $row['against'],
                'points' => $row['points'],
                'zone' => \App\Support\Standings::zone($competition, $index + 1, $table->count()),
                'move' => $before->has($row['entry_id']) ? (int) $before[$row['entry_id']] - $index : 0,
                // Forma: pięć ostatnich meczów od najstarszego, W/D/L.
                'form' => $played->filter(fn($f) => (int) $f->home_entry_id === $row['entry_id'] || (int) $f->away_entry_id === $row['entry_id'])
                    ->take(5)->reverse()->map(function ($f) use ($row): string {
                        [$for, $against] = (int) $f->home_entry_id === $row['entry_id'] ? [$f->home_goals, $f->away_goals] : [$f->away_goals, $f->home_goals];

                        return $for > $against ? 'W' : ($for == $against ? 'D' : 'L');
                    })->values()->all(),
            ])->all();

            return ['round' => $round, 'rows' => $rows];
        });
        $round = $league['round'];
        $teams = \App\Models\SeasonTeam::query()->with(['user:id,name,team_name', 'bot:id,name'])
            ->whereIn('id', collect($league['rows'])->pluck('team_id')->filter()->all())->get()->keyBy('id');
        $rows = collect($league['rows'])->map(fn(array $row) => $row + [
            'team' => $teams[$row['team_id'] ?? 0] ?? null,
            'me' => $entry !== null && $row['entry'] === $entry->id,
        ]);

        $mine = $rows->search(fn($row) => $row['me']);
        // Siedem wierszy z drużyną gracza w środku (3 wyżej, 3 niżej); przy górze lub dole tabeli okno się przesuwa,
        // np. trzecia od końca: cztery wyżej i dwie niżej (09.12.2026).
        $size = 7;
        $start = $mine === false ? 0 : max(0, min($mine - intdiv($size, 2), $rows->count() - $size));
        $shown = $rows->slice($start, $size)->values();

        // Rywal gracza w najbliższej kolejce bez wyniku.
        $rival = null;
        if ($entry && $this->matchday && $this->matchday->status !== MatchdayStatus::Played) {
            $fixture = \App\Models\Fixture::where('competition_id', $competition->id)->where('round', $this->matchday->number)
                ->where(fn($q) => $q->where('home_entry_id', $entry->id)->orWhere('away_entry_id', $entry->id))->first();
            $otherId = $fixture ? ((int) $fixture->home_entry_id === $entry->id ? $fixture->away_entry_id : $fixture->home_entry_id) : null;
            $other = $otherId ? \App\Models\CompetitionEntry::with('seasonTeam.user:id,name,team_name', 'seasonTeam.bot:id,name')->find($otherId)?->seasonTeam : null;
            if ($other) {
                $rival = [
                    'name' => $other->name,
                    'url' => $other->user ? route('team.show', $other->user) : ($other->bot ? route('bot.show', $other->bot) : null),
                    'bot' => $other->is_bot,
                ];
            }
        }

        return [
            'name' => $competition->name ?: $competition->type->label(),
            'key' => $competition->trophyKey(),
            'url' => route('results', ['season_slug' => 'sezon-' . $this->season->number, 'competition_slug' => $competition->slug()]) . ($team ? '?team=' . $team->id : ''),
            'round' => $round,
            'mine' => $mine === false ? null : $rows[$mine],
            'rows' => $shown->all(),
            'rival' => $rival,
        ];
    }

    /**
     * Składy zalogowanego gracza w najbliższej kolejce (prawa część karty kolejki), pusta lista dla gościa i po rozliczeniu.
     *
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function mySquads(): array
    {
        return auth()->check() && $this->matchday && $this->matchday->status !== MatchdayStatus::Played
            ? \App\Support\MySquads::for((int) auth()->id(), $this->matchday)
            : [];
    }

    /**
     * Wolne miejsca na sparing na planszy składów (28.12.2026, MySquads::freeSlots).
     *
     * @return list<string>
     */
    #[Computed]
    public function freeFriendlySlots(): array
    {
        return auth()->check() && $this->matchday && $this->matchday->status !== MatchdayStatus::Played
            ? \App\Support\MySquads::freeSlots((int) auth()->id(), $this->matchday)
            : [];
    }

    /** „Dodaj do puli sparingowej” na wolnym miejscu planszy składów. */
    public function joinFriendlyPool(): void
    {
        $user = auth()->user();
        if (! $user || ! \App\Support\Friendlies::on()) {
            return;
        }
        \App\Support\FriendlyPairing::join($user);
        $this->friendlyArranged();
        $this->dispatch('ui-toast', variant: 'success', text: __('You are in the friendly pool. Set your squad, the rival comes soon.'));
    }

    /** Dopisanie do puli: plansza składów od nowa. */
    public function friendlyArranged(): void
    {
        unset($this->mySquads, $this->freeFriendlySlots);
    }

    /**
     * „Twój tydzień” (16.12.2026): cztery kafelki dla zalogowanego gracza na górze strony głównej: typ na najbliższą
     * kolejkę, punkty z ostatniej rozliczonej kolejki na tle średniej, miejsce w lidze ze zmianą i forma z pięciu meczów.
     *
     * @return array{last: ?array{number: int, mine: float, average: float}, league: ?array<string, mixed>}|null
     */
    #[Computed]
    public function week(): ?array
    {
        $user = auth()->user();
        if (!$user instanceof \App\Models\User || !$this->season) {
            return null;
        }
        $rows = array_values(array_filter(\App\Support\TeamRecords::progress($user, $this->season), fn($row) => $row['mine'] !== null));
        $last = $rows === [] ? null : $rows[array_key_last($rows)];

        return [
            'last' => $last ? ['number' => (int) $last['number'], 'mine' => (float) $last['mine'], 'average' => (float) $last['average']] : null,
            'league' => $this->myLeague['mine'] ?? null,
        ];
    }

    /** Typ zalogowanego gracza na tę kolejkę (null, gdy brak albo gość). */
    #[Computed]
    public function myTip(): ?Tip
    {
        return $this->matchday && auth()->check()
            ? Tip::where('matchday_id', $this->matchday->id)->where('user_id', auth()->id())->first()
            : null;
    }
}; ?>

<div class="flex w-full flex-col gap-6">
    @if ($this->season)
        @php
            $season = $this->season;
        @endphp

        {{-- Baner sezonu (wzór dla banerów innych stron: x-page-banner) --}}
        <x-page-banner :heading="__('Lech Poznań match predictor')" :title="$season->title" :subtitle="filled($season->slogan) ? $season->slogan : null" :image="$season->sponsor_banner_url" :slides="\App\Models\BannerCampaign::forSlot(\App\Enums\BannerSlot::Season)">
            <x-slot:aside>
                @if ($season->sponsor_logo_url || filled($season->sponsor_name))
                    @php
                        $sponsorTag = filled($season->sponsor_url) ? 'a' : 'div';
                    @endphp
                    <{{ $sponsorTag }}
                        @if (filled($season->sponsor_url)) href="{{ $season->sponsor_url }}" target="_blank" rel="noopener sponsored" @endif
                        class="flex shrink-0 items-center gap-4 self-start rounded-2xl bg-black/30 p-3 pe-5 ring-1 ring-white/15 backdrop-blur transition hover:bg-black/40 md:self-auto">
                        @if ($season->sponsor_logo_url)
                            @php $logo = \App\Support\ResponsiveImage::forUrl($season->sponsor_logo_url, [96, 160], 240); @endphp
                            <img src="{{ $season->sponsor_logo_url }}" alt="{{ $season->sponsor_name ?? '' }}" width="80" height="80" decoding="async"
                                @if ($logo['srcset']) srcset="{{ $logo['srcset'] }}" sizes="(min-width: 640px) 80px, 64px" @endif
                                class="size-16 rounded-xl bg-white object-contain p-1.5 shadow-lg sm:size-20">
                        @endif
                        <span class="grid gap-0.5">
                            {{-- Napis z panelu Sezony („Sponsor sezonu”, „Patron medialny”…), domyślnie „powered by” --}}
                            <span class="text-[11px] font-semibold uppercase tracking-widest text-lech-200">{{ $season->sponsor_label ?: 'powered by' }}</span>
                            @if (filled($season->sponsor_name))
                                <span class="text-lg font-bold leading-tight">{{ $season->sponsor_name }}</span>
                            @endif
                        </span>
                    </{{ $sponsorTag }}>
                @endif
            </x-slot:aside>
        </x-page-banner>

        {{-- Na żywo: wynik, minuta i ostatnie zmiany z przejściem do Studia (widoczne tylko w trakcie meczu) --}}
        @include('partials.live-strip')

        {{-- Odliczanie do nowego sezonu (App\Support\SeasonLaunch, 15.12.2026) --}}
        @include('partials.season-countdown')

        {{-- Ostrzeżenie „kartki” po kolejkach bez typu (App\Support\Inactivity). --}}
        @auth
            <x-inactivity-warning />
            {{-- Pierwsze kroki nowego gracza (15.12.2026): lista startowa, sama się chowa po komplecie albo „Ukryj” --}}
            <livewire:pages::home.first-steps />
            {{-- Zachęta do powiadomień i instalacji aplikacji (sama się chowa, gdy są włączone) --}}
            @if (\App\Support\Push::enabled())
                <livewire:pages::home.push-nudge />
            @endif
            {{-- Kanał WhatsApp gry (25.12.2026): karta do zamknięcia, gdy admin wpisał adres kanału --}}
            @include('partials.whatsapp-nudge')
        @endauth

        {{-- Twój tydzień (16.12.2026): typ, ostatnia kolejka, miejsce w lidze i forma w jednym rzędzie kafelków --}}
        @if ($week = $this->week)
            @php
                $wMatchday = $this->matchday;
                $wOpen = $wMatchday && $wMatchday->status !== \App\Enums\MatchdayStatus::Played && $wMatchday->isOpenForTips();
                $wTip = $this->myTip;
                $wStatus = $this->myTipStatus;
                $wLeague = $week['league'];
                $wLast = $week['last'];
                $wHot = $wOpen && !$wTip;
                $wTipUrl = $wMatchday ? route('tips', ['matchday_slug' => 'kolejka-' . $wMatchday->number]) : route('tips');
                $wFmt = fn(float $v): string => \Illuminate\Support\Number::format($v, maxPrecision: 1, locale: app()->getLocale());
            @endphp
            <section class="space-y-2.5" aria-label="{{ __('Your week') }}">
                <h2 class="flex items-center gap-2 font-display text-lg font-bold">
                    <x-ui.icon name="sparkles" variant="mini" class="text-club" />{{ __('Your week') }}
                </h2>
                <div class="grid grid-cols-2 gap-2.5 lg:grid-cols-4">
                    {{-- Typ na najbliższą kolejkę: bez typu przy otwartym typowaniu kafelek w barwach klubu --}}
                    <a href="{{ $wTipUrl }}" wire:navigate style="--i: 0" @class([
                        'ui-rise ui-lift group relative flex min-h-32 flex-col overflow-hidden rounded-2xl p-4 transition',
                        'lech-banner text-white' => $wHot,
                        'border border-ui-line bg-ui-surface' => !$wHot,
                    ])>
                        @if ($wHot)
                            <span class="ui-stripes pointer-events-none absolute inset-0 opacity-60"></span>
                        @endif
                        <span class="relative flex items-center justify-between gap-2">
                            <span @class(['text-[11px] font-bold uppercase tracking-wider', 'text-lech-100' => $wHot, 'text-ui-muted' => !$wHot])>{{ $wMatchday ? __('Matchday :number', ['number' => $wMatchday->number]) : __('Your tip') }}</span>
                            <x-ui.icon :name="$wTip ? 'check-circle' : 'pencil-square'" variant="mini" @class(['size-5', 'text-good' => $wTip, 'text-(--club-accent)' => !$wTip]) />
                        </span>
                        @if ($wTip)
                            <span class="relative mt-auto font-display text-3xl font-bold leading-none tabular-nums" data-no-count>{{ $wTip->score($wMatchday?->is_home) }}</span>
                            <span class="relative mt-1.5 text-xs text-ui-muted">{{ __('Your tip') }}@if ($wStatus) · {{ __('Players: :count', ['count' => $wStatus['players']]) }}@endif</span>
                        @elseif ($wOpen)
                            <span class="relative mt-auto font-display text-xl font-bold leading-tight text-(--club-accent)">{{ __('Tip now') }}</span>
                            <span class="relative mt-1.5 inline-flex items-center gap-1 text-xs text-lech-100">{{ __('No tip yet') }}<x-ui.icon name="arrow-right" variant="micro" class="transition group-hover:translate-x-0.5" /></span>
                        @else
                            <span class="relative mt-auto font-display text-xl font-bold leading-tight text-ui-muted">{{ __('Tip missing') }}</span>
                        @endif
                    </a>

                    {{-- Ostatnia rozliczona kolejka: punkty gracza na tle średniej wszystkich --}}
                    <a href="{{ route('my-stats') }}" wire:navigate style="--i: 1" class="ui-rise ui-lift relative flex min-h-32 flex-col rounded-2xl border border-ui-line bg-ui-surface p-4 transition">
                        <span class="flex items-center justify-between gap-2">
                            <span class="text-[11px] font-bold uppercase tracking-wider text-ui-muted">{{ $wLast ? __('Matchday :number', ['number' => $wLast['number']]) : __('Last matchday') }}</span>
                            <x-ui.icon name="chart-bar" variant="mini" class="size-5 text-club" />
                        </span>
                        @if ($wLast)
                            @php $wDiff = $wLast['mine'] - $wLast['average']; @endphp
                            <span class="mt-auto flex items-baseline gap-1.5">
                                <span class="font-display text-3xl font-bold leading-none tabular-nums">{{ $wFmt($wLast['mine']) }}</span>
                                <span class="text-sm font-semibold text-ui-muted">{{ __('pts') }}</span>
                            </span>
                            <span @class(['mt-1.5 inline-flex items-center gap-1 text-xs font-semibold', 'text-good' => $wDiff > 0, 'text-bad' => $wDiff < 0, 'text-ui-muted' => $wDiff == 0])>
                                <x-ui.icon :name="$wDiff >= 0 ? 'arrow-trending-up' : 'arrow-down'" variant="micro" />
                                {{ __('average :value', ['value' => $wFmt($wLast['average'])]) }}
                            </span>
                        @else
                            <span class="mt-auto text-sm text-ui-muted">{{ __('Points appear after the first settled matchday.') }}</span>
                        @endif
                    </a>

                    {{-- Miejsce w lidze ze zmianą po ostatniej kolejce --}}
                    <a href="{{ $this->myLeague['url'] ?? route('results') }}" wire:navigate style="--i: 2" class="ui-rise ui-lift relative flex min-h-32 flex-col rounded-2xl border border-ui-line bg-ui-surface p-4 transition">
                        <span class="flex items-center justify-between gap-2">
                            <span class="truncate text-[11px] font-bold uppercase tracking-wider text-ui-muted">{{ $this->myLeague['name'] ?? __('League place') }}</span>
                            <x-ui.icon name="trophy" variant="mini" class="size-5 shrink-0 text-(--club-accent)" />
                        </span>
                        @if ($wLeague)
                            <span class="mt-auto flex items-baseline gap-2">
                                <span class="font-display text-3xl font-bold leading-none tabular-nums">{{ $wLeague['place'] }}.</span>
                                <span class="text-sm font-semibold text-ui-muted">{{ __('place') }}</span>
                            </span>
                            <span @class(['mt-1.5 inline-flex items-center gap-1 text-xs font-semibold', 'text-good' => $wLeague['move'] > 0, 'text-bad' => $wLeague['move'] < 0, 'text-ui-muted' => $wLeague['move'] === 0])>
                                @if ($wLeague['move'] > 0)
                                    <x-ui.icon name="arrow-trending-up" variant="micro" />{{ __('up :count', ['count' => $wLeague['move']]) }}
                                @elseif ($wLeague['move'] < 0)
                                    <x-ui.icon name="arrow-down" variant="micro" />{{ __('down :count', ['count' => -$wLeague['move']]) }}
                                @else
                                    {{ __('No change') }}
                                @endif
                                · {{ $wLeague['points'] }} {{ __('pts') }}
                            </span>
                        @else
                            <span class="mt-auto text-sm text-ui-muted">{{ __('You are not in a league this season.') }}</span>
                        @endif
                    </a>

                    {{-- Forma: pięć ostatnich meczów ligowych, od najstarszego --}}
                    <a href="{{ $this->myLeague['url'] ?? route('results') }}" wire:navigate style="--i: 3" class="ui-rise ui-lift relative flex min-h-32 flex-col rounded-2xl border border-ui-line bg-ui-surface p-4 transition">
                        <span class="flex items-center justify-between gap-2">
                            <span class="text-[11px] font-bold uppercase tracking-wider text-ui-muted">{{ __('Form in the league') }}</span>
                            <x-ui.icon name="fire" variant="mini" class="size-5 text-bad" />
                        </span>
                        @if ($wLeague && $wLeague['form'] !== [])
                            <span class="mt-auto flex gap-1">
                                @foreach ($wLeague['form'] as $wForm)
                                    <span @class(['ui-pop grid size-7 place-items-center rounded-lg text-xs font-black text-white shadow-sm', 'bg-good' => $wForm === 'W', 'bg-zinc-400 dark:bg-zinc-500' => $wForm === 'D', 'bg-bad' => $wForm === 'L'])>{{ __($wForm) }}</span>
                                @endforeach
                            </span>
                            <span class="mt-1.5 text-xs text-ui-muted">{{ trans_choice(':count match|:count matches', count($wLeague['form']), ['count' => count($wLeague['form'])]) }}</span>
                        @else
                            <span class="mt-auto text-sm text-ui-muted">{{ __('No matches played yet.') }}</span>
                        @endif
                    </a>
                </div>
                {{-- Po rozliczonej kolejce: skrót do grafiki „Moja kolejka” z udostępnianiem na X jednym kliknięciem (23.12.2026) --}}
                @if ($wLast)
                    <a href="{{ route('my-live') }}#my-matchday-story" wire:navigate
                        class="flex items-center justify-center gap-2 rounded-xl border border-ui-line bg-ui-surface px-4 py-2 text-sm font-semibold transition hover:bg-ui-raised">
                        <svg class="size-3.5" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M18.244 2.25h3.308l-7.227 8.26 8.502 11.24H16.17l-5.214-6.817L4.99 21.75H1.68l7.73-8.835L1.254 2.25H8.08l4.713 6.231zm-1.161 17.52h1.833L7.084 4.126H5.117z" /></svg>
                        {{ __('Share your matchday on X') }}
                        <x-ui.icon name="arrow-right" variant="micro" class="size-4" />
                    </a>
                @endif
            </section>
        @endif

        {{-- Pasek meczów Lecha: wszystkie kolejki sezonu w równych kafelkach. Mieszczą się w jednym rzędzie na szerokim ekranie,
             węższe ekrany przesuwają je w bok bez widocznego suwaka: palcem albo strzałkami po bokach (bieżąca kolejka
             przewija się sama na środek, gdy układ jest już policzony, i ponownie po każdej zmianie rozmiaru paska lub kafelków, np. po
             wczytaniu czcionek, dopóki gracz sam go nie przesunie; 13.12.2026). Mecze jeszcze niewpisane są wyszarzone.
             28.12.2026: bieżąca kolejka ma być zawsze widoczna. Pasek wraca do niej też wtedy, gdy wjeżdża na ekran, po powrocie na stronę
             i po zmianie szerokości okna. Za przesunięcie przez gracza liczy się tylko ruch w bok (przeciągnięcie, kółko z Shiftem,
             strzałki), a nie przewijanie całej strony palcem albo kółkiem nad paskiem. Pasek przewija się przez scrollTo w poziomie,
             więc strona nie skacze w pionie. Bieżący kafelek ma znacznik data-strip-current, a nie data-current: kafelki to linki
             wire:navigate, a Livewire sam ustawia i zdejmuje data-current na takich linkach (link do strony, na której jesteś),
             więc po starcie skryptów znacznik znikał i pasek nie miał do czego się przewinąć. --}}
        @if ($this->strip->isNotEmpty())
            <div class="relative"
                x-data="{
                    left: false, right: false, touched: false,
                    check() { const n = this.$refs.strip; this.left = n.scrollLeft > 4; this.right = n.scrollLeft + n.clientWidth < n.scrollWidth - 4 },
                    go(dir) { const n = this.$refs.strip; this.touched = true; n.scrollBy({ left: dir * n.clientWidth * 0.8, behavior: 'smooth' }) },
                    focus() {
                        const n = this.$refs.strip, c = n.querySelector('[data-strip-current]');
                        if (c && n.scrollWidth > n.clientWidth) {
                            const nr = n.getBoundingClientRect(), cr = c.getBoundingClientRect();
                            n.scrollTo({ left: n.scrollLeft + cr.left - nr.left - (nr.width - cr.width) / 2, behavior: 'instant' });
                        }
                        this.check();
                    },
                    auto() { if (! this.touched) this.focus(); else this.check() },
                }"
                x-init="
                    const n = $refs.strip, ro = new ResizeObserver(() => auto());
                    ro.observe(n); [...n.children].forEach(el => ro.observe(el));
                    new IntersectionObserver(es => es.some(e => e.isIntersecting) && auto()).observe(n);
                    let x0 = 0, y0 = 0;
                    n.addEventListener('pointerdown', e => { if (e.pointerType === 'mouse') touched = true }, { passive: true });
                    n.addEventListener('touchstart', e => { x0 = e.touches[0].clientX; y0 = e.touches[0].clientY }, { passive: true });
                    n.addEventListener('touchmove', e => { if (Math.abs(e.touches[0].clientX - x0) > Math.abs(e.touches[0].clientY - y0)) touched = true }, { passive: true });
                    n.addEventListener('wheel', e => { if (e.shiftKey || Math.abs(e.deltaX) > Math.abs(e.deltaY)) touched = true }, { passive: true });
                    n.addEventListener('keydown', () => { touched = true });
                    $nextTick(() => requestAnimationFrame(() => focus()));
                    [300, 1000, 2500].forEach(ms => setTimeout(() => auto(), ms));
                    ['load', 'pageshow', 'livewire:navigated'].forEach(ev => window.addEventListener(ev, () => auto(), { once: true }));
                "
                @resize.window.debounce.150ms="auto()">
            <nav x-ref="strip" @scroll.debounce.50ms="check()" class="-mx-4 -my-1 flex snap-x gap-2 overflow-x-auto px-4 py-1 [scrollbar-width:none] sm:mx-0 sm:px-0 [&::-webkit-scrollbar]:hidden" aria-label="{{ __('Lech matches') }}" data-no-swipe>
                @foreach ($this->strip as $number => $item)
                    @if ($item)
                        @php
                            $itemPlayed = $item->status === \App\Enums\MatchdayStatus::Played;
                            $itemCurrent = $this->matchday?->id === $item->id;
                            $rowsOf = $item->is_home
                                ? [['Lech', $item->lech_goals, true], [$item->opponent, $item->opponent_goals, false]]
                                : [[$item->opponent, $item->opponent_goals, false], ['Lech', $item->lech_goals, true]];
                        @endphp
                        <a href="{{ $itemPlayed ? route('results') : route('tips', ['matchday_slug' => 'kolejka-' . $item->number]) }}" wire:navigate wire:key="strip-{{ $number }}"
                            title="{{ $item->is_home ? config('club.short_name') . ' – ' . $item->opponent : $item->opponent . ' – ' . config('club.short_name') }}" @if ($itemCurrent) data-strip-current @endif
                            @class(['group relative min-w-36 flex-1 basis-0 snap-start overflow-hidden rounded-xl px-3 py-2 transition hover:-translate-y-0.5',
                                'bg-club text-club-ink shadow-sm' => $itemCurrent,
                                'border border-ui-line bg-ui-surface' => !$itemCurrent])>
                            {{-- Barwy rywala (16.12.2026): pasek u góry i skośne pasy w rogu, jak na wyborze kolejki w typowaniu --}}
                            @if ($rivalStripe = \App\Models\Rival::stripe(\App\Models\Rival::colorsFor($item->opponent)))
                                <span class="absolute inset-x-0 top-0 h-1" style="{{ $rivalStripe }}; box-shadow: 0 1px 0 color-mix(in srgb, var(--ui-ink) 28%, transparent)"></span>
                            @endif
                            <x-rival-bands :name="$item->opponent" :on-club="$itemCurrent" :class="$itemCurrent ? 'opacity-60' : 'opacity-50'" />
                            <span @class(['relative flex items-center justify-between gap-2 text-[11px] font-bold uppercase tracking-wide', 'text-(--club-accent)' => $itemCurrent, 'text-ui-muted' => !$itemCurrent])>
                                <span class="truncate">{{ __('Matchday :number', ['number' => $number]) }}</span>
                                <span class="shrink-0 tabular-nums">{{ $item->kickoff_at?->format($itemPlayed ? 'j.m' : 'j.m H:i') }}</span>
                            </span>
                            @foreach ($rowsOf as [$teamName, $teamGoals, $isLech])
                                <span class="relative mt-0.5 flex items-center justify-between gap-2 text-sm">
                                    <span @class(['truncate', 'font-bold' => $isLech, 'font-medium' => !$isLech])>{{ $teamName }}</span>
                                    <span class="font-display font-bold tabular-nums">{{ $itemPlayed ? $teamGoals : '–' }}</span>
                                </span>
                            @endforeach
                        </a>
                    @else
                        {{-- Mecz jeszcze niewpisany: przerywana ramka, przygaszony tekst, bez linku --}}
                        <div wire:key="strip-{{ $number }}" class="min-w-36 flex-1 basis-0 snap-start rounded-xl border border-dashed border-ui-line px-3 py-2 text-ui-muted opacity-70">
                            <span class="block truncate text-[11px] font-bold uppercase tracking-wide">{{ __('Matchday :number', ['number' => $number]) }}</span>
                            <span class="mt-0.5 flex items-center justify-between gap-2 text-sm">
                                <span class="truncate font-bold">{{ config('club.short_name') }}</span>
                                <span class="font-display font-bold">–</span>
                            </span>
                            <span class="mt-0.5 flex items-center justify-between gap-2 text-sm">
                                <span class="truncate italic">{{ __('To be confirmed') }}</span>
                                <span class="font-display font-bold">–</span>
                            </span>
                        </div>
                    @endif
                @endforeach
            </nav>
            {{-- Strzałki tylko wtedy, gdy jest dokąd przewinąć --}}
            <button type="button" x-show="left" x-cloak x-transition.opacity @click="go(-1)" aria-label="{{ __('Previous matches') }}"
                class="absolute left-0 top-1/2 hidden size-8 -translate-x-1/2 -translate-y-1/2 place-items-center rounded-full bg-ui-surface text-club shadow-md ring-1 ring-ui-line hover:bg-ui-raised sm:grid">
                <x-ui.icon name="chevron-left" variant="micro" class="size-4" />
            </button>
            <button type="button" x-show="right" x-cloak x-transition.opacity @click="go(1)" aria-label="{{ __('Next matches') }}"
                class="absolute right-0 top-1/2 hidden size-8 -translate-y-1/2 translate-x-1/2 place-items-center rounded-full bg-ui-surface text-club shadow-md ring-1 ring-ui-line hover:bg-ui-raised sm:grid">
                <x-ui.icon name="chevron-right" variant="micro" class="size-4" />
            </button>
            </div>
        @endif

        {{-- Najbliższa kolejka (albo ostatnia, gdy wszystkie rozegrane): tablica wyników z odliczaniem do pierwszego gwizdka --}}
        @if ($this->matchday)
            @php
                $matchday = $this->matchday;
                $played = $matchday->status === \App\Enums\MatchdayStatus::Played;
                $open = !$played && $matchday->isOpenForTips() && $matchday->kickoff_at;
                // Gospodarz po lewej jak w prawdziwym meczu, Lech zawsze wyróżniony.
                $sides = $matchday->is_home
                    ? [['name' => 'Lech Poznań', 'lech' => true, 'goals' => $matchday->lech_goals], ['name' => $matchday->opponent, 'lech' => false, 'goals' => $matchday->opponent_goals]]
                    : [['name' => $matchday->opponent, 'lech' => false, 'goals' => $matchday->opponent_goals], ['name' => 'Lech Poznań', 'lech' => true, 'goals' => $matchday->lech_goals]];
                $lechWon = $played && $matchday->lech_goals > $matchday->opponent_goals;
                $lechLost = $played && $matchday->lech_goals < $matchday->opponent_goals;
            @endphp
            <section data-share-target class="lech-bar-shadow overflow-hidden rounded-2xl border border-ui-line bg-ui-surface">
                {{-- Belka: rodzaj kolejki, numer i rozgrywki, stan --}}
                <div class="lech-bar flex flex-wrap items-center justify-between gap-2 px-5 py-3">
                    {{-- Jeden styl plakietek: numer kolejki złotym tekstem w tytule, rozgrywki i stan jako równe pigułki, stan z kropką --}}
                    <div class="flex min-w-0 items-center gap-2.5">
                        <span class="grid size-8 shrink-0 place-items-center rounded-lg bg-white/10 ring-1 ring-white/15">
                            <x-ui.icon :name="$played ? 'flag' : 'clock'" variant="mini" class="size-4 text-lech-100" />
                        </span>
                        <span class="min-w-0 leading-tight">
                            <span class="block text-[11px] font-semibold uppercase tracking-widest text-lech-200">{{ $played ? __('Last matchday') : __('Next matchday') }}</span>
                            <span class="block truncate font-display text-base font-bold text-(--club-accent)">{{ __('Matchday :number', ['number' => $matchday->number]) }}</span>
                        </span>
                    </div>
                    <div class="flex flex-wrap items-center gap-2 text-xs [&>span]:whitespace-nowrap">
                        @if ($matchday->competitionLabel())
                            <span class="inline-flex h-7 items-center rounded-full bg-white/10 px-3 font-semibold text-lech-100 ring-1 ring-white/15">{{ $matchday->competitionLabel() }}</span>
                        @endif
                        <span class="inline-flex h-7 items-center gap-1.5 rounded-full bg-white/10 px-3 font-semibold text-white ring-1 ring-white/15">
                            <span class="relative flex size-2">
                                @if ($open)
                                    <span class="absolute inline-flex size-full animate-ping rounded-full bg-green-400 opacity-60 motion-reduce:hidden"></span>
                                @endif
                                <span class="{{ $played ? 'bg-zinc-300' : ($open ? 'bg-green-400' : 'bg-amber-400') }} relative inline-flex size-2 rounded-full"></span>
                            </span>
                            {{ $played ? __('Full time') : ($open ? __('Tipping open') : __('Tipping closed')) }}
                        </span>
                        <x-share-image :title="__('Matchday :number', ['number' => $matchday->number])" class="text-white" />
                    </div>
                </div>

                @php
                    $squads = $this->mySquads;
                    $freeSlots = $this->freeFriendlySlots;
                @endphp
                <div @class(['grid', 'lg:grid-cols-[minmax(0,1.05fr)_minmax(0,1fr)]' => $squads !== [] || $freeSlots !== []])>
                {{-- Lewa część: mecz na niebieskim tle Lecha --}}
                {{-- Kolumna na całą wysokość karty: tablica i odliczanie na środku, stan typu przy dolnej krawędzi --}}
                <div class="relative flex flex-col justify-between gap-6 overflow-hidden bg-linear-to-br from-lech-900 via-lech-800 to-lech-600 px-5 py-6 text-white sm:px-8 sm:py-8">
                    <div class="pointer-events-none absolute inset-0 bg-[radial-gradient(90%_70%_at_100%_0%,rgb(255_255_255/0.12),transparent_60%)]"></div>
                    {{-- Nowy styl (02.12.2026): ukośne pasy jak na koszulkach i banerach dużych serwisów piłkarskich --}}
                    <div class="ui-stripes pointer-events-none absolute inset-0"></div>
                    {{-- Tablica: gospodarz (zawsze z lewej, więc bez plakietek dom/wyjazd), wynik albo „vs”, gość --}}
                    <div class="relative my-auto flex flex-col gap-6">
                    {{-- Paski barw i nazwy od góry (items-start), żeby dwuwierszowa nazwa nie przesuwała jednej strony --}}
                    <div class="relative grid grid-cols-[1fr_auto_1fr] items-start gap-3 sm:gap-8">
                        @foreach ($sides as $index => $side)
                            @if ($index === 1)
                                <div class="flex flex-col items-center gap-1 self-center">
                                    @if ($played)
                                        <div class="{{ $lechWon ? 'bg-green-100 text-green-800 dark:bg-green-500/20 dark:text-green-200' : ($lechLost ? 'bg-red-100 text-red-800 dark:bg-red-500/20 dark:text-red-200' : 'bg-amber-100 text-amber-900 dark:bg-amber-500/20 dark:text-amber-200') }} flex items-center gap-2 rounded-xl px-4 py-1.5 font-display text-3xl font-bold tabular-nums sm:text-4xl">
                                            <span>{{ $sides[0]['goals'] }}</span><span class="opacity-60">:</span><span>{{ $sides[1]['goals'] }}</span>
                                        </div>
                                    @else
                                        <div class="grid size-12 place-items-center rounded-full bg-white/15 text-sm font-black uppercase tracking-widest ring-1 ring-white/25 sm:size-14 sm:text-base">vs</div>
                                    @endif
                                </div>
                            @endif
                            <div class="{{ $index === 0 ? 'items-end text-right' : 'items-start text-left' }} flex min-w-0 flex-col gap-1">
                                {{-- Barwy klubu (rywal z bazy w panelu Rywale, Lech na stałe) --}}
                                @if ($stripe = \App\Models\Rival::stripe($side['lech'] ? \App\Models\Rival::LECH_COLORS : \App\Models\Rival::colorsFor($side['name'])))
                                    <span class="mb-1 h-2 w-20 rounded-full shadow-sm ring-1 ring-black/10 sm:w-32 dark:ring-white/10" style="{{ $stripe }}"></span>
                                @endif
                                <span class="{{ $side['lech'] ? 'drop-shadow-[0_0_14px_rgb(96_165_250/0.8)]' : '' }} font-display text-xl font-bold leading-tight text-white sm:text-3xl xl:text-4xl">{{ $side['name'] }}</span>
                            </div>
                        @endforeach
                    </div>

                    {{-- Protokół meczu (tylko zawodnicy Lecha) --}}
                    @php
                        $protocol = $this->protocolOf($played ? $matchday : null);
                    @endphp
                    @if ($protocol->isNotEmpty())
                        @include('partials.match-protocol-hero', ['events' => $protocol])
                    @endif

                    @if ($matchday->kickoff_at)
                        <div class="relative flex flex-wrap items-center justify-center gap-x-2 gap-y-1.5 text-sm text-lech-100">
                            <span class="inline-flex items-center gap-1.5">
                                <x-ui.icon name="calendar-days" variant="mini" />
                                <span>{{ $matchday->kickoff_at->translatedFormat('l, j F Y, H:i') }}</span>
                            </span>
                            {{-- Jedna kolejka do kalendarza telefonu (25.12.2026, App\Support\MatchdayCalendar); wszystkie: ustawienia powiadomień --}}
                            @if (\App\Support\MatchdayCalendar::addable($matchday))
                                <a href="{{ route('calendar.matchday', $matchday) }}" data-share-hide
                                    x-data x-on:click="setTimeout(() => $dispatch('ui-toast', { text: @js(auth()->check() ? __('Matchday :number is going to your calendar. Want all of them? Settings, Notifications.', ['number' => $matchday->number]) : __('Matchday :number is going to your calendar.', ['number' => $matchday->number])), variant: 'success' }), 400)"
                                    class="inline-flex h-7 items-center gap-1 rounded-full bg-white/10 px-2.5 text-xs font-semibold text-white ring-1 ring-white/15 transition hover:bg-white/20 active:scale-95"
                                    title="{{ __('Add to calendar') }}">
                                    <x-ui.icon name="plus" variant="micro" class="size-3.5" />
                                    {{ __('To calendar') }}
                                </a>
                            @endif
                        </div>
                    @endif

                    {{-- Odliczanie do pierwszego gwizdka (koniec typowania): kafelki dni, godzin, minut, sekund --}}
                    @if ($open)
                        <div x-data="{
                                end: {{ $matchday->kickoff_at->getTimestamp() * 1000 }},
                                parts: [0, 0, 0, 0],
                                tick() {
                                    let s = Math.max(0, Math.floor((this.end - Date.now()) / 1000));
                                    this.parts = [Math.floor(s / 86400), Math.floor(s % 86400 / 3600), Math.floor(s % 3600 / 60), s % 60];
                                },
                            }" x-init="tick(); setInterval(() => tick(), 1000)" class="relative space-y-2 text-center">
                            <div class="text-xs font-bold uppercase tracking-widest text-lech-100">{{ __('Tipping closes in') }}</div>
                            {{-- Tablica klapkowa jak na dworcu: każda cyfra na osobnej klapce (uiFlap), przy zmianie się przewraca. --}}
                            @php
                                $dayDigits = max(2, strlen((string) intdiv(max(0, $matchday->kickoff_at->getTimestamp() - now()->getTimestamp()), 86400)));
                            @endphp
                            <div class="flex flex-wrap justify-center gap-3 sm:gap-5">
                                @foreach ([__('days'), __('hours'), __('min'), __('sec')] as $unit)
                                    @php
                                        $part = $loop->index;
                                        $width = $part === 0 ? $dayDigits : 2;
                                    @endphp
                                    <div class="flex flex-col items-center gap-1.5">
                                        <div class="flex gap-[3px] text-4xl sm:text-5xl" role="timer" aria-label="{{ $unit }}">
                                            @for ($d = 0; $d < $width; $d++)
                                                <span class="flap" x-data="uiFlap('0')" x-effect="set(String(parts[{{ $part }}]).padStart({{ $width }}, '0').slice(-{{ $width }})[{{ $d }}])">
                                                    <span class="flap-half flap-top"><span x-text="cur"></span></span>
                                                    <span class="flap-half flap-bottom"><span x-text="flipping ? prev : cur"></span></span>
                                                    <template x-if="flipping">
                                                        <span>
                                                            <span class="flap-half flap-top flap-leaf-top"><span x-text="prev"></span></span>
                                                            <span class="flap-half flap-bottom flap-leaf-bottom" @animationend="flipping = false"><span x-text="cur"></span></span>
                                                        </span>
                                                    </template>
                                                </span>
                                            @endfor
                                        </div>
                                        <div class="text-[11px] font-medium uppercase tracking-wider text-lech-200">{{ $unit }}</div>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    </div>

                    {{-- Akcje: typowanie albo wyniki --}}
                    <div class="relative flex flex-wrap items-center justify-center gap-2 border-t border-white/15 pt-5">
                        @if ($played)
                            <x-ui.btn :href="route('results')" wire:navigate icon="trophy">{{ __('Results and tables') }}</x-ui.btn>
                        @elseif (!auth()->check())
                            <x-ui.btn variant="primary" :href="route('login')" wire:navigate>{{ __('Log in to tip') }}</x-ui.btn>
                        @elseif ($matchday->isOpenForTips())
                            {{-- Stan typu: wynik, pytania i zawodnicy jako równe kafelki, przycisk tej samej wysokości obok --}}
                            @php
                                $status = $this->myTipStatus;
                                $tipUrl = route('tips', ['matchday_slug' => 'kolejka-' . $matchday->number]);
                                $tiles = [
                                    [__('Score'), $this->myTip?->score($matchday->is_home) ?? '–', $this->myTip ? 'done' : 'missing'],
                                ];
                                if ($status && $status['questions'] > 0) {
                                    $tiles[] = [__('Questions'), $status['answered'] . '/' . $status['questions'], $status['answered'] >= $status['questions'] ? 'done' : ($status['answered'] > 0 ? 'partial' : 'missing')];
                                }
                                $tiles[] = [__('Lech players picked'), (string) ($status['players'] ?? 0), ($status['players'] ?? 0) > 0 ? 'done' : 'missing'];
                            @endphp
                            {{-- Jeden styl kafelków (szkło na niebieskim tle), stan typu kolorem paska i ikony: zielony gotowe, bursztynowy niepełne, czerwony brak --}}
                            {{-- Telefon: kafelki w jednym rzędzie (po trzy albo dwa), przycisk pod nimi na całą szerokość --}}
                            <div @class(['grid w-full gap-2 sm:gap-3', 'grid-cols-3' => count($tiles) === 3, 'grid-cols-2' => count($tiles) === 2])>
                                @foreach ($tiles as [$label, $value, $state])
                                    <a href="{{ $tipUrl }}" wire:navigate @class([
                                        'group relative flex min-h-20 flex-col justify-between gap-2 overflow-hidden rounded-xl border border-white/15 bg-white/10 px-2.5 py-3 text-left shadow-sm transition hover:-translate-y-0.5 hover:bg-white/15 hover:shadow-md sm:min-h-24 sm:gap-3 sm:px-4 sm:py-3.5',
                                    ])>
                                        <span @class([
                                            'absolute inset-x-0 top-0 h-1',
                                            'bg-green-400' => $state === 'done',
                                            'bg-amber-400' => $state === 'partial',
                                            'bg-red-400' => $state === 'missing',
                                        ])></span>
                                        <span class="flex min-w-0 items-center justify-between gap-1 text-[11px] font-bold uppercase tracking-wide text-lech-100 sm:gap-2 sm:text-[11px] sm:tracking-wider">
                                            <span class="min-w-0 truncate">{{ $label }}</span>
                                            <x-ui.icon :name="$state === 'done' ? 'check-circle' : ($state === 'partial' ? 'exclamation-circle' : 'plus-circle')" variant="mini"
                                                :class="'shrink-0 '.($state === 'done' ? 'text-green-400' : ($state === 'partial' ? 'text-amber-400' : 'text-red-400'))" />
                                        </span>
                                        <span class="font-display text-2xl font-bold leading-none tabular-nums text-white sm:text-3xl">{{ $value }}</span>
                                    </a>
                                @endforeach
                                <a href="{{ $tipUrl }}" wire:navigate
                                    class="group col-span-full flex min-h-14 items-center justify-center gap-2.5 rounded-xl bg-(--club-accent) px-5 py-3 text-lg font-extrabold uppercase tracking-wide text-(--club-deep) shadow-lg shadow-lech-950/40 ring-2 ring-white/20 transition hover:-translate-y-0.5 hover:brightness-105">
                                    <x-ui.icon name="pencil-square" class="size-6" />
                                    <span>{{ $this->myTip ? __('Change tip') : __('Tip now') }}</span>
                                    <x-ui.icon name="arrow-right" variant="mini" class="size-5 transition-transform group-hover:translate-x-1" />
                                </a>
                            </div>
                        @else
                            @if ($this->myTip)
                                <x-ui.badge color="zinc">{{ __('Your tip: :score', ['score' => $this->myTip->score($matchday->is_home)]) }}</x-ui.badge>
                            @endif
                            <x-ui.btn :href="route('results')" wire:navigate icon="trophy">{{ __('Results and tables') }}</x-ui.btn>
                        @endif
                    </div>
                </div>

                {{-- Prawa część: składy gracza w tej kolejce (tylko zalogowany z rozgrywkami, przed rozliczeniem) --}}
                @if ($squads !== [] || $freeSlots !== [])
                    @include('partials.my-squads', ['squads' => $squads, 'freeSlots' => $freeSlots, 'matchdayNumber' => $matchday->number, 'tipUrl' => route('tips', ['matchday_slug' => 'kolejka-' . $matchday->number])])
                @endif
                </div>
            </section>

            {{--
                Jak typują kibice (25.12.2026): rozkład typów na najbliższy mecz dla każdego, także dla gości. Najczęstszy
                wynik przed meczem tylko po oddaniu własnego typu (RivalPages::crowdFor). Grafika do udostępnienia i link
                do strony rywala.
            --}}
            @if (! $played && $matchday->isReady() && filled($matchday->opponent) && \App\Support\Modules::enabled(\App\Support\Modules::FAN_TIPS))
                @php
                    $homeCrowd = \App\Support\RivalPages::crowdFor($matchday, $this->myTip, \App\Support\Premium::isActive(auth()->user()));
                    $homeRivalColors = \App\Models\Rival::colorsFor((string) $matchday->opponent);
                    $homeTipUrl = auth()->check() ? route('tips', ['matchday_slug' => 'kolejka-' . $matchday->number]) : route('register');
                @endphp
                <section class="rounded-2xl border border-ui-line bg-ui-surface p-4 shadow-sm sm:p-5" aria-label="{{ __('How the fans tip') }}">
                    @include('partials.rival-crowd', ['crowd' => $homeCrowd, 'name' => (string) $matchday->opponent, 'colors' => $homeRivalColors, 'clubShort' => (string) config('club.short_name', 'Lech'), 'home' => (bool) $matchday->is_home])
                    <div class="mt-4 grid grid-cols-2 gap-2 sm:flex sm:flex-wrap sm:items-center">
                        @if (! $this->myTip && $matchday->isOpenForTips())
                            <a href="{{ $homeTipUrl }}" wire:navigate class="col-span-2 inline-flex h-10 items-center justify-center gap-1.5 rounded-full bg-club px-5 text-sm font-bold text-club-ink transition hover:brightness-110 sm:col-span-1">
                                <x-ui.icon name="pencil-square" variant="micro" class="size-4" />{{ auth()->check() ? __('Tip this match') : __('Join and tip') }}
                            </a>
                        @endif
                        @include('partials.crowd-graphic-link', ['matchday' => $matchday, 'class' => 'inline-flex h-10 items-center justify-center gap-1.5 rounded-full border border-ui-line px-4 text-sm font-semibold transition hover:bg-ui-raised'])
                        <a href="{{ route('rivals', ['slug' => \App\Support\RivalPages::slug($matchday->opponent)]) }}" wire:navigate class="inline-flex h-10 min-w-0 items-center justify-center gap-1.5 rounded-full border border-ui-line px-4 text-sm font-semibold transition hover:bg-ui-raised">
                            <span class="truncate">{{ __('About :rival', ['rival' => $matchday->opponent]) }}</span>
                            <x-ui.icon name="arrow-right" variant="micro" class="size-4 shrink-0" />
                        </a>
                    </div>
                </section>
            @endif

            {{-- Puls kolejki na żywo: ilu graczy już typuje, składy, pytania, pojedynki --}}
            @unless ($played)
                <livewire:pages::home.live-pulse :matchday-id="$matchday->id" :key="'live-' . $matchday->id" />
            @endunless

            {{-- Rywale w kolejce: na komputerze są w prawej kolumnie, na telefonie i tablecie tutaj, zamiast w menu „Więcej” --}}
            @auth
                <div class="xl:hidden">
                    <livewire:pages::home.rivals-panel />
                </div>
            @endauth

            {{-- Ostatni mecz Lecha (gdy w tablicy jest już następna kolejka): wynik i protokół --}}
            @if ($last = $this->lastPlayed)
                @php
                    $lastProtocol = $this->protocolOf($last);
                    $lastScore = $last->is_home ? $last->lech_goals . ':' . $last->opponent_goals : $last->opponent_goals . ':' . $last->lech_goals;
                @endphp
                <section data-share-target class="overflow-hidden rounded-2xl border border-ui-line bg-ui-surface">
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-ui-line px-5 py-3">
                        <span class="flex items-center gap-2 text-xs font-bold uppercase tracking-wider text-ui-muted">{{ __('Last matchday') }} · {{ __('Matchday :number', ['number' => $last->number]) }}
                            <x-share-image :title="__('Last matchday').' '.$last->number" class="normal-case tracking-normal" /></span>
                        <span class="text-sm font-bold">
                            {{ $last->is_home ? config('club.name') : $last->opponent }}
                            <span class="lech-bar mx-1.5 rounded-md px-2 py-0.5 tabular-nums">{{ $lastScore }}</span>
                            {{ $last->is_home ? $last->opponent : config('club.name') }}
                        </span>
                    </div>
                    @if ($lastProtocol->isNotEmpty())
                        {{-- 18.12.2026: zwarty protokół (plakietki zdarzeń, siatka zmian) bez legendy zegara --}}
                        <div class="px-5 py-4">
                            @include('partials.match-protocol-hero', ['events' => $lastProtocol, 'dark' => false])
                        </div>
                    @endif
                </section>
            @endif
        @endif

        {{--
            Pojedynek kolejki (09.12.2026): hit ligowy kolejki z herbami, miejscami i wynikiem; klik otwiera okno pojedynku.
            Od 27.12.2026 obok niego (na telefonie pod nim) Pojedynek o Niebieski proporzec, gdy to inny mecz.
        --}}
        @php
            $pennantMatch = $this->pennantMatch;
            $duel = $this->duel;
            if ($duel && $pennantMatch && (int) $duel['fixture_id'] === (int) $pennantMatch['fixture_id']) {
                $duel = null;
            }
        @endphp
        @if ($duel || $pennantMatch)
        <div @class(['grid gap-4', 'lg:grid-cols-2' => $duel && $pennantMatch])>
        @if ($duel)
            @php $duelPlayed = $duel['home_goals'] !== null && $duel['away_goals'] !== null; @endphp
            <button type="button" wire:click="$dispatch('show-duel', { id: {{ $duel['fixture_id'] }} })" title="{{ __('Match details') }}"
                class="comp-banner group relative block h-full w-full overflow-hidden rounded-2xl px-4 py-4 text-left shadow-md transition hover:-translate-y-px hover:shadow-lg sm:px-6 sm:py-5"
                style="{{ \App\Support\CompetitionColors::style($duel['key']) }}">
                {{-- Duże herby w tle po bokach, jak w kafelkach meczów (18.12.2026) --}}
                <x-crest :user-id="$duel['home_user']" :bot="$duel['home_bot']" :size="200" class="pointer-events-none absolute -bottom-12 -left-8 -rotate-12 opacity-20 sm:-bottom-20 sm:left-[3%] sm:origin-bottom-left sm:scale-150" />
                <x-crest :user-id="$duel['away_user']" :bot="$duel['away_bot']" :size="200" class="pointer-events-none absolute -bottom-12 -right-8 rotate-12 opacity-20 sm:-bottom-20 sm:right-[3%] sm:origin-bottom-right sm:scale-150" />
                <div class="relative mb-3 flex flex-wrap items-center justify-between gap-x-3 gap-y-0.5 text-[11px] font-bold uppercase tracking-widest">
                    <span class="flex items-center gap-1.5"><x-ui.icon name="bolt" variant="micro" class="comp-accent" />{{ __('Duel of the matchday') }}</span>
                    <span class="truncate opacity-80">{{ $duel['competition'] }} &middot; {{ __('Matchday :number', ['number' => $this->matchday->number]) }}</span>
                </div>
                <div class="relative mx-auto grid max-w-3xl grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] items-start gap-2 sm:gap-8">
                    @foreach ([['home', 'items-end text-right'], ['away', 'items-start text-left']] as [$side, $align])
                        @if ($side === 'away')
                            <div class="self-center text-center">
                                @if ($duelPlayed)
                                    <span class="comp-badge inline-block min-w-14 rounded-xl px-2 py-1 font-display text-2xl font-black tabular-nums shadow sm:min-w-24 sm:px-4 sm:py-1.5 sm:text-4xl">{{ $duel['home_goals'] }}:{{ $duel['away_goals'] }}</span>
                                @else
                                    <span class="font-display text-2xl font-black opacity-80">VS</span>
                                @endif
                            </div>
                        @endif
                        <div class="flex min-w-0 flex-col gap-1.5 {{ $align }}">
                            <x-crest :user-id="$duel[$side . '_user']" :bot="$duel[$side . '_bot']" :size="56" class="drop-shadow-lg sm:my-2 sm:scale-125 {{ $side === 'home' ? 'sm:origin-right' : 'sm:origin-left' }}" />
                            <span class="line-clamp-2 w-full break-words font-display text-sm font-bold leading-tight sm:text-2xl {{ $duel[$side . '_bot'] ? 'italic' : '' }}">{{ $duel[$side] }}</span>
                            @if ($duel[$side . '_note'] !== '')
                                <span class="text-[11px] font-semibold opacity-80">{{ $duel[$side . '_note'] }} {{ __('place') }}</span>
                            @endif
                        </div>
                    @endforeach
                </div>
            </button>
        @endif
        @if ($pennantMatch)
            @include('partials.pennant-duel', ['match' => $pennantMatch, 'compact' => (bool) $duel])
        @endif
        </div>
        @endif

        {{-- Liga gracza (gość: czołówka Ekstraklasy) obok ciekawostek sezonu albo skrótu zasad przed pierwszą kolejką --}}
        <div class="grid gap-6 lg:grid-cols-2">
            @if ($league = $this->myLeague)
                @php
                    $nextMatchday = $this->matchday && $this->matchday->status !== MatchdayStatus::Played ? $this->matchday : null;
                    $formTones = ['W' => 'bg-green-600', 'D' => 'bg-zinc-400 dark:bg-zinc-500', 'L' => 'bg-red-600'];
                @endphp
                <section data-share-target class="flex flex-col overflow-hidden rounded-2xl border border-ui-line bg-ui-surface">
                    {{-- Nagłówek w barwach rozgrywek --}}
                    <div class="comp-banner flex items-center justify-between gap-3 !rounded-none !border-x-0 !border-t-0 px-5 py-4 !shadow-none" style="{{ \App\Support\CompetitionColors::style($league['key']) }}">
                        <div class="relative min-w-0">
                            <p class="text-[11px] font-bold uppercase tracking-widest opacity-80">
                                {{ $league['mine'] ? __('Your league') : __('The top of Ekstraklasa') }} &middot;
                                {{ $league['round'] > 0 ? trans_choice('After :count matchday|After :count matchdays', $league['round'], ['count' => $league['round']]) : __('Before the start') }}
                            </p>
                            <h2 class="truncate font-display text-xl font-bold">{{ $league['name'] }}</h2>
                        </div>
                        <div class="relative flex items-center gap-3">
                            @if ($league['mine'])
                                <div class="text-right">
                                    <div class="font-display text-3xl font-bold leading-none tabular-nums">{{ $league['mine']['place'] }}.</div>
                                    <div class="text-[11px] font-semibold uppercase tracking-wide opacity-80">{{ __('place') }}</div>
                                </div>
                            @endif
                            <x-share-image :title="$league['name']" />
                        </div>
                    </div>

                    {{-- Nagłówki kolumn: forma tylko od pierwszej kolejki z wynikiem i na szerszym ekranie --}}
                    <div class="mx-3 flex items-center gap-2 pb-1 pe-2.5 ps-4 pt-3 text-[11px] font-bold uppercase tracking-wider text-ui-muted">
                        <span class="w-7 shrink-0 text-center">#</span>
                        <span class="w-6 shrink-0"></span>
                        <span class="flex-1">{{ __('Team') }}</span>
                        @if ($league['round'] > 0)
                            <span class="hidden w-[7.5rem] sm:block">{{ __('Form') }}</span>
                        @endif
                        <span class="w-12 text-right">{{ __('Goals') }}</span>
                        <span class="ms-1 w-11 text-center">{{ __('Pts') }}</span>
                    </div>
                    {{-- Wiersze jak w rankingach obok (09.12.2026): ta sama wysokość i stałe odstępy, punkty w kafelku --}}
                    <ol class="flex flex-1 flex-col gap-1 px-3 pb-3">
                        @foreach ($league['rows'] as $row)
                            <li wire:key="league-row-{{ $row['place'] }}" @class([
                                'relative flex min-h-12 items-center gap-2 rounded-xl py-2 pe-2.5 ps-4 text-sm',
                                'bg-club/10 ring-1 ring-inset ring-club' => $row['me'],
                                'odd:bg-ui-raised/40' => !$row['me'],
                            ])>
                                {{-- Strefa awansu albo spadku --}}
                                @if ($row['zone'])
                                    <span class="absolute inset-y-2 start-1 w-[3px] rounded-full {{ $row['zone'] === 'up' ? 'bg-green-500' : 'bg-red-500' }}" title="{{ $row['zone'] === 'up' ? __('Promotion') : __('Relegation') }}"></span>
                                @endif
                                <span @class([
                                    'grid size-7 shrink-0 place-items-center rounded-full text-xs font-bold tabular-nums',
                                    'bg-amber-400 text-amber-950' => $row['place'] === 1,
                                    'bg-ui-raised' => $row['place'] !== 1,
                                ])>{{ $row['place'] }}</span>
                                {{-- Zmiana miejsca po ostatniej kolejce --}}
                                <span class="w-6 shrink-0 text-center text-[10px] font-bold tabular-nums">
                                    @if ($row['move'] > 0)
                                        <span class="text-green-700 dark:text-green-400" data-reveal="up" style="--i: {{ $loop->index }}" title="{{ __('Up :count places', ['count' => $row['move']]) }}">&#9650;{{ $row['move'] }}</span>
                                    @elseif ($row['move'] < 0)
                                        <span class="text-red-700 dark:text-red-400" data-reveal="down" style="--i: {{ $loop->index }}" title="{{ __('Down :count places', ['count' => -$row['move']]) }}">&#9660;{{ -$row['move'] }}</span>
                                    @else
                                        <span class="text-ui-muted">&middot;</span>
                                    @endif
                                </span>
                                <x-crest :team="$row['team']" :size="18" />
                                <span @class(['min-w-0 flex-1 truncate font-semibold', 'italic' => $row['bot']])><x-supporter-name :user-id="$row['team']?->user_id">{{ $row['name'] }}</x-supporter-name></span>
                                @if ($row['team'])
                                    <x-champion-trophies :team="$row['team']" />
                                @endif
                                @if ($league['round'] > 0)
                                    {{-- Telefon: forma jako małe kwadraciki bez liter, szerszy ekran: z literami --}}
                                    <span class="flex shrink-0 gap-0.5 sm:hidden" aria-hidden="true">
                                        @foreach ($row['form'] as $result)
                                            <span class="size-2.5 rounded-[3px] {{ $formTones[$result] }}"></span>
                                        @endforeach
                                    </span>
                                    <span class="hidden w-[7.5rem] shrink-0 gap-0.5 sm:flex">
                                        @foreach ($row['form'] as $result)
                                            <span class="grid size-5 place-items-center rounded text-[10px] font-bold text-white {{ $formTones[$result] }}">{{ __($result) }}</span>
                                        @endforeach
                                    </span>
                                @endif
                                <span class="w-12 shrink-0 text-right text-xs tabular-nums text-ui-muted">{{ $row['goals'] }}</span>
                                <span @class(['ms-1 min-w-11 shrink-0 rounded-lg px-2 py-1 text-center font-display text-base font-bold tabular-nums',
                                    'bg-club text-club-ink' => $row['me'], 'bg-club/10 text-club' => !$row['me']])>{{ $row['points'] }}</span>
                            </li>
                        @endforeach
                    </ol>

                    {{-- Najbliższa kolejka (typowanie dla zalogowanych) i rywal gracza --}}
                    @if ($nextMatchday)
                        <div class="mx-4 mb-3 flex flex-wrap items-center justify-between gap-x-4 gap-y-1 rounded-xl bg-ui-raised/60 px-3 py-2 text-xs text-ui-muted">
                            <a href="{{ auth()->check() ? route('tips', ['matchday_slug' => 'kolejka-' . $nextMatchday->number]) : route('login') }}" wire:navigate class="inline-flex items-center gap-1 font-semibold text-club hover:underline">
                                <x-ui.icon name="clock" variant="micro" class="size-3.5" />
                                {{ __('Matchday :number', ['number' => $nextMatchday->number]) }}:
                                {{ $nextMatchday->is_home ? config('club.short_name') : $nextMatchday->opponent }} &ndash; {{ $nextMatchday->is_home ? $nextMatchday->opponent : config('club.short_name') }}@if ($nextMatchday->kickoff_at), {{ $nextMatchday->kickoff_at->format('d.m H:i') }}@endif
                            </a>
                            @if ($league['rival'])
                                <span>{{ __('Rival') }}:
                                    @if ($league['rival']['url'])
                                        <a href="{{ $league['rival']['url'] }}" wire:navigate @class(['font-semibold text-ui-ink hover:text-club hover:underline', 'italic' => $league['rival']['bot']])>{{ $league['rival']['name'] }}</a>
                                    @else
                                        <span class="font-semibold text-ui-ink">{{ $league['rival']['name'] }}</span>
                                    @endif
                                </span>
                            @endif
                        </div>
                    @endif

                    <div class="mt-auto flex items-center justify-between gap-3 border-t border-ui-line px-5 py-3">
                        <span class="flex flex-wrap items-center gap-3 text-xs text-ui-muted">
                            <x-table-criteria-button />
                            @if (collect($league['rows'])->contains('zone', 'up'))
                                <span class="inline-flex items-center gap-1"><span class="h-[3px] w-3 rounded-full bg-green-500"></span>{{ __('Promotion') }}</span>
                            @endif
                            @if (collect($league['rows'])->contains('zone', 'down'))
                                <span class="inline-flex items-center gap-1"><span class="h-[3px] w-3 rounded-full bg-red-500"></span>{{ __('Relegation') }}</span>
                            @endif
                        </span>
                        <a href="{{ $league['url'] }}" wire:navigate class="inline-flex items-center gap-1 text-sm font-semibold text-club hover:underline">
                            {{ __('Full table') }} <x-ui.icon name="arrow-right" variant="micro" />
                        </a>
                    </div>
                </section>
            @endif

            @if ($stats = $this->seasonStats)
                {{-- Ciekawostki sezonu: celność typów i najskuteczniejsi --}}
                <section data-share-target class="flex flex-col overflow-hidden rounded-2xl border border-ui-line bg-ui-surface">
                    {{-- Nagłówek jak w karcie ligi obok, w barwach tych samych rozgrywek (09.12.2026) --}}
                    <div class="comp-banner flex items-center justify-between gap-3 !rounded-none !border-x-0 !border-t-0 px-5 py-4 !shadow-none" style="{{ \App\Support\CompetitionColors::style($this->myLeague['key'] ?? 'league_1') }}">
                        <div class="relative min-w-0">
                            <p class="text-[11px] font-bold uppercase tracking-widest opacity-80">{{ trans_choice('After :count matchday|After :count matchdays', $stats['matchdays'], ['count' => $stats['matchdays']]) }}</p>
                            <h2 class="truncate font-display text-xl font-bold">{{ __('Season facts') }}</h2>
                        </div>
                        <div class="relative">
                            <x-share-image :title="__('Season facts')" />
                        </div>
                    </div>
                    {{-- Rankingi zmieniają się co 8 s z przenikaniem (bez przeładowania). Stan zakładek i paneli ustawia tylko Alpine (statyczna klasa zostałaby na stałe). Zakładki u góry, pasek odlicza czas do następnego;
                         najechanie wstrzymuje. Wszystkie rankingi leżą w jednej komórce siatki (minmax(0,1fr)), więc wysokość nie skacze, a długie teksty się nie rozpychają. --}}
                    @php
                        $boards = $this->boards;
                        $boardIcons = ['exact' => 'check-badge', 'outcome' => 'trophy', 'streak' => 'fire', 'players' => 'sparkles', 'clean' => 'shield-check', 'questions' => 'question-mark-circle'];
                    @endphp
                    <div class="p-3" x-data="{
                            i: 0, n: {{ count($boards) }}, p: 0, timer: null,
                            go() { clearTimeout(this.timer); this.p = 0; if (this.n < 2) return; requestAnimationFrame(() => requestAnimationFrame(() => this.p = 100)); this.timer = setTimeout(() => { if (!document.hidden) this.i = (this.i + 1) % this.n; this.go() }, 8000) },
                            pick(b) { this.i = b; this.go() },
                            hold() { clearTimeout(this.timer); this.p = 0 },
                        }" x-init="go()" x-on:mouseenter="hold()" x-on:mouseleave="go()" x-on:focusin="hold()"
                        x-on:livewire:navigating.window="clearTimeout(timer)">
                        @if (count($boards) > 1)
                            {{-- Równe przyciski w dwóch rzędach --}}
                            <div class="grid gap-1.5 pb-3" style="grid-template-columns: repeat({{ (int) ceil(count($boards) / 2) }}, minmax(0, 1fr))" role="tablist" data-share-hide>
                                @foreach ($boards as $b => $board)
                                    <button type="button" role="tab" x-on:click="pick({{ $b }})" x-bind:aria-selected="i === {{ $b }}"
                                        x-bind:class="i === {{ $b }} ? 'border-club bg-club/15 text-ui-ink' : 'border-ui-line bg-transparent text-ui-muted hover:border-club/60 hover:text-ui-ink'"
                                        class="flex min-h-9 min-w-0 flex-col items-center justify-center gap-0.5 rounded-xl border px-1.5 py-1.5 text-center text-[11px] font-semibold leading-tight transition-colors duration-300 sm:flex-row sm:gap-1.5 sm:px-2 sm:text-xs">
                                        {{-- Na telefonie ikona nad tekstem: długie słowa („rozstrzygnięcia”) mieszczą się w przycisku, a w razie czego dzielą z łącznikiem --}}
                                        <x-ui.icon :name="$boardIcons[$board['key']] ?? 'trophy'" variant="micro" class="size-3.5 shrink-0 text-club" /><span class="min-w-0 max-w-full hyphens-auto [overflow-wrap:anywhere]">{{ $board['title'] }}</span>
                                    </button>
                                @endforeach
                            </div>
                        @endif
                        <div class="grid grid-cols-[minmax(0,1fr)]">
                            @foreach ($boards as $b => $board)
                                <div wire:key="board-{{ $board['key'] }}" role="tabpanel" x-bind:class="i === {{ $b }} ? 'translate-y-0' : 'pointer-events-none translate-y-1'" x-bind:aria-hidden="i !== {{ $b }}"
                                    x-bind:style="{ opacity: i === {{ $b }} ? 1 : 0 }" @if ($b > 0) style="opacity: 0" @endif
                                    class="[grid-area:1/1] transition duration-700 ease-out motion-reduce:transition-none">
                                    <h3 class="flex items-center gap-2 px-1 font-display text-lg font-bold leading-tight text-ui-ink">
                                        <x-ui.icon :name="$boardIcons[$board['key']] ?? 'trophy'" class="size-5 shrink-0 text-club" />{{ $board['title'] }}
                                    </h3>
                                    <p class="px-1 pb-2 pt-0.5 text-xs leading-snug text-ui-muted">{{ $board['hint'] }}</p>
                                    <ol class="space-y-1">
                                        @foreach ($board['rows'] as $row)
                                            <li class="flex items-center gap-3 rounded-xl px-2.5 py-2 text-sm odd:bg-ui-raised/40">
                                                <span @class([
                                                    'grid size-7 shrink-0 place-items-center rounded-full text-xs font-bold',
                                                    'bg-amber-400 text-amber-950' => $loop->index === 0,
                                                    'bg-zinc-300 text-zinc-800' => $loop->index === 1,
                                                    'bg-orange-300 text-orange-950' => $loop->index === 2,
                                                    'bg-ui-raised text-ui-muted' => $loop->index > 2,
                                                ])>{{ $loop->iteration }}</span>
                                                <x-crest :user-id="$row['user_id'] ?? null" :size="20" />
                                                <span class="min-w-0 flex-1">
                                                    <span class="block truncate font-semibold">{{ $row['team'] }}</span>
                                                    @if ($row['note'] !== '')
                                                        <span class="block truncate text-[11px] tabular-nums text-ui-muted">{{ $row['note'] }}</span>
                                                    @endif
                                                </span>
                                                <span @class(['shrink-0 rounded-lg px-2.5 py-1 text-center font-display text-base font-bold tabular-nums min-w-14',
                                                    'bg-club text-club-ink' => $loop->index === 0, 'bg-club/10 text-club' => $loop->index > 0])>{{ $row['value'] }}</span>
                                            </li>
                                        @endforeach
                                    </ol>
                                </div>
                            @endforeach
                        </div>
                        @if (count($boards) > 1)
                            {{-- Odliczanie do następnego rankingu --}}
                            <div class="mx-1 mt-3 h-0.5 overflow-hidden rounded-full bg-ui-line" data-share-hide aria-hidden="true">
                                <div class="h-full origin-left rounded-full bg-club motion-reduce:hidden" x-bind:style="`transform: scaleX(${p / 100}); transition: ${p ? 'transform 8s linear' : 'none'}`" style="transform: scaleX(0)"></div>
                            </div>
                        @endif
                    </div>
                    {{-- Ciekawostki (celność typów w sezonie) pod rankingami --}}
                    <div class="grid grid-cols-3 mt-auto divide-x divide-ui-line border-t border-ui-line text-center">
                        @foreach ([[$stats['outcome'] . '%', __('right outcomes')], [$stats['exact'] . '%', __('exact scores')], [$stats['exact_count'], trans_choice('exact hit|exact hits', (int) $stats['exact_count'])]] as [$value, $label])
                            <div class="px-2 py-4">
                                <div class="font-display text-2xl font-bold tabular-nums text-club">{{ $value }}</div>
                                <div class="text-[11px] font-semibold uppercase leading-tight tracking-wide text-ui-muted">{{ $label }}</div>
                            </div>
                        @endforeach
                    </div>
                </section>
            @else
                {{-- Przed pierwszą rozegraną kolejką: jak grać w trzech krokach --}}
                <section class="rounded-2xl border border-ui-line bg-ui-surface p-5">
                    <p class="text-[11px] font-bold uppercase tracking-widest text-club">{{ \App\Support\ClubText::game() }}</p>
                    <h2 class="font-display text-lg font-semibold">{{ __('How to play') }}</h2>
                    <ol class="mt-4 space-y-4">
                        @foreach ([
                            ['pencil-square', __('Tip the score'), __('Before kickoff tip the score of the Lech match. One tip counts in every competition you play.')],
                            ['user-group', __('Pick Lech players'), __('Field Lech players for each competition: goals and assists add attack, clean sheets stop the rival.')],
                            ['trophy', __('Win trophies'), __('Climb the leagues, go deep in the cups and collect Hall of Fame points season after season.')],
                        ] as [$icon, $title, $text])
                            <li class="flex gap-3">
                                <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-club/10 text-club"><x-ui.icon :name="$icon" class="size-5" /></span>
                                <span>
                                    <span class="block font-semibold">{{ $loop->iteration }}. {{ $title }}</span>
                                    <span class="block text-sm text-ui-muted">{{ $text }}</span>
                                </span>
                            </li>
                        @endforeach
                    </ol>
                    <a href="{{ route('howto') }}" wire:navigate class="mt-4 inline-flex items-center gap-1 text-sm font-semibold text-club hover:underline">{{ __('Guide for beginners') }} <x-ui.icon name="arrow-right" variant="micro" /></a>
                </section>
            @endif
        </div>

        {{-- Kawka (18.11.2026): dobrowolne wsparcie projektu, pod tabelą ligi i ciekawostkami --}}
        <x-coffee-button variant="banner" />

        {{-- Zaproszenie dla gości (15.12.2026): kroki, liczby z gry, najbliższy mecz i przycisk zapisu --}}
        @guest
            @include('partials.guest-join', ['matchday' => $this->matchday])
        @endguest

        {{--
            O grze dla gości (SEO, 09.12.2026): stały tekst z opisem typera dla wyszukiwarek i nowych osób,
            z linkami do poradnika, regulaminu i FAQ. Zalogowani gracze go nie widzą.
        --}}
        @guest
            <section class="rounded-2xl border border-ui-line bg-ui-surface p-5 sm:p-6">
                <h2 class="font-display text-xl font-semibold">{{ __('What is :name?', ['name' => \App\Support\Seo::brand()]) }}</h2>
                <div class="mt-3 grid gap-4 text-sm leading-relaxed text-ui-muted md:grid-cols-3">
                    <p>{{ __('A free match predictor for Lech Poznań fans. Before every Lech match in Ekstraklasa, the Polish Cup and European cups you tip the score, and that one tip counts in all your competitions.') }}</p>
                    <p>{{ __('Your team plays in a league with promotion and relegation, in the Polish Cup and in European cups against other fans. You also pick Lech players: their goals, assists and clean sheets add bonus points.') }}</p>
                    <p>{{ __('Season after season you collect trophies and Hall of Fame points, compare statistics with your rivals and share the results with friends. A matchday takes just a few minutes.') }}</p>
                </div>
                <div class="mt-4 flex flex-wrap gap-x-5 gap-y-2 text-sm font-semibold">
                    <a href="{{ route('howto') }}" wire:navigate class="text-club hover:underline">{{ __('How to play') }}</a>
                    <a href="{{ route('rules') }}" wire:navigate class="text-club hover:underline">{{ __('Rules') }}</a>
                    <a href="{{ route('faq') }}" wire:navigate class="text-club hover:underline">{{ __('FAQ') }}</a>
                    @if (\App\Support\Modules::enabled(\App\Support\Modules::HALL_OF_FAME))
                        <a href="{{ route('hall-of-fame') }}" wire:navigate class="text-club hover:underline">{{ __('Hall of Fame') }}</a>
                    @endif
                </div>
            </section>
        @endguest
    @else
        @include('partials.season-countdown')
        {{-- Bez aktywnego sezonu: duży baner zapraszający do gry (z zapowiedzią sezonu w przygotowaniu) --}}
        <section class="lech-banner relative overflow-hidden rounded-2xl px-6 py-10 sm:px-10 sm:py-12">
            <div class="pointer-events-none absolute -right-16 -top-16 size-80 rounded-full bg-lech-500/20 blur-3xl"></div>
            <div class="pointer-events-none absolute -bottom-24 left-1/3 size-72 rounded-full bg-sky-400/10 blur-3xl"></div>
            <x-app-logo-icon class="pointer-events-none absolute -right-6 bottom-0 hidden size-72 text-white opacity-[0.07] md:block" />
            <div class="relative max-w-2xl space-y-5">
                @if ($this->upcoming)
                    <span class="inline-flex items-center gap-2 rounded-full bg-white/15 px-3 py-1 text-xs font-bold uppercase tracking-widest text-lech-100">
                        <span class="size-2 animate-pulse rounded-full bg-green-400"></span>
                        {{ $this->upcoming->title }} · {{ __('Coming soon') }}
                    </span>
                @else
                    <p class="text-sm font-semibold uppercase tracking-wider text-lech-200">{{ \App\Support\ClubText::game() }}</p>
                @endif
                <h1 class="font-display text-3xl font-bold leading-tight tracking-tight sm:text-4xl">{{ __('Tip Lech. Pick your squad. Win trophies.') }}</h1>
                <p class="text-[15px] text-lech-100 sm:text-base">{{ __('One tip per Lech match decides your games in a league, the Polish Cup, European cups and Liga Legend. Pick Lech players, collect experience and climb from Liga podwórkowa to Ekstraklasa.') }}</p>
                <div class="flex flex-wrap gap-3 pt-2">
                    @guest
                        <a href="{{ route('register') }}" class="rounded-full bg-white px-6 py-3 text-sm font-semibold uppercase tracking-wide text-lech-900 shadow-lg transition hover:-translate-y-0.5 hover:shadow-xl">{{ __('Join the game') }}</a>
                    @else
                        <a href="{{ route('tips') }}" wire:navigate class="rounded-full bg-white px-6 py-3 text-sm font-semibold uppercase tracking-wide text-lech-900 shadow-lg transition hover:-translate-y-0.5 hover:shadow-xl">{{ __('My LechTYPER') }}</a>
                    @endguest
                    <a href="{{ route('rules') }}" wire:navigate class="rounded-full border border-white/30 px-6 py-3 text-sm font-bold text-white transition hover:bg-white/10">{{ __('Rules of the game') }}</a>
                    <a href="{{ route('history') }}" wire:navigate class="rounded-full border border-white/30 px-6 py-3 text-sm font-bold text-white transition hover:bg-white/10">{{ __('History and records') }}</a>
                </div>
            </div>
        </section>
    @endif

    @unless ($this->season)
        {{-- Jak to działa: trzy kroki --}}
        <section class="grid gap-4 md:grid-cols-3">
            @foreach ([
                ['pencil-square', __('Tip the score'), __('Before kickoff tip the score of the Lech match. One tip counts in every competition you play.')],
                ['user-group', __('Pick Lech players'), __('Field Lech players for each competition: goals and assists add attack, clean sheets stop the rival.')],
                ['trophy', __('Win trophies'), __('Climb the leagues, go deep in the cups and collect Hall of Fame points season after season.')],
            ] as $index => [$icon, $title, $text])
                <div class="relative overflow-hidden rounded-2xl border border-ui-line bg-ui-surface p-5">
                    <span class="pointer-events-none absolute -right-2 -top-6 select-none font-display text-7xl font-bold text-lech-700/5 dark:text-white/5">{{ $index + 1 }}</span>
                    <x-ui.icon :name="$icon" class="size-7 text-club" />
                    <h3 class="mt-3 font-display text-base font-semibold">{{ $title }}</h3>
                    <p class="mt-1 text-sm text-ui-muted">{{ $text }}</p>
                </div>
            @endforeach
        </section>
    @endunless

    {{-- Ostatni mistrzowie w barwach rozgrywek --}}
    @if ($this->champions['rows'] !== [])
        @php
            $trophyIcons = \App\Support\HallOfFame::iconUrls();
        @endphp
        <section data-share-target class="ui-defer space-y-3">
            <div class="flex flex-wrap items-end justify-between gap-2">
                <div class="flex items-end gap-3">
                    <div>
                        <p class="text-xs font-bold uppercase tracking-wider text-club">{{ $this->champions['season']->title }}</p>
                        <h2 class="font-display text-xl font-semibold">{{ __('Latest champions') }}</h2>
                    </div>
                    <x-share-image :title="__('Latest champions').' '.$this->champions['season']->title" class="text-ui-muted" />
                </div>
                <a href="{{ route('history') }}" wire:navigate class="inline-flex items-center gap-1 text-sm font-semibold text-club hover:underline">
                    {{ __('Full history') }} <x-ui.icon name="arrow-right" variant="micro" />
                </a>
            </div>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
                @foreach ($this->champions['rows'] as $row)
                    @php
                        $ck = \App\Support\CompetitionHistory::colorKey($row['key']);
                    @endphp
                    <a href="{{ route('history', \App\Support\CompetitionHistory::slug($row['key'])) }}" wire:navigate
                        class="comp-banner group flex items-center gap-4 rounded-2xl px-4 py-4 transition hover:brightness-110" style="{{ \App\Support\CompetitionColors::style($ck) }}">
                        <span class="comp-badge relative z-10 grid size-12 shrink-0 place-items-center rounded-full">
                            @if (isset($trophyIcons[$row['key']]))
                                <img loading="lazy" decoding="async" src="{{ $trophyIcons[$row['key']] }}" alt="{{ __('Trophy') }}" title="{{ __('Trophy') }}" width="40" height="40" class="size-10 object-contain">
                            @else
                                <x-ui.icon name="trophy" class="size-7" />
                            @endif
                        </span>
                        <span class="relative z-10 min-w-0">
                            <span class="comp-accent block text-[11px] font-bold uppercase tracking-widest">{{ $row['label'] }}</span>
                            <span class="{{ $row['team']['bot'] ? 'italic' : '' }} flex min-w-0 items-center gap-1.5 font-display text-base font-semibold"><x-crest :user-id="$row['team']['user_id'] ?? null" :bot="$row['team']['bot']" :size="18" /><span class="truncate">{{ $row['team']['name'] }}</span></span>
                            <span class="block text-xs opacity-75">{{ $row['line'] }}</span>
                        </span>
                    </a>
                @endforeach
            </div>
        </section>
    @endif


    {{-- Newsy z panelu z ocenami kciukami: siatka 3 x 5 z paginacją --}}
    {{-- ui-defer (18.12.2026): przeglądarka rysuje te sekcje dopiero, gdy zbliżą się do ekranu --}}
    <div class="ui-defer">
        <livewire:pages::home.news />
    </div>

    {{-- Liczby serwisu: osobny komponent, żeby odświeżanie co minutę nie przeliczało całej strony głównej (szybkość, 02.12.2026) --}}
    <div class="ui-defer">
        <livewire:pages::home.site-numbers />
    </div>

    <x-table-criteria />
</div>
