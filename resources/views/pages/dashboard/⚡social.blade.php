<?php

use App\Models\Competition;
use App\Models\SocialPost;
use App\Models\SocialSchedule;
use App\Support\Facebook;
use App\Support\SocialAutoPost;
use App\Support\SocialSchedules;
use Illuminate\Support\Carbon;
use Livewire\WithFileUploads;
use App\Models\Season;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Strona gry na Facebooku (App\Support\Facebook, 02.12.2026): podłączenie strony, przełączniki automatycznych wpisów
 * („typowanie otwarte” i tabela po kolejce, App\Support\SocialAutoPost), podgląd najbliższych wpisów z przyciskiem
 * „Opublikuj teraz” i dziennik ostatnich wpisów. Dowolną grafikę z serwisu publikuje się z podglądu udostępniania.
 * Planowanie (App\Support\SocialSchedules): tabela rozgrywek rysowana w chwili publikacji albo grafika z pliku,
 * a także grafiki zaplanowane z podglądu udostępniania; lista czekających wpisów z „Opublikuj teraz” i „Anuluj”.
 */
new class extends Component {
    use WithFileUploads;

    /** Planowanie: tabela rozgrywek albo grafika z pliku. */
    public string $planSource = 'table';

    public ?int $planCompetition = null;

    public string $planAt = '';

    public string $planMessage = '';

    public $planImage = null;
    public bool $autoOpen = true;

    public bool $autoResults = true;

    /** Publikowanie wpisów z grafiką także na połączonym Instagramie (App\Support\Instagram). */
    public bool $instagram = true;

    /** Publikowanie wpisów także na Threads (App\Support\Threads, 15.12.2026). */
    public bool $threads = true;

    public function mount(): void
    {
        $account = Facebook::account();
        $this->autoOpen = $account?->auto_open ?? true;
        $this->autoResults = $account?->auto_results ?? true;
        $this->instagram = \App\Support\Instagram::account()?->enabled ?? true;
        $this->threads = \App\Support\Threads::account()?->enabled ?? true;
        $this->planAt = now()->addDay()->setTime(18, 0)->format('Y-m-d\TH:i');
        $first = SocialSchedules::tableCompetitions()->first();
        $this->planCompetition = $first?->id;
        $this->planMessage = $first ? SocialSchedules::tableMessage($first) : '';
    }

    #[Computed]
    public function tableCompetitions()
    {
        return SocialSchedules::tableCompetitions();
    }

    /** Czekające i nieudane zaplanowane wpisy. */
    #[Computed]
    public function schedules()
    {
        return SocialSchedule::with('competition')->whereIn('status', [SocialSchedule::PENDING, SocialSchedule::FAILED])
            ->orderBy('publish_at')->limit(50)->get();
    }

    public function updatedPlanCompetition(): void
    {
        if ($competition = Competition::find($this->planCompetition)) {
            $this->planMessage = SocialSchedules::tableMessage($competition);
        }
    }

    public function schedule(): void
    {
        $this->validate([
            'planSource' => ['required', 'in:table,image'],
            'planAt' => ['required', 'date', 'after:now'],
            'planMessage' => ['nullable', 'string', 'max:2000'],
            'planCompetition' => ['required_if:planSource,table', 'nullable', 'integer'],
            'planImage' => ['required_if:planSource,image', 'nullable', 'image', 'max:8192'],
        ], [], ['planAt' => __('Date and time'), 'planImage' => __('Graphic'), 'planCompetition' => __('Competition')]);

        $at = Carbon::parse($this->planAt, config('app.timezone'));

        if ($this->planSource === 'table') {
            $competition = $this->tableCompetitions->firstWhere('id', $this->planCompetition);
            abort_unless($competition, 404);
            SocialSchedules::table($competition, $this->planMessage, $at, auth()->id());
        } else {
            // Facebook przyjmuje PNG i JPG, plik idzie bez zmian.
            SocialSchedules::image((string) file_get_contents($this->planImage->getRealPath()), $this->planMessage, $at, auth()->id());
            $this->planImage = null;
        }

        unset($this->schedules, $this->calendar);
        $this->dispatch('ui-toast', variant: 'success', text: __('Scheduled on Facebook for :date.', ['date' => $at->format('d.m.Y H:i')]));
    }

    public function publishSchedule(int $id): void
    {
        $schedule = SocialSchedule::whereIn('status', [SocialSchedule::PENDING, SocialSchedule::FAILED])->findOrFail($id);
        $schedule = SocialSchedules::publish($schedule, auth()->id());
        unset($this->schedules, $this->posts, $this->calendar);

        $schedule->status === SocialSchedule::PUBLISHED
            ? $this->dispatch('ui-toast', variant: 'success', text: __('Published on Facebook.'))
            : $this->dispatch('ui-toast', variant: 'danger', text: __('Facebook error: :message', ['message' => $schedule->error]));
    }

    /** Grafika z galerii trafiła do zaplanowanych: lista od nowa. */
    #[On('social-scheduled')]
    public function refreshSchedules(): void
    {
        unset($this->schedules, $this->calendar);
    }

    public function cancelSchedule(int $id): void
    {
        SocialSchedules::cancel(SocialSchedule::where('status', SocialSchedule::PENDING)->findOrFail($id));
        unset($this->schedules, $this->calendar);
        $this->dispatch('ui-toast', text: __('Scheduled post cancelled.'));
    }

    /** Kalendarz publikacji: przesunięcie w tygodniach od bieżącego i edytowany zaplanowany wpis. */
    public int $week = 0;

    public ?int $editId = null;

    public string $editAt = '';

    public string $editMessage = '';

    public function shiftWeek(int $by): void
    {
        $this->week = $by === 0 ? 0 : $this->week + $by;
        unset($this->calendar);
    }

    /**
     * Tydzień od poniedziałku: zaplanowane (czekające i nieudane) i opublikowane wpisy, po godzinie.
     *
     * @return array{from: Carbon, days: list<array{date: Carbon, items: list<array<string, mixed>>}>}
     */
    #[Computed]
    public function calendar(): array
    {
        $from = now()->startOfWeek()->addWeeks($this->week);
        $to = $from->copy()->endOfWeek();

        $schedules = SocialSchedule::with('competition')->whereIn('status', [SocialSchedule::PENDING, SocialSchedule::FAILED])
            ->whereBetween('publish_at', [$from, $to])->get()
            ->map(fn (SocialSchedule $s) => [
                'key' => 's'.$s->id,
                'id' => $s->id,
                'at' => $s->publish_at,
                'kind' => 'schedule',
                'status' => $s->status,
                'label' => match ($s->source) {
                    SocialSchedule::TABLE => __('Table').': '.($s->competition?->name ?: $s->competition?->type->label()),
                    SocialSchedule::RECAP => \App\Support\SocialRecap::items()[$s->recap] ?? __('Graphic'),
                    default => __('Graphic'),
                },
                'message' => $s->message,
                'thumb' => $s->image_path ? route('dashboard.facebook.schedule-image', $s) : null,
                'url' => null,
            ]);

        $posts = SocialPost::whereBetween('created_at', [$from, $to])->get()
            ->map(fn (SocialPost $p) => [
                'key' => 'p'.$p->id,
                'id' => $p->id,
                'at' => $p->created_at,
                'kind' => $p->provider,
                'status' => $p->status,
                'label' => ['instagram' => 'Instagram', 'threads' => 'Threads'][$p->provider] ?? 'Facebook',
                'message' => $p->message,
                'thumb' => null,
                'url' => $p->status === SocialPost::PUBLISHED && $p->external_id ? $p->url() : null,
            ]);

        $items = $schedules->concat($posts)->sortBy(fn ($i) => $i['at']->timestamp)->values();
        $days = [];
        for ($d = 0; $d < 7; $d++) {
            $date = $from->copy()->addDays($d);
            $days[] = ['date' => $date, 'items' => $items->filter(fn ($i) => $i['at']->isSameDay($date))->values()->all()];
        }

        return ['from' => $from, 'days' => $days];
    }

    public function editSchedule(int $id): void
    {
        $schedule = SocialSchedule::where('status', SocialSchedule::PENDING)->findOrFail($id);
        $this->editId = $schedule->id;
        $this->editAt = $schedule->publish_at->format('Y-m-d\TH:i');
        $this->editMessage = $schedule->message;
    }

    public function saveSchedule(): void
    {
        $this->validate([
            'editAt' => ['required', 'date', 'after:now'],
            'editMessage' => ['nullable', 'string', 'max:2000'],
        ], [], ['editAt' => __('Date and time')]);

        $schedule = SocialSchedule::where('status', SocialSchedule::PENDING)->findOrFail($this->editId);
        $schedule->update(['publish_at' => Carbon::parse($this->editAt, config('app.timezone')), 'message' => trim($this->editMessage)]);

        $this->editId = null;
        unset($this->calendar, $this->schedules);
        $this->dispatch('ui-toast', variant: 'success', text: __('Scheduled post updated.'));
    }

    public function render(): View
    {
        return $this->view()->title(__('Social media'));
    }

    /** Strony do wyboru po zalogowaniu (gdy admin zarządza kilkoma). */
    #[Computed]
    public function pendingPages(): array
    {
        return array_map(fn ($p) => ['id' => $p['id'], 'name' => $p['name']], session('facebook.pages', []));
    }

    #[Computed]
    public function posts()
    {
        return SocialPost::with('matchday:id,number,opponent')->latest('id')->limit(20)->get();
    }

    #[Computed]
    public function season(): ?Season
    {
        return Season::current();
    }

    public function choosePage(string $id): void
    {
        $page = collect(session('facebook.pages', []))->firstWhere('id', $id);
        abort_unless($page, 404);

        Facebook::connect($page, auth()->id());
        session()->forget('facebook.pages');
        unset($this->pendingPages);
        $this->dispatch('ui-toast', variant: 'success', text: __('Facebook page :name connected.', ['name' => $page['name']]));
    }

    /** Rezygnacja z wyboru strony po ponownym logowaniu: zostaje dotychczasowa. */
    public function cancelPages(): void
    {
        session()->forget('facebook.pages');
        unset($this->pendingPages);
    }

    public function disconnect(): void
    {
        Facebook::disconnect();
        $this->dispatch('ui-toast', text: __('Facebook page disconnected.'));
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['autoOpen', 'autoResults'], true) && ($account = Facebook::account())) {
            $account->forceFill(['auto_open' => $this->autoOpen, 'auto_results' => $this->autoResults])->save();
            $this->dispatch('ui-toast', variant: 'success', text: __('Settings saved.'));
        }
        if ($property === 'instagram' && ($ig = \App\Support\Instagram::account())) {
            $ig->forceFill(['enabled' => $this->instagram])->save();
            $this->dispatch('ui-toast', variant: 'success', text: __('Settings saved.'));
        }
        if ($property === 'threads' && ($th = \App\Support\Threads::account())) {
            $th->forceFill(['enabled' => $this->threads])->save();
            $this->dispatch('ui-toast', variant: 'success', text: __('Settings saved.'));
        }
    }

    public function disconnectThreads(): void
    {
        \App\Support\Threads::disconnect();
        $this->dispatch('ui-toast', text: __('Threads disconnected.'));
    }

    /** Ponowne sprawdzenie Instagrama połączonego ze stroną (po połączeniu kont na Facebooku). */
    public function findInstagram(): void
    {
        $page = Facebook::account();
        abort_unless($page, 404);

        $ig = \App\Support\Instagram::linkFromPage($page);
        $ig
            ? $this->dispatch('ui-toast', variant: 'success', text: __('Instagram :name connected.', ['name' => $ig->name]))
            : $this->dispatch('ui-toast', variant: 'warning', text: __('No Instagram account linked to the page. Link it on Facebook and click Reconnect.'));
    }

    /** Ręczne „Opublikuj teraz” wpisu automatycznego (także ponowienie nieudanego). */
    /** Seria po kolejce (App\Support\SocialRecap): kolejność i włączone wpisy. */
    #[Computed]
    public function recap(): array
    {
        return \App\Support\SocialRecap::settings();
    }

    public function moveRecap(string $key, int $by): void
    {
        $account = Facebook::account();
        abort_unless($account, 404);
        $items = $this->recap;
        $keys = array_column($items, 'key');
        $from = array_search($key, $keys, true);
        $to = $from === false ? false : $from + $by;
        if ($from === false || $to < 0 || $to >= count($keys)) {
            return;
        }
        [$keys[$from], $keys[$to]] = [$keys[$to], $keys[$from]];
        $off = array_column(array_filter($items, fn ($i) => ! $i['on']), 'key');
        \App\Support\SocialRecap::save($account, $keys, $off);
        unset($this->recap);
    }

    public function toggleRecap(string $key): void
    {
        $account = Facebook::account();
        abort_unless($account, 404);
        $items = $this->recap;
        $off = array_column(array_filter($items, fn ($i) => ! $i['on']), 'key');
        $off = in_array($key, $off, true) ? array_values(array_diff($off, [$key])) : [...$off, $key];
        \App\Support\SocialRecap::save($account, array_column($items, 'key'), $off);
        unset($this->recap);
    }

    /**
     * Kolejka publikacji (06.12.2026): przeciągnięta seria po kolejce w nowej kolejności.
     *
     * @param  list<string>  $keys
     */
    /** Grafika z galerii do zestawu publikowanego ręcznie na X (po kolejce albo promocja). */
    public function addToX(string $set, string $source, string $title): void
    {
        abort_unless(in_array($set, \App\Support\XQueue::SETS, true) && $source !== '' && $title !== '', 422);
        \App\Support\XQueue::add($set, $source, $title);
        $this->dispatch('ui-toast', variant: 'success', text: $set === \App\Support\XQueue::PROMO ? __('Added to the promotion set on X.') : __('Added to the after-matchday set on X.'));
    }

    public function reorderRecap(array $keys): void
    {
        $account = Facebook::account();
        abort_unless($account, 404);
        $items = $this->recap;
        $known = array_column($items, 'key');
        $keys = array_values(array_unique(array_merge(array_intersect(array_map('strval', $keys), $known), $known)));
        $off = array_column(array_filter($items, fn ($i) => ! $i['on']), 'key');
        \App\Support\SocialRecap::save($account, $keys, $off);
        unset($this->recap);
    }

    /** Facebook albo Instagram przy jednym wpisie serii po kolejce. */
    public function toggleRecapNetwork(string $key, string $network): void
    {
        $account = Facebook::account();
        abort_unless($account && in_array($network, \App\Support\SocialRecap::networks(), true), 404);
        $items = $this->recap;
        $networks = array_column($items, 'networks', 'key');
        abort_unless(isset($networks[$key]), 404);
        $networks[$key] = in_array($network, $networks[$key], true)
            ? array_values(array_diff($networks[$key], [$network]))
            : [...$networks[$key], $network];
        $off = array_column(array_filter($items, fn ($i) => ! $i['on']), 'key');
        \App\Support\SocialRecap::save($account, array_column($items, 'key'), $off, $networks);
        unset($this->recap);
    }

    /**
     * Przeciągnięte zaplanowane wpisy: te same godziny (posortowane), nowa kolejność wpisów. Dzięki temu zmiana
     * kolejności nie przesuwa terminów publikacji, tylko zamienia, co o której wychodzi.
     *
     * @param  list<int|string>  $ids
     */
    public function reorderSchedules(array $ids): void
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $schedules = SocialSchedule::where('status', SocialSchedule::PENDING)->whereIn('id', $ids)->get()->keyBy('id');
        $times = $schedules->pluck('publish_at')->sort()->values();
        $i = 0;
        foreach ($ids as $id) {
            if ($schedule = $schedules->get($id)) {
                $schedule->forceFill(['publish_at' => $times[$i++]])->save();
            }
        }
        unset($this->schedules, $this->calendar);
    }

    /** Facebook albo Instagram przy jednym zaplanowanym wpisie. */
    public function toggleScheduleNetwork(int $id, string $network): void
    {
        abort_unless(in_array($network, \App\Support\SocialRecap::networks(), true), 404);
        $schedule = SocialSchedule::where('status', SocialSchedule::PENDING)->findOrFail($id);
        $networks = $schedule->networks ?? \App\Support\SocialRecap::networks();
        $networks = in_array($network, $networks, true) ? array_values(array_diff($networks, [$network])) : [...$networks, $network];
        $schedule->forceFill(['networks' => count($networks) === count(\App\Support\SocialRecap::networks()) ? null : array_values($networks)])->save();
        unset($this->schedules, $this->calendar);
    }

    /** Zaplanowanie serii od razu (bez czekania na harmonogram). */
    public function planRecap(): void
    {
        $matchday = $this->season ? SocialAutoPost::resultsCandidate($this->season) : null;
        abort_unless($matchday, 404);
        if (\App\Support\SocialRecap::planned($matchday)) {
            return;
        }
        $count = \App\Support\SocialRecap::plan($matchday);
        unset($this->schedules, $this->calendar);
        $this->dispatch('ui-toast', variant: 'success', text: trans_choice(':n post scheduled.|:n posts scheduled.', $count, ['n' => $count]));
    }

    public function publishNow(string $kind): void
    {
        $season = $this->season;
        $matchday = match ($kind) {
            SocialPost::OPEN => $season ? SocialAutoPost::openCandidate($season) : null,
            SocialPost::RESULTS => $season ? SocialAutoPost::resultsCandidate($season) : null,
            default => null,
        };
        abort_unless($matchday, 404);

        $post = $kind === SocialPost::OPEN ? SocialAutoPost::open($matchday, auth()->id()) : SocialAutoPost::results($matchday, auth()->id());
        unset($this->posts);

        $post->status === SocialPost::PUBLISHED
            ? $this->dispatch('ui-toast', variant: 'success', text: __('Published on Facebook.'))
            : $this->dispatch('ui-toast', variant: 'danger', text: __('Facebook error: :message', ['message' => $post->error]));
    }
}; ?>

@php
    $configured = \App\Support\Facebook::configured();
    $account = \App\Support\Facebook::account();
    $season = $this->season;
    // Sieci przy wpisie w kolejce i w serii: TH tylko, gdy Threads jest podłączony.
    $networkChips = ['facebook' => ['FB', 'Facebook'], 'instagram' => ['IG', 'Instagram']]
        + (\App\Support\Threads::account() ? ['threads' => ['TH', 'Threads']] : []);
    $upcoming = $season ? [
        \App\Models\SocialPost::OPEN => [__('Tipping open'), \App\Support\SocialAutoPost::openCandidate($season)],
        \App\Models\SocialPost::RESULTS => [__('Series after the matchday'), \App\Support\SocialAutoPost::resultsCandidate($season)],
    ] : [];
@endphp

<div class="flex h-full w-full flex-1 flex-col gap-6">
    <x-admin-graphics-tabs />
    <x-admin-hero :title="__('Graphics and posts')" icon="megaphone"
        :subtitle="__('All graphics in one place: copy one for X, add it to the queue for Facebook and Instagram, set the fixed series after the matchday.')">
        <div class="grid grid-cols-2 gap-3 sm:max-w-md">
            <x-admin-hero-stat :label="__('Page')" :value="$account?->name ?? '—'" :tone="$account ? 'good' : 'warn'" />
            <x-admin-hero-stat :label="__('Published')" :value="\App\Models\SocialPost::where('status', \App\Models\SocialPost::PUBLISHED)->count()" />
        </div>
    </x-admin-hero>

    {{-- Jedno miejsce na grafiki (06.12.2026): po lewej wszystkie grafiki serwisu, po prawej kolejka publikacji --}}
    <div class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_22rem]">
        <div class="min-w-0">
        {{-- @js() nie działa w atrybutach komponentu (trafia na stronę dosłownie), stąd Js::from w {{ }}. --}}
        {{--
            Galeria (24.12.2026): katalog wszystkich grafik serwisu z tytułem i opisem (App\Support\SocialGallery::catalog,
            resources/js/fb-gallery.js). Szukanie od razu przeszukuje katalog (rodzaj grafiki, rozgrywki, rywal Lecha,
            drużyny graczy), a po wczytaniu także tekst na grafikach (kluby, zawodnicy). Działa też bez Facebooka:
            wtedy znikają tylko przyciski kolejki i planowania na Facebooku.
        --}}
        @php
            $galleryConfig = [
                'facebook' => (bool) $account,
                'token' => csrf_token(),
                'scheduleUrl' => route('dashboard.facebook.schedule'),
                'publishUrl' => route('dashboard.facebook.publish'),
                'defaultAt' => now()->addDay()->setTime(18, 0)->format('Y-m-d\TH:i'),
                'confirmNow' => __('Publish this post on Facebook now?'),
                'error' => __('Could not create the image. Try again.'),
                'progress' => __('Loading graphics: :page (:current of :total)…'),
                'max' => \App\Support\Instagram::CAROUSEL_MAX,
                'copied' => __('Image copied: paste it (Ctrl+V) into a post on X or Facebook or a WhatsApp message.'),
                'copyFailed' => __('The browser does not allow copying images, so the image was downloaded: attach it to the post.'),
                // Publikacja na X z galerii (14.12.2026): oznaczenia graczy jak w kolejce X.
                'siteUrl' => rtrim((string) config('app.url'), '/'),
                'maxMentions' => \App\Support\XAccounts::maxMentions(),
                'xCopied' => __('Image copied and a new post on X opened: paste the image (Ctrl+V) and publish.'),
                'xDownloaded' => __('The browser does not allow copying images, so the image was downloaded: attach it to the post on X.'),
            ];
            $chip = 'shrink-0 rounded-full border px-3 py-1.5 text-sm transition';
        @endphp
        <x-ui.card class="space-y-4" wire:ignore x-data="fbGallery({{ \Illuminate\Support\Js::from(\App\Support\SocialGallery::catalog()) }}, {{ \Illuminate\Support\Js::from($galleryConfig) }})">
            <div class="flex items-start justify-between gap-2">
                <div class="min-w-0">
                    <x-ui.heading size="lg">{{ __('Graphics') }}</x-ui.heading>
                    <x-ui.text class="text-xs">{{ __('Search or pick a group, then load a page: each graphic has a title and a description. Copy and Post on X work right away.') }}</x-ui.text>
                </div>
                <x-ui.btn size="sm" variant="ghost" icon="arrow-path" x-on:click="load()" x-bind:disabled="loading || loaded.length === 0" :aria-label="__('Refresh')">
                    <span class="hidden sm:inline">{{ __('Refresh') }}</span>
                </x-ui.btn>
            </div>

            {{-- Szukanie w całym katalogu: działa przed wczytaniem (opisy stron) i po nim (tytuły i tekst grafik) --}}
            <label class="relative block">
                <span class="sr-only">{{ __('Search graphics') }}</span>
                <svg class="pointer-events-none absolute start-3 top-1/2 size-5 -translate-y-1/2 text-ui-muted" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                    <path fill-rule="evenodd" d="M9 3.5a5.5 5.5 0 1 0 0 11 5.5 5.5 0 0 0 0-11ZM2 9a7 7 0 1 1 12.45 4.39l3.08 3.08a.75.75 0 1 1-1.06 1.06l-3.08-3.08A7 7 0 0 1 2 9Z" clip-rule="evenodd" />
                </svg>
                <input type="search" x-model.debounce.200ms="query" enterkeyhint="search" autocomplete="off"
                    placeholder="{{ __('Search: graphic, competition, club, Lech rival, player…') }}"
                    class="h-11 w-full rounded-xl border border-ui-line bg-ui-surface ps-10 pe-3 text-base text-ui-ink focus:border-club focus:outline-none sm:text-sm" />
            </label>

            {{-- Grupy (Kolejka, Ligi, Puchary…): na telefonie jeden pasek przewijany w bok --}}
            <div x-show="words.length === 0" class="-mx-1 flex gap-2 overflow-x-auto px-1 pb-1 [scrollbar-width:none] sm:flex-wrap [&::-webkit-scrollbar]:hidden">
                <button type="button" x-on:click="group = ''" class="{{ $chip }}"
                    x-bind:class="group === '' ? 'border-club bg-club text-club-ink font-semibold' : 'border-ui-line hover:bg-ui-raised'">
                    {{ __('Loaded') }} <span class="tabular-nums opacity-70" x-text="count('')"></span>
                </button>
                <template x-for="name in groups" :key="name">
                    <button type="button" x-on:click="selectGroup(name)" class="{{ $chip }}"
                        x-bind:class="group === name ? 'border-club bg-club text-club-ink font-semibold' : 'border-ui-line hover:bg-ui-raised'">
                        <span x-text="name"></span> <span class="tabular-nums opacity-70" x-text="countLabel(name)"></span>
                    </button>
                </template>
            </div>

            {{-- Katalog stron: tytuł, opis i stan; dotknięcie wczytuje grafiki strony --}}
            <div x-show="catalog.length > 0" x-cloak class="space-y-2 rounded-xl bg-ui-raised/60 p-2">
                <div class="flex flex-wrap items-center justify-between gap-2 px-1">
                    <p class="text-xs font-semibold text-ui-muted"
                        x-text="words.length > 0 ? @js(__('Matching pages: :n')).replace(':n', catalog.length) : @js(__('Pages in this group'))"></p>
                    <button type="button" x-show="unloadedMatches.length > 1" x-on:click="loadMatches()" class="text-xs font-semibold text-club hover:underline"
                        x-text="@js(__('Load all (:n)')).replace(':n', unloadedMatches.length)"></button>
                </div>
                <div class="grid gap-1.5 sm:grid-cols-2">
                    <template x-for="source in catalog" :key="source.url">
                        <button type="button" x-on:click="pickPage(source.url)"
                            class="flex min-h-14 items-start gap-2.5 rounded-xl border bg-ui-surface p-2.5 text-left transition hover:border-club/50"
                            x-bind:class="pageState(source.url) === 'done' ? 'border-club/40' : 'border-ui-line'">
                            <span class="grid size-7 shrink-0 place-items-center rounded-lg"
                                x-bind:class="pageState(source.url) === 'done' ? 'bg-club/15 text-club' : 'bg-ui-raised text-ui-muted'">
                                <svg x-show="pageState(source.url) === 'busy'" class="size-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                    <circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="3" opacity=".25" />
                                    <path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round" />
                                </svg>
                                <span x-show="pageState(source.url) === 'done'" class="text-xs font-bold tabular-nums" x-text="loadedCount(source.url)"></span>
                                <svg x-show="pageState(source.url) === ''" class="size-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                    <path d="M10.75 2.75a.75.75 0 0 0-1.5 0v8.614L6.295 8.235a.75.75 0 1 0-1.09 1.03l4.25 4.5a.75.75 0 0 0 1.09 0l4.25-4.5a.75.75 0 0 0-1.09-1.03l-2.955 3.129V2.75Z" />
                                    <path d="M3.5 12.75a.75.75 0 0 0-1.5 0v2.5A2.75 2.75 0 0 0 4.75 18h10.5A2.75 2.75 0 0 0 18 15.25v-2.5a.75.75 0 0 0-1.5 0v2.5c0 .69-.56 1.25-1.25 1.25H4.75c-.69 0-1.25-.56-1.25-1.25v-2.5Z" />
                                </svg>
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="block text-sm font-semibold leading-snug">
                                    <span x-text="source.label"></span>
                                    <span x-show="words.length > 0" class="ms-1 rounded-full bg-ui-raised px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-ui-muted" x-text="source.group"></span>
                                </span>
                                <span class="mt-0.5 block text-xs leading-snug text-ui-muted" x-text="source.description"></span>
                            </span>
                        </button>
                    </template>
                </div>
            </div>

            <p x-show="loading" x-cloak class="flex items-center gap-2 text-sm text-ui-muted">
                <svg class="size-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                    <circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="3" opacity=".25" />
                    <path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round" />
                </svg>
                <span x-text="progress"></span>
            </p>
            <p x-show="!loading && items.length === 0 && catalog.length === 0" x-cloak class="text-sm text-ui-muted"
                x-text="words.length > 0 ? @js(__('Nothing matches. Try another word, e.g. a club name or table.')) : @js(__('Pick a group or search to find a graphic.'))"></p>

            {{-- Etykiety z tytułów (zakres: kolejka, sezon…) i pora publikacji („Przed meczem”) jako szybkie filtry --}}
            <div x-show="groupItems.length > 0" x-cloak class="flex flex-wrap items-center gap-1.5">
                <span class="text-xs tabular-nums text-ui-muted" x-text="@js(__(':shown of :total graphics')).replace(':shown', shown).replace(':total', groupItems.length)"></span>
                <template x-if="tags.length > 0">
                    <span class="contents">
                        <button type="button" x-on:click="tag = ''" class="rounded-full border px-2.5 py-1 text-xs transition"
                            x-bind:class="tag === '' ? 'border-club bg-club text-club-ink font-semibold' : 'border-ui-line hover:bg-ui-raised'">{{ __('All') }}</button>
                        <template x-for="t in tags" :key="t.name">
                            <button type="button" x-on:click="tag = tag === t.name ? '' : t.name" class="rounded-full border px-2.5 py-1 text-xs transition"
                                x-bind:class="tag === t.name ? 'border-club bg-club text-club-ink font-semibold' : 'border-ui-line hover:bg-ui-raised'">
                                <span x-text="t.name"></span> <span class="tabular-nums opacity-70" x-text="t.n"></span>
                            </button>
                        </template>
                    </span>
                </template>
                <button type="button" x-show="filtering" x-on:click="clearFilters()" class="text-xs font-semibold text-club hover:underline">{{ __('Clear filters') }}</button>
            </div>
            <p x-show="filtering && groupItems.length > 0 && shown === 0" x-cloak class="text-sm text-ui-muted">{{ __('No loaded graphics match the filters.') }}</p>

            <template x-for="section in sections" :key="section.url">
                {{-- Sekcja strony: tytuł, opis i liczba grafik; nagłówek rozwija i zwija listę --}}
                <section class="rounded-xl border border-ui-line">
                    <button type="button" x-on:click="toggle(section.url)" x-bind:aria-expanded="isOpen(section.url)"
                        class="flex w-full items-start gap-2 rounded-xl px-3 py-2.5 text-left hover:bg-ui-raised">
                        <svg class="mt-0.5 size-4 shrink-0 transition" x-bind:class="isOpen(section.url) && 'rotate-90'" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                            <path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 0 1 .02-1.06L11.168 10 7.23 6.29a.75.75 0 1 1 1.04-1.08l4.5 4.25a.75.75 0 0 1 0 1.08l-4.5 4.25a.75.75 0 0 1-1.06-.02Z" clip-rule="evenodd" />
                        </svg>
                        <span class="min-w-0 flex-1">
                            <span class="flex flex-wrap items-center gap-1.5 text-sm font-bold">
                                <span class="rounded-full bg-ui-raised px-2 py-0.5 text-[11px] font-semibold uppercase tracking-wide text-ui-muted" x-text="section.group"></span>
                                <span class="break-words" x-text="section.label"></span>
                            </span>
                            <span class="mt-0.5 block text-xs text-ui-muted" x-text="section.description"></span>
                        </span>
                        <span class="tabular-nums text-xs font-semibold text-ui-muted" x-text="section.items.length"></span>
                    </button>
                    {{-- Cała strona do zestawu na X (App\Support\XQueue::ALL): wszystkie grafiki strony, ile by ich nie było --}}
                    <div x-show="isOpen(section.url)" class="mx-3 mb-2 flex flex-wrap items-center gap-1.5 text-xs">
                        <span class="font-semibold text-ui-muted">{{ __('Whole page on X:') }}</span>
                        <button type="button" x-on:click="$wire.addToX('summary', section.key, '*')" class="rounded-lg border border-ui-line px-2.5 py-1.5 font-semibold hover:bg-ui-raised">{{ __('X: after matchday') }}</button>
                        <button type="button" x-on:click="$wire.addToX('promo', section.key, '*')" class="rounded-lg border border-ui-line px-2.5 py-1.5 font-semibold hover:bg-ui-raised">{{ __('X: promotion') }}</button>
                    </div>
                    {{--
                        Kilka grafik sekcji (np. 4 grupy Ligi Mistrzów) jako jeden wpis: album na Facebooku i karuzela na Instagramie.
                        Zawsze jedno pod drugim (28.12.2026): opis i tekst na całą szerokość, pod nimi termin i przyciski.
                        Wcześniej obok siebie kolumna przycisków zabierała całe miejsce i tekst ściskał się do kilku liter.
                    --}}
                    <div x-show="facebook && isOpen(section.url) && section.items.length > 1" class="mx-3 mb-2 space-y-2 rounded-xl bg-ui-raised p-3">
                        <p class="text-xs font-semibold">{{ __('All graphics of this section in one post (album on Facebook, carousel on Instagram)') }}</p>
                        <textarea x-model="album(section).message" rows="3" maxlength="2000" aria-label="{{ __('Text on Facebook and Instagram') }}"
                            class="block w-full resize-y rounded-lg border border-ui-line bg-ui-surface px-2.5 py-1.5 text-base text-ui-ink focus:border-club focus:outline-none sm:text-xs"></textarea>
                        <div class="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center">
                            <input type="datetime-local" x-model="album(section).at" aria-label="{{ __('Date and time') }}"
                                class="h-10 w-full min-w-0 rounded-lg border border-ui-line bg-ui-surface px-2.5 text-base text-ui-ink focus:border-club focus:outline-none sm:h-9 sm:w-auto sm:text-xs" />
                            <div class="flex flex-wrap gap-1.5">
                                <x-ui.btn size="xs" variant="primary" class="max-sm:h-9 max-sm:flex-1" icon="plus" x-on:click="queueAll(section)" x-bind:disabled="album(section).busy || !section.items.some((i) => i.blob)">{{ __('Queue together') }}</x-ui.btn>
                                <x-ui.btn size="xs" class="max-sm:h-9 max-sm:flex-1" icon="calendar" x-on:click="scheduleAll(section)" x-bind:disabled="album(section).busy || !section.items.some((i) => i.blob)">{{ __('Schedule together') }}</x-ui.btn>
                                <x-ui.btn size="xs" class="max-sm:h-9 max-sm:flex-1" icon="paper-airplane" x-on:click="publishAll(section)" x-bind:disabled="album(section).busy || !section.items.some((i) => i.blob)">{{ __('Publish together') }}</x-ui.btn>
                            </div>
                        </div>
                    </div>
                    {{--
                        Karta grafiki (24.12.2026): miniatura, tytuł, opis i etykiety; pod spodem trzy główne przyciski
                        (Kopiuj, Pobierz, Opublikuj na X), reszta (kolejka Facebooka, zestawy X, teksty i termin) pod „Więcej”.
                    --}}
                    <div x-show="isOpen(section.url)" class="grid grid-cols-2 items-start gap-2.5 p-3 pt-1 sm:grid-cols-3 2xl:grid-cols-4">
                        <template x-for="item in section.items" :key="item.key">
                            <article class="flex flex-col overflow-hidden rounded-xl border border-ui-line" x-data="{ more: false }">
                                <a x-bind:href="item.thumb" target="_blank" rel="noopener" class="grid aspect-[4/5] place-items-center overflow-hidden bg-ui-raised" x-bind:aria-label="item.title">
                                    <img x-show="item.thumb" x-bind:src="item.thumb" x-bind:alt="item.title" loading="lazy" class="size-full object-contain" />
                                    <span x-show="!item.thumb && !item.error" class="px-2 text-center text-xs text-ui-muted">{{ __('Creating the image…') }}</span>
                                    <span x-show="item.error" class="px-2 text-center text-xs text-bad">{{ __('Could not create the image. Try again.') }}</span>
                                </a>
                                {{-- Tytuł (do trzech linijek), opis, dopiski z tytułu i pora jako etykiety; klik w etykietę filtruje --}}
                                <div class="flex-1 space-y-1 px-2 pt-1.5" x-bind:title="item.title">
                                    <p class="line-clamp-3 break-words text-xs font-semibold leading-snug" x-text="item.name"></p>
                                    <p x-show="item.desc" class="line-clamp-2 break-words text-[11px] leading-snug text-ui-muted" x-text="item.desc"></p>
                                    <div x-show="item.tags.length > 0 || item.when || item.handles.length > 0" class="flex flex-wrap gap-1">
                                        <template x-for="t in item.tags" :key="t">
                                            <button type="button" x-on:click="tag = t" class="rounded-full bg-ui-raised px-1.5 py-0.5 text-[10px] font-semibold text-ui-muted hover:text-club" x-text="t"></button>
                                        </template>
                                        <button type="button" x-show="item.when" x-on:click="query = item.when" class="rounded-full bg-club/10 px-1.5 py-0.5 text-[10px] font-semibold text-club" x-text="item.when"></button>
                                        {{-- Ilu graczy z grafiki ma zweryfikowane konto X (oznaczenia w tekście na X) --}}
                                        <span x-show="item.handles.length > 0" class="rounded-full bg-sky-500/15 px-1.5 py-0.5 text-[10px] font-semibold text-sky-700 dark:text-sky-300"
                                            x-bind:title="item.handles.map((h) => '@' + h.handle).join(' ')" x-text="'@ ' + item.handles.length"></span>
                                    </div>
                                </div>
                                <div class="mt-1.5 grid grid-cols-2 border-t border-ui-line text-xs font-semibold">
                                    <button type="button" x-on:click="copy(item)" x-bind:disabled="!item.blob" class="py-2.5 hover:bg-ui-raised disabled:opacity-40 sm:py-2">{{ __('Copy') }}</button>
                                    <a x-bind:href="item.thumb || '#'" x-bind:download="fileName(item.title)" class="border-s border-ui-line py-2.5 text-center hover:bg-ui-raised sm:py-2">{{ __('Download') }}</a>
                                </div>
                                {{-- Od razu na X: obrazek do schowka, nowy post z tekstem i oznaczeniami (14.12.2026) --}}
                                <button type="button" x-on:click="postX(item)" x-bind:disabled="!item.blob"
                                    class="flex items-center justify-center gap-1 border-t border-ui-line bg-ui-ink py-2 text-xs font-bold text-ui-bg hover:opacity-90 disabled:opacity-40">
                                    <svg class="size-3" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M18.244 2.25h3.308l-7.227 8.26 8.502 11.24H16.17l-5.214-6.817L4.99 21.75H1.68l7.73-8.835L1.254 2.25H8.08l4.713 6.231zm-1.161 17.52h1.833L7.084 4.126H5.117z" /></svg>
                                    {{ __('Post on X') }}
                                </button>
                                <button type="button" x-on:click="more = !more" x-bind:aria-expanded="more" class="border-t border-ui-line py-2 text-[11px] sm:py-1.5 text-ui-muted hover:bg-ui-raised" x-text="more ? @js(__('Less')) : @js(__('More options'))"></button>
                                <div x-show="more" x-cloak class="space-y-2 border-t border-ui-line p-2">
                                    {{-- Zestawy do ręcznej publikacji na X (App\Support\XQueue, zakładka Publikacja na X) --}}
                                    <div class="grid grid-cols-2 gap-1 text-[11px] font-semibold">
                                        <button type="button" x-on:click="$wire.addToX('summary', item.sourceKey, item.title)" x-bind:disabled="!item.sourceKey" class="rounded-lg border border-ui-line py-1.5 hover:bg-ui-raised disabled:opacity-40" title="{{ __('Add to the set published on X after every matchday') }}">{{ __('X: after matchday') }}</button>
                                        <button type="button" x-on:click="$wire.addToX('promo', item.sourceKey, item.title)" x-bind:disabled="!item.sourceKey" class="rounded-lg border border-ui-line py-1.5 hover:bg-ui-raised disabled:opacity-40" title="{{ __('Add to the rotating promotion set on X') }}">{{ __('X: promotion') }}</button>
                                    </div>
                                    <p class="text-[10px] font-semibold uppercase tracking-wide text-ui-muted">{{ __('Text on X') }}</p>
                                    <textarea x-model="item.xText" rows="4" maxlength="2000"
                                        class="block w-full resize-y rounded-lg border border-ui-line bg-ui-surface px-2 py-1 text-base text-ui-ink sm:text-xs focus:border-club focus:outline-none"></textarea>
                                    <template x-if="facebook">
                                        <div class="space-y-1.5">
                                            <p class="text-[10px] font-semibold uppercase tracking-wide text-ui-muted">{{ __('Text on Facebook and Instagram') }}</p>
                                            <textarea x-model="item.message" rows="3" maxlength="2000"
                                                class="block w-full resize-y rounded-lg border border-ui-line bg-ui-surface px-2 py-1 text-base text-ui-ink sm:text-xs focus:border-club focus:outline-none"></textarea>
                                            <input type="datetime-local" x-model="item.at"
                                                class="h-9 w-full min-w-0 rounded-lg border border-ui-line bg-ui-surface px-2 text-xs text-ui-ink sm:h-8 focus:border-club focus:outline-none" />
                                            <div class="flex flex-wrap gap-1.5">
                                                <x-ui.btn size="xs" variant="primary" icon="plus" class="max-sm:h-8 max-sm:flex-1" x-on:click="enqueue(item)" x-bind:disabled="!item.blob || item.busy">{{ __('+ Queue') }}</x-ui.btn>
                                                <x-ui.btn size="xs" icon="calendar" class="max-sm:h-8 max-sm:flex-1" x-on:click="schedule(item)" x-bind:disabled="!item.blob || item.busy">{{ __('Schedule') }}</x-ui.btn>
                                                <x-ui.btn size="xs" icon="paper-airplane" class="max-sm:h-8 max-sm:flex-1" x-on:click="publish(item)" x-bind:disabled="!item.blob || item.busy">{{ __('Publish now') }}</x-ui.btn>
                                            </div>
                                        </div>
                                    </template>
                                </div>
                            </article>
                        </template>
                    </div>
                </section>
            </template>
            @if (! $account)
                <x-ui.text class="text-xs">{{ __('Facebook is not connected: the queue and scheduling buttons will appear after connecting the page in Settings below.') }}</x-ui.text>
            @endif
        </x-ui.card>
        </div>
        {{--
            Kolejka publikacji (06.12.2026): u góry stała seria po kolejce (ten sam zestaw po każdej kolejce, kolejność
            przeciąganiem albo strzałkami, przy każdym wpisie Facebook i Instagram oraz włącznik), niżej zaplanowane wpisy
            (przeciągnięcie zamienia godziny, a nie przesuwa terminów).
        --}}
        <aside class="space-y-4 lg:sticky lg:top-4">
            <x-ui.card class="space-y-3">
                <div>
                    <x-ui.heading size="lg">{{ __('Series after the matchday') }}</x-ui.heading>
                    <x-ui.text class="text-xs">{{ __('The same set after every matchday: one post every 30 minutes between 8:00 and 22:00, in this order. A post with nothing to show is skipped.') }}</x-ui.text>
                </div>
                @php
                    $recapCandidate = $season ? \App\Support\SocialAutoPost::resultsCandidate($season) : null;
                @endphp
                @if ($recapCandidate && ! \App\Support\SocialRecap::planned($recapCandidate))
                    <x-ui.btn size="sm" icon="calendar" wire:click="planRecap" class="w-full">{{ __('Schedule the series for matchday :n now', ['n' => $recapCandidate->number]) }}</x-ui.btn>
                @endif
                <ol class="space-y-1" x-data="queueSort('reorderRecap')">
                    @foreach ($this->recap as $i => $item)
                        <li wire:key="recap-{{ $item['key'] }}" data-sort-key="{{ $item['key'] }}" draggable="true"
                            x-on:dragstart="start(@js($item['key']))" x-on:dragenter.prevent="enter(@js($item['key']))" x-on:dragover.prevent x-on:drop.prevent="drop(@js($item['key']))"
                            x-bind:class="over === @js($item['key']) ? 'ring-2 ring-club' : ''"
                            @class(['flex cursor-grab items-center gap-1.5 rounded-lg border border-ui-line px-2 py-1 active:cursor-grabbing', 'bg-ui-raised/60' => $item['on'], 'opacity-60' => ! $item['on']])>
                            <span class="w-5 shrink-0 text-right text-[11px] font-semibold tabular-nums text-ui-muted">{{ $i + 1 }}.</span>
                            <span @class(['min-w-0 flex-1 truncate text-xs font-semibold', 'line-through' => ! $item['on']])>{{ $item['label'] }}</span>
                            <span class="flex shrink-0 flex-col">
                                <button type="button" x-on:click="move(@js($item['key']), -1)" class="text-ui-muted hover:text-club disabled:opacity-30" @disabled($loop->first) aria-label="{{ __('Move up') }}"><x-ui.icon name="chevron-up" variant="micro" class="size-3.5" /></button>
                                <button type="button" x-on:click="move(@js($item['key']), 1)" class="text-ui-muted hover:text-club disabled:opacity-30" @disabled($loop->last) aria-label="{{ __('Move down') }}"><x-ui.icon name="chevron-down" variant="micro" class="size-3.5" /></button>
                            </span>
                            @foreach ($networkChips as $network => [$short, $networkName])
                                <button type="button" wire:click="toggleRecapNetwork('{{ $item['key'] }}', '{{ $network }}')" title="{{ $networkName }}"
                                    @class(['shrink-0 rounded px-1 py-0.5 text-[10px] font-bold ring-1', 'bg-[#1877f2] text-white ring-[#1877f2]' => $network === 'facebook' && in_array($network, $item['networks'], true), 'bg-[#c13584] text-white ring-[#c13584]' => $network === 'instagram' && in_array($network, $item['networks'], true), 'bg-black text-white ring-black dark:bg-white dark:text-black dark:ring-white' => $network === 'threads' && in_array($network, $item['networks'], true), 'text-ui-muted ring-ui-line' => ! in_array($network, $item['networks'], true)])>{{ $short }}</button>
                            @endforeach
                            <button type="button" role="switch" aria-checked="{{ $item['on'] ? 'true' : 'false' }}" wire:click="toggleRecap('{{ $item['key'] }}')" aria-label="{{ $item['label'] }}"
                                @class(['relative h-5 w-9 shrink-0 rounded-full transition', 'bg-club' => $item['on'], 'bg-ui-line' => ! $item['on']])>
                                <span @class(['absolute top-0.5 size-4 rounded-full bg-white shadow transition-all', 'left-4.5' => $item['on'], 'left-0.5' => ! $item['on']])></span>
                            </button>
                        </li>
                    @endforeach
                </ol>
            </x-ui.card>

            <x-ui.card class="space-y-3">
                <div>
                    <x-ui.heading size="lg">{{ __('Publishing queue') }}</x-ui.heading>
                    <x-ui.text class="text-xs">{{ __('Drag to change the order: the times stay, the posts swap.') }}</x-ui.text>
                </div>
                <ul class="space-y-1.5" x-data="queueSort('reorderSchedules')">
                    @forelse ($this->schedules as $schedule)
                        @php
                            $pending = $schedule->status === \App\Models\SocialSchedule::PENDING;
                            $label = match ($schedule->source) {
                                \App\Models\SocialSchedule::TABLE => __('Table').': '.($schedule->competition?->name ?: $schedule->competition?->type->label()),
                                \App\Models\SocialSchedule::RECAP => \App\Support\SocialRecap::items()[$schedule->recap] ?? __('Graphic'),
                                default => \Illuminate\Support\Str::before($schedule->message, "\n") ?: __('Graphic'),
                            };
                        @endphp
                        <li wire:key="schedule-{{ $schedule->id }}" data-sort-key="{{ $schedule->id }}" draggable="{{ $pending ? 'true' : 'false' }}"
                            x-on:dragstart="start('{{ $schedule->id }}')" x-on:dragenter.prevent="enter('{{ $schedule->id }}')" x-on:dragover.prevent x-on:drop.prevent="drop('{{ $schedule->id }}')"
                            x-bind:class="over === '{{ $schedule->id }}' ? 'ring-2 ring-club' : ''"
                            @class(['flex items-center gap-2 rounded-lg border p-1.5', 'cursor-grab border-ui-line bg-ui-raised/60' => $pending, 'border-bad/50 bg-bad-soft' => ! $pending])>
                            @if ($schedule->image_path)
                                <img src="{{ route('dashboard.facebook.schedule-image', $schedule) }}" alt="" loading="lazy" class="h-11 w-9 shrink-0 rounded object-cover" />
                            @else
                                <span class="grid h-11 w-9 shrink-0 place-items-center rounded bg-ui-surface"><x-ui.icon name="table-cells" variant="micro" class="size-4 text-ui-muted" /></span>
                            @endif
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-xs font-semibold" title="{{ $schedule->message }}">{{ $label }}</p>
                                <p class="text-[11px] tabular-nums text-ui-muted">{{ $schedule->publish_at->translatedFormat('D d.m H:i') }}</p>
                                @if ($schedule->error)
                                    <p class="truncate text-[11px] text-bad" title="{{ $schedule->error }}">{{ $schedule->error }}</p>
                                @endif
                            </div>
                            @if ($pending)
                                @foreach ($networkChips as $network => [$short, $networkName])
                                    <button type="button" wire:click="toggleScheduleNetwork({{ $schedule->id }}, '{{ $network }}')" title="{{ $networkName }}"
                                        @class(['shrink-0 rounded px-1 py-0.5 text-[10px] font-bold ring-1', 'bg-[#1877f2] text-white ring-[#1877f2]' => $network === 'facebook' && $schedule->wants($network), 'bg-[#c13584] text-white ring-[#c13584]' => $network === 'instagram' && $schedule->wants($network), 'bg-black text-white ring-black dark:bg-white dark:text-black dark:ring-white' => $network === 'threads' && $schedule->wants($network), 'text-ui-muted ring-ui-line' => ! $schedule->wants($network)])>{{ $short }}</button>
                                @endforeach
                            @endif
                            <span class="flex shrink-0 flex-col gap-0.5">
                                <button type="button" wire:click="publishSchedule({{ $schedule->id }})" wire:confirm="{{ __('Publish this post on Facebook now?') }}" class="text-ui-muted hover:text-club" title="{{ $pending ? __('Publish now') : __('Try again') }}" aria-label="{{ $pending ? __('Publish now') : __('Try again') }}"><x-ui.icon name="paper-airplane" variant="micro" class="size-3.5" /></button>
                                @if ($pending)
                                    <button type="button" wire:click="editSchedule({{ $schedule->id }})" class="text-ui-muted hover:text-club" title="{{ __('Edit') }}" aria-label="{{ __('Edit') }}"><x-ui.icon name="pencil-square" variant="micro" class="size-3.5" /></button>
                                    <button type="button" wire:click="cancelSchedule({{ $schedule->id }})" wire:confirm="{{ __('Cancel this scheduled post?') }}" class="-m-1 ms-1 p-1 text-ui-muted hover:text-bad" title="{{ __('Cancel') }}" aria-label="{{ __('Cancel') }}"><x-ui.icon name="x-mark" variant="micro" class="size-3.5" /></button>
                                @endif
                            </span>
                        </li>
                    @empty
                        <li class="py-3 text-center text-xs text-ui-muted">{{ __('The queue is empty. Use + Queue next to a graphic.') }}</li>
                    @endforelse
                </ul>
            </x-ui.card>
        </aside>

    </div>

    {{-- Ustawienia: połączenie, wpisy automatyczne i ręczne planowanie (zwinięte, rzadko potrzebne) --}}
    <details class="group/settings rounded-2xl border border-ui-line bg-ui-surface" @if (! $account) open @endif>
        <summary class="flex cursor-pointer list-none items-center gap-2 px-5 py-3 font-semibold [&::-webkit-details-marker]:hidden">
            <x-ui.icon name="cog-6-tooth" variant="micro" class="size-4 text-club" />
            <span class="flex-1">{{ __('Settings and manual scheduling') }}</span>
            <x-ui.icon name="chevron-down" variant="micro" class="size-4 transition group-open/settings:rotate-180" />
        </summary>
        <div class="space-y-6 border-t border-ui-line p-4">
    <div class="grid gap-6 lg:grid-cols-2">
        <x-ui.card class="space-y-4">
            <x-ui.heading size="lg">{{ __('Connection') }}</x-ui.heading>

            @if (! $configured)
                <x-ui.callout variant="warning" icon="exclamation-triangle">
                    {{ __('Add FACEBOOK_APP_ID and FACEBOOK_APP_SECRET to the .env file first.') }}
                </x-ui.callout>
                <x-ui.text class="text-sm">{{ __('The redirect address to enter in the Meta app (Facebook Login → Settings → Valid OAuth Redirect URIs):') }}</x-ui.text>
                <code class="block break-all rounded-lg bg-ui-raised px-3 py-2 text-xs">{{ route('dashboard.facebook.callback') }}</code>
            @elseif ($this->pendingPages !== [])
                <x-ui.text class="text-sm">{{ __('You manage several pages. Pick the one the game posts to:') }}</x-ui.text>
                <div class="flex flex-col gap-2">
                    @foreach ($this->pendingPages as $page)
                        <x-ui.btn wire:click="choosePage('{{ $page['id'] }}')" wire:key="page-{{ $page['id'] }}" icon="check">{{ $page['name'] }}</x-ui.btn>
                    @endforeach
                </div>
                <x-ui.text class="text-xs">{{ __('Your page is missing? In the Facebook window choose “Edit settings” and tick it; a page owned by a business portfolio also needs the business_management permission in the Meta app.') }}</x-ui.text>
                @if ($account)
                    <x-ui.btn size="sm" variant="ghost" icon="x-mark" wire:click="cancelPages">{{ __('Keep :name', ['name' => $account->name]) }}</x-ui.btn>
                @endif
            @elseif ($account)
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <p class="font-semibold">{{ $account->name }}</p>
                        <p class="text-xs text-ui-muted">{{ __('Connected :date', ['date' => $account->updated_at?->format('d.m.Y H:i')]) }}</p>
                    </div>
                    <div class="flex gap-2">
                        <x-ui.btn size="sm" variant="ghost" icon="arrow-path" :href="route('dashboard.facebook.connect')">{{ __('Reconnect') }}</x-ui.btn>
                        <x-ui.btn size="sm" variant="ghost" icon="x-mark" wire:click="disconnect" wire:confirm="{{ __('Disconnect the Facebook page? Automatic posts stop.') }}">{{ __('Disconnect') }}</x-ui.btn>
                    </div>
                </div>
                <x-ui.separator />
                <x-ui.switch wire:model.live="autoOpen" :label="__('Post when tipping opens')" :description="__('Up to 7 days before the match, with the pre-match graphic.')" />
                <x-ui.switch wire:model.live="autoResults" :label="__('Series of posts after the matchday')" :description="__('When all top league results are in: graphics every 30 minutes, set up in the Series card.')" />
                <x-ui.separator />
                {{-- Instagram połączony z fanpage'em: ta sama grafika i opis co na Facebooku --}}
                @if ($igAccount = \App\Support\Instagram::account())
                    <x-ui.switch wire:model.live="instagram" :label="__('Also publish on Instagram :name', ['name' => $igAccount->name])"
                        :description="__('Every Facebook post with a graphic goes to Instagram too, with the same text.')" />
                    @if ($igDenied = \App\Support\Instagram::denied())
                        <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-bad/50 bg-bad-soft p-2">
                            <x-ui.text class="text-xs text-bad">{{ __('Instagram stopped accepting posts (no access to the account). Reconnect the page with Instagram ticked, then use Try again in the queue.') }} <span class="text-ui-muted">Meta: {{ $igDenied }}</span></x-ui.text>
                            <x-ui.btn size="xs" variant="ghost" icon="arrow-path" wire:click="findInstagram">{{ __('Check Instagram') }}</x-ui.btn>
                        </div>
                    @endif
                @else
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <x-ui.text class="text-xs">{{ __('Instagram: no business account linked to the page yet. Link it on Facebook, then click Reconnect (and tick the Instagram account).') }}</x-ui.text>
                        <x-ui.btn size="xs" variant="ghost" icon="arrow-path" wire:click="findInstagram">{{ __('Check Instagram') }}</x-ui.btn>
                    </div>
                @endif
            @else
                <x-ui.text class="text-sm">{{ __('Log in with the Facebook account that manages the game\'s page and allow posting.') }}</x-ui.text>
                <x-ui.btn variant="primary" icon="link" :href="route('dashboard.facebook.connect')">{{ __('Connect with Facebook') }}</x-ui.btn>
            @endif

            {{-- Threads (15.12.2026): osobne logowanie kontem Threads gry, wpisy z kolejki idą też tam (TH w kolejce) --}}
            <x-ui.separator />
            <div class="space-y-3">
                <p class="flex items-center gap-2 font-semibold"><span class="grid size-6 place-items-center rounded-md bg-black text-xs font-black text-white dark:bg-white dark:text-black">@</span> Threads</p>
                @if (! \App\Support\Threads::configured())
                    <x-ui.text class="text-xs">{{ __('Add THREADS_APP_ID and THREADS_APP_SECRET (Meta app → Use cases → Threads API → Settings) to the .env file. Redirect address to enter there:') }}</x-ui.text>
                    <code class="block break-all rounded-lg bg-ui-raised px-3 py-2 text-xs">{{ route('dashboard.threads.callback') }}</code>
                @elseif ($thAccount = \App\Support\Threads::account())
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <p class="text-sm font-semibold">{{ $thAccount->name }}</p>
                            <p @class(['text-xs', 'text-bad' => \App\Support\Threads::expiresSoon(), 'text-ui-muted' => ! \App\Support\Threads::expiresSoon()])>{{ __('Login valid until :date (renewed automatically)', ['date' => $thAccount->token_expires_at?->format('d.m.Y') ?? '—']) }}</p>
                        </div>
                        <div class="flex gap-2">
                            <x-ui.btn size="xs" variant="ghost" icon="arrow-path" :href="route('dashboard.threads.connect')">{{ __('Reconnect') }}</x-ui.btn>
                            <x-ui.btn size="xs" variant="ghost" icon="x-mark" wire:click="disconnectThreads" wire:confirm="{{ __('Disconnect Threads?') }}">{{ __('Disconnect') }}</x-ui.btn>
                        </div>
                    </div>
                    <x-ui.switch wire:model.live="threads" :label="__('Also publish on Threads :name', ['name' => $thAccount->name])"
                        :description="__('Every post from the queue goes to Threads too (up to 20 graphics, text shortened to 500 characters). Untick TH at a post to skip it.')" />
                @else
                    <x-ui.text class="text-xs">{{ __('Log in with the game\'s Threads account and allow posting.') }}</x-ui.text>
                    <x-ui.btn size="sm" variant="primary" icon="link" :href="route('dashboard.threads.connect')">{{ __('Connect with Threads') }}</x-ui.btn>
                @endif
            </div>
        </x-ui.card>

        <x-ui.card class="space-y-4">
            <x-ui.heading size="lg">{{ __('Next automatic posts') }}</x-ui.heading>
            @forelse ($upcoming as $kind => [$label, $matchday])
                <div class="space-y-2 rounded-xl border border-ui-line p-3" wire:key="next-{{ $kind }}">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span class="text-sm font-semibold">{{ $label }}</span>
                        @if ($matchday && $kind === \App\Models\SocialPost::RESULTS && \App\Support\SocialRecap::planned($matchday))
                            <x-ui.badge size="sm" color="green">{{ __('Scheduled') }}</x-ui.badge>
                        @elseif ($matchday && \App\Support\SocialAutoPost::posted($kind, $matchday))
                            <x-ui.badge size="sm" color="green">{{ __('Published') }}</x-ui.badge>
                        @elseif ($matchday && $account && $kind === \App\Models\SocialPost::RESULTS)
                            <x-ui.btn size="sm" icon="calendar" wire:click="planRecap">{{ __('Schedule the series now') }}</x-ui.btn>
                        @elseif ($matchday && $account)
                            <x-ui.btn size="sm" icon="paper-airplane" wire:click="publishNow('{{ $kind }}')" wire:confirm="{{ __('Publish this post on Facebook now?') }}">{{ __('Publish now') }}</x-ui.btn>
                        @endif
                    </div>
                    @if ($matchday)
                        @if ($kind === \App\Models\SocialPost::OPEN)
                            <pre class="whitespace-pre-wrap font-sans text-xs text-ui-muted">{{ \App\Support\SocialAutoPost::openMessage($matchday) }}</pre>
                        @else
                            <p class="text-xs text-ui-muted">{{ __('Matchday :n: one post every 30 minutes between 8:00 and 22:00, in the order set below.', ['n' => $matchday->number]) }}</p>
                        @endif
                    @else
                        <p class="text-xs text-ui-muted">{{ __('Nothing to post right now.') }}</p>
                    @endif
                </div>
            @empty
                <p class="text-sm text-ui-muted">{{ __('No current season.') }}</p>
            @endforelse
            <x-ui.text class="text-xs">{{ __('Any other graphic: press the share button next to it and choose “Publish on Facebook”.') }}</x-ui.text>
        </x-ui.card>
    </div>
            <div class="lg:max-w-xl">
        <x-ui.card class="space-y-4">
            <x-ui.heading size="lg">{{ __('Schedule a post') }}</x-ui.heading>
            <form wire:submit="schedule" class="space-y-4">
                <x-ui.segmented wire:model.live="planSource" :options="['table' => __('Competition table'), 'image' => __('Graphic from a file')]" />

                @if ($planSource === 'table')
                    <x-ui.select wire:model.live="planCompetition" :label="__('Competition')">
                        @foreach ($this->tableCompetitions as $competition)
                            <option value="{{ $competition->id }}">{{ $competition->name ?: $competition->type->label() }}</option>
                        @endforeach
                    </x-ui.select>
                    <x-ui.text class="text-xs">{{ __('The table is drawn at publishing time, after the last played matchday.') }}</x-ui.text>
                @else
                    <label class="flex flex-col gap-1">
                        <span class="text-sm font-semibold">{{ __('Graphic') }}</span>
                        <input type="file" wire:model="planImage" accept="image/png,image/jpeg"
                            class="text-sm file:me-3 file:rounded-xl file:border-0 file:bg-club file:px-4 file:py-2 file:font-semibold file:text-club-ink" />
                    </label>
                    <x-ui.text class="text-xs">{{ __('Any graphic: e.g. the best Ishak, Legends League results or a downloaded share image.') }}</x-ui.text>
                @endif
                <x-ui.error name="planCompetition" />
                <x-ui.error name="planImage" />

                <x-ui.input type="datetime-local" wire:model="planAt" :label="__('Date and time')" />
                <x-ui.textarea wire:model="planMessage" :label="__('Text')" rows="4" maxlength="2000" />
                <x-ui.text class="text-xs">{{ __('#LechTYPER and lechtyper.pl are added to every post when the text lacks them.') }}</x-ui.text>
                <x-ui.btn type="submit" variant="primary" icon="calendar" :disabled="! $account">{{ __('Schedule') }}</x-ui.btn>
            </form>
        </x-ui.card>
            </div>
        </div>
    </details>

    {{-- Kalendarz publikacji: tydzień od poniedziałku, zaplanowane i opublikowane wpisy (Facebook i Instagram) --}}
    @php($calendar = $this->calendar)
    <x-ui.card class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <x-ui.heading size="lg">{{ __('Publishing calendar') }}</x-ui.heading>
                <x-ui.text class="text-xs">{{ $calendar['from']->format('d.m') }} – {{ $calendar['from']->copy()->addDays(6)->format('d.m.Y') }}</x-ui.text>
            </div>
            <div class="flex gap-1.5">
                <x-ui.btn size="sm" variant="ghost" icon="chevron-left" wire:click="shiftWeek(-1)" :aria-label="__('Previous week')" />
                <x-ui.btn size="sm" variant="ghost" wire:click="shiftWeek(0)">{{ __('This week') }}</x-ui.btn>
                <x-ui.btn size="sm" variant="ghost" icon="chevron-right" wire:click="shiftWeek(1)" :aria-label="__('Next week')" />
            </div>
        </div>

        <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-7">
            @foreach ($calendar['days'] as $day)
                <div wire:key="day-{{ $day['date']->format('Ymd') }}"
                    @class(['space-y-1.5 rounded-xl border p-2 sm:min-h-24', 'border-club' => $day['date']->isToday(), 'border-ui-line' => ! $day['date']->isToday()])>
                    <p class="text-xs font-semibold text-ui-muted">
                        <span class="capitalize">{{ $day['date']->translatedFormat('D') }}</span> {{ $day['date']->format('d.m') }}
                    </p>
                    @forelse ($day['items'] as $item)
                        <div wire:key="cal-{{ $item['key'] }}" class="space-y-1 rounded-lg bg-ui-raised p-1.5 text-xs">
                            @if ($item['thumb'])
                                <img src="{{ $item['thumb'] }}" alt="" loading="lazy" class="aspect-[4/3] w-full rounded object-contain" />
                            @endif
                            <div class="flex flex-wrap items-center gap-1">
                                <span class="font-semibold tabular-nums">{{ $item['at']->format('H:i') }}</span>
                                <x-ui.badge size="sm" :color="match (true) {
                                    $item['status'] === 'failed' => 'red',
                                    $item['kind'] === 'schedule' => 'amber',
                                    $item['kind'] === 'instagram' => 'pink',
                                    $item['kind'] === 'threads' => 'zinc',
                                    default => 'blue',
                                }">{{ $item['kind'] === 'schedule' ? __('Scheduled') : $item['label'] }}</x-ui.badge>
                            </div>
                            <p class="line-clamp-2 text-ui-muted" title="{{ $item['message'] }}">{{ $item['kind'] === 'schedule' ? $item['label'].' · ' : '' }}{{ $item['message'] }}</p>
                            @if ($item['kind'] === 'schedule' && $item['status'] === 'pending')
                                <button type="button" wire:click="editSchedule({{ $item['id'] }})" class="font-semibold text-club hover:underline">{{ __('Edit') }}</button>
                            @elseif ($item['url'])
                                <a href="{{ $item['url'] }}" target="_blank" rel="noopener" class="font-semibold text-club hover:underline">{{ __('View post') }}</a>
                            @endif
                        </div>
                    @empty
                        <p class="text-xs text-ui-muted">—</p>
                    @endforelse
                </div>
            @endforeach
        </div>

        @if ($editId)
            <form wire:submit="saveSchedule" class="space-y-3 rounded-xl border border-ui-line p-3">
                <p class="text-sm font-semibold">{{ __('Edit scheduled post') }}</p>
                <x-ui.input type="datetime-local" wire:model="editAt" :label="__('Date and time')" />
                <x-ui.textarea wire:model="editMessage" rows="4" :label="__('Text')" />
                <div class="flex gap-2">
                    <x-ui.btn type="submit" size="sm" variant="primary">{{ __('Save') }}</x-ui.btn>
                    <x-ui.btn size="sm" variant="ghost" wire:click="$set('editId', null)">{{ __('Cancel') }}</x-ui.btn>
                </div>
            </form>
        @endif
    </x-ui.card>

    <x-ui.card class="space-y-3">
        <x-ui.heading size="lg">{{ __('Recent posts') }}</x-ui.heading>
        <ul class="divide-y divide-ui-line">
            @forelse ($this->posts as $post)
                <li class="flex flex-wrap items-start justify-between gap-2 py-2.5 text-sm" wire:key="post-{{ $post->id }}">
                    <div class="min-w-0 flex-1">
                        <p class="truncate font-semibold">
                            <x-ui.badge size="sm" :color="['instagram' => 'pink', 'threads' => 'zinc'][$post->provider] ?? 'blue'">{{ ['instagram' => 'Instagram', 'threads' => 'Threads'][$post->provider] ?? 'Facebook' }}</x-ui.badge>
                            {{ \Illuminate\Support\Str::before($post->message, "\n") ?: __('Graphic') }}
                        </p>
                        <p class="text-xs text-ui-muted">{{ $post->created_at?->format('d.m.Y H:i') }}@if ($post->error) · <span class="text-bad">{{ $post->error }}</span>@endif</p>
                    </div>
                    @if ($post->status === \App\Models\SocialPost::PUBLISHED)
                        @if ($post->url())
                            <a href="{{ $post->url() }}" target="_blank" rel="noopener" class="text-xs font-semibold text-club hover:underline">{{ __('View post') }}</a>
                        @endif
                    @else
                        <x-ui.badge size="sm" color="red">{{ __('Failed') }}</x-ui.badge>
                    @endif
                </li>
            @empty
                <li class="py-4 text-center text-sm text-ui-muted">{{ __('No posts yet.') }}</li>
            @endforelse
        </ul>
    </x-ui.card>
</div>
