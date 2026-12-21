{{--
    Panel admina w wyglądzie 2.0 (bez Flux): boczne menu (na telefonie wysuwane), treść, dymki i okno potwierdzenia skorupy.
    Menu według tego, jak często się czego używa (02.12.2026): dzień meczowy, sezon, gracze, treści i marketing, ustawienia gry,
    system. Grupy zwijane (stan w przeglądarce), szukanie w menu i Ctrl+K. Kalendarz Lecha to zakładka „Kolejek”, lista kontrolna jest na pulpicie.
--}}
@php
    $user = auth()->user();

    // Co widać w grupach menu (pusta grupa się nie pokazuje).
    $canSeasons = $user->can(\App\Enums\Permission::SeasonList->value);
    $canRoles = $user->hasRole('Admin');
    $canRequests = $user->can(\App\Enums\Permission::TeamChangeName->value);
    $canLogs = $user->can(\App\Enums\Permission::LogView->value);
    $canNews = $user->can(\App\Enums\Permission::NewsCreate->value);
    $canX = \App\Support\XAccounts::canVerify($user);
    $messages = $canRoles ? \App\Support\Messages::unreadForAdmin() + \App\Support\DirectMessages::openReports() : 0;
    $requests = $canRequests ? \App\Models\TeamNameChangeRequest::pending()->count() : 0;

    // Powiadomienia (pilne i ostrzeżenia) jako plakietka przy Pulpicie.
    $alerts = $canSeasons ? \App\Support\AdminAlerts::count() : 0;

    // Pozycja: [ikona, trasa, etykieta, aktywna dla tras, plakietka, kolor plakietki, widoczna].
    $item = fn (string $icon, string $route, string $label, array $active = [], int $badge = 0, string $tone = 'amber', bool $show = true) => compact('icon', 'route', 'label', 'active', 'badge', 'tone', 'show');

    // Grupy według tego, jak często się ich używa (02.12.2026): dzień meczowy, sezon, gracze, treści, ustawienia gry, system.
    $groups = [
        ['matchday', __('Match day'), $canSeasons, [
            $item('sparkles', 'dashboard.matchday-wizard', __('Matchday wizard')),
            $item('flag', 'dashboard.results', __('Result and match report')),
            $item('question-mark-circle', 'dashboard.questions', __('Questions')),
            $item('check-badge', 'dashboard.tips', __('Tips overview')),
            $item('calendar', 'dashboard.matchdays', __('Matchdays'), ['dashboard.matchdays', 'dashboard.lech-calendar', 'dashboard.lech-match-report']),
        ]],
        ['season', __('Season'), $canSeasons, [
            $item('calendar-days', 'dashboard.seasons', __('Seasons')),
            $item('list-bullet', 'dashboard.season-teams', __('Team list')),
            $item('trophy', 'dashboard.competitions', __('Competitions')),
            $item('table-cells', 'dashboard.fixtures', __('Fixtures')),
            $item('globe-europe-africa', 'dashboard.european-qualification', __('European qualification')),
            $item('arrows-up-down', 'dashboard.next-season', __('Next season list')),
            $item('star', 'dashboard.hall-of-fame', __('Hall of Fame')),
        ]],
        ['players', __('Players'), $canRoles || $canRequests || $canSeasons || $canX, [
            $item('users', 'dashboard.users', __('Users'), show: $canRoles),
            $item('cpu-chip', 'dashboard.automats', __('Automats'), show: $canRoles),
            $item('hand-raised', 'dashboard.friendlies', __('Friendlies'), show: $canRoles),
            $item('user', 'dashboard.bots', __('Bots'), show: $canSeasons),
            $item('identification', 'dashboard.team-requests', __('Team requests'), badge: $requests, show: $canRequests),
            $item('envelope', 'dashboard.messages', __('Messages'), badge: $messages, show: $canRoles),
            $item('banknotes', 'dashboard.payments', __('Payments'), show: $canRoles),
            // Konta graczy na X (14.12.2026): Admin wpisuje login w Użytkownikach (kolumna X, 20.12.2026), osobna strona
            // tylko dla osób z samym uprawnieniem x-verify, które Użytkowników nie widzą.
            $item('link', 'dashboard.x-accounts', __('X accounts'), show: $canX && ! $canRoles),
        ]],
        ['content', __('Content and marketing'), $canNews || $canSeasons || $canRoles, [
            $item('newspaper', 'dashboard.news', __('News'), show: $canNews),
            // Grafiki i publikacje (06.12.2026): jedno miejsce z galerią i kolejką; osobne strony grafik tylko dla tych,
            // którzy nie widzą mediów (galeria wczytuje je w tle, więc trasy zostają).
            $item('megaphone', 'dashboard.social', __('Graphics and posts'), show: $canRoles),
            // Publikacja na X (11.12.2026): ręczna kolejka grafik po kolejce i promocji (App\Support\XQueue).
            $item('paper-airplane', 'dashboard.x-queue', __('Publishing on X'), show: $canRoles),
            $item('photo', 'dashboard.matchday-graphics', __('Matchday graphics'), show: $canSeasons && ! $canRoles),
            $item('star', 'dashboard.player-graphics', __('Player graphics'), show: $canSeasons && ! $canRoles),
            // Grafiki promocyjne (09.12.2026) dla wszystkich z sezonami: format (4:5, 1:1, 9:16, 1.91:1) wybiera się na stronie.
            $item('sparkles', 'dashboard.promo-graphics', __('Promo graphics'), show: $canSeasons),
            $item('document-text', 'dashboard.matchday-summary', __('Matchday summary'), show: $canSeasons),
            $item('megaphone', 'dashboard.sponsors', __('Sponsors'), show: $canSeasons),
            $item('photo', 'dashboard.banners', __('Partner banners'), show: $canSeasons),
            $item('book-open', 'dashboard.guide', __('Rules, FAQ and coffee'), show: $canNews),
        ]],
        ['game', __('Game settings'), $canSeasons, [
            $item('user-group', 'dashboard.designation-settings', __('Line-ups')),
            $item('squares-2x2', 'dashboard.modules', __('Modules')),
            $item('users', 'dashboard.lech-squad', __('Lech squad')),
            $item('fire', 'dashboard.rivals', __('Rivals')),
            // Herby drużyn (20.12.2026): wygląd gry, więc przy rywalach i kolorach rozgrywek.
            $item('shield-check', 'dashboard.crests', __('Team crests')),
            $item('swatch', 'dashboard.competition-colors', __('Competition colours')),
        ]],
        ['system', __('System'), $canRoles || $canLogs, [
            $item('chart-bar', 'dashboard.site-statistics', __('Visit statistics'), show: $canRoles),
            $item('bell', 'dashboard.notification-stats', __('Notification statistics'), show: $canRoles),
            $item('building-library', 'dashboard.club-settings', __('Club and brand'), show: $canRoles),
            $item('paint-brush', 'dashboard.site-colors', __('Site colours'), show: $canRoles),
            $item('wrench-screwdriver', 'dashboard.maintenance', __('Maintenance mode'), show: $canRoles),
            $item('arrow-up-tray', 'dashboard.site-update', __('Site update'), show: $canRoles),
            $item('shield-check', 'dashboard.roles', __('Roles and permissions'), show: $canRoles),
            $item('clipboard-document-list', 'dashboard.logs', __('Change log'), show: $canLogs),
        ]],
    ];

    $isActive = fn (array $i) => request()->routeIs(...($i['active'] ?: [$i['route']]));
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    @include('partials.head')
    @include('partials.club-theme')
</head>

<body class="min-h-screen bg-ui-bg font-sans text-ui-ink antialiased" x-data="{ nav: false, q: '', hit(words) { return ! this.q || words.includes(this.q.trim().toLowerCase()) } }" x-effect="window.uiScrollLock('panel-nav', nav)" @keydown.escape.window="nav = false"
    @keydown.window.ctrl.k.prevent="nav = window.innerWidth < 1024; $nextTick(() => $refs.panelSearch.focus())" @keydown.window.meta.k.prevent="nav = window.innerWidth < 1024; $nextTick(() => $refs.panelSearch.focus())">
    <x-maintenance-notice />

    @php
        // Menu boczne w granacie „Bułgarska nocą” (te same kolory co belki strony, z panelu „Kolory strony”).
        $link = fn (bool $active) => [
            'flex items-center gap-2.5 rounded-xl px-2.5 py-2.5 text-[15px] font-medium transition lg:py-2 lg:text-sm',
            $active ? 'bg-white/15 font-semibold text-white shadow-sm ring-1 ring-white/10' : 'text-white/70 hover:bg-white/10 hover:text-white',
        ];
        // Nazwa bieżącego działu do górnego paska (pozycja menu z aktywną trasą).
        $current = collect($groups)->flatMap(fn ($g) => $g[3])->first(fn ($i) => $i['show'] && $isActive($i));
        $currentLabel = $current['label'] ?? (request()->routeIs('dashboard.settings.*') ? __('Settings') : __('Dashboard'));
        $currentIcon = $current['icon'] ?? (request()->routeIs('dashboard.settings.*') ? 'cog' : 'home');
    @endphp

    {{-- Tło pod wysuniętym menu (telefon) --}}
    <div x-show="nav" x-cloak x-transition.opacity @click="nav = false" class="fixed inset-0 z-40 bg-black/45 lg:hidden"></div>

    <div class="lg:flex">
        <aside :class="nav ? 'translate-x-0' : '-translate-x-full rtl:translate-x-full'"
            style="background-image: linear-gradient(180deg, var(--theme-bar-from, #0b1f4d), var(--theme-bar-to, #061331) 70%, color-mix(in srgb, var(--theme-bar-to, #061331) 40%, #000)); color: #fff;"
            class="fixed inset-y-0 start-0 z-50 flex w-72 -translate-x-full flex-col gap-3 overflow-y-auto p-3 transition-transform duration-200 [scrollbar-width:thin] lg:sticky lg:top-0 lg:z-auto lg:h-screen lg:w-64 lg:translate-x-0">
            <div class="flex items-center justify-between px-1 pt-1">
                <x-lechtyper-logo :href="route('dashboard')" class="[&_.text-blue-500]:text-blue-300" />
                <button type="button" class="grid size-9 place-items-center rounded-xl text-white/70 hover:bg-white/10 lg:hidden" @click="nav = false" aria-label="{{ __('Close') }}">
                    <x-ui.icon name="x-mark" class="size-5" />
                </button>
            </div>

            {{-- Szukanie w menu panelu: wpisz kawałek nazwy, Enter otwiera pierwszą pasującą pozycję; Ctrl+K (⌘K) z każdego miejsca panelu. --}}
            <label class="relative block">
                <span class="sr-only">{{ __('Search the panel') }}</span>
                <x-ui.icon name="magnifying-glass" variant="mini" class="pointer-events-none absolute start-2.5 top-1/2 size-4 -translate-y-1/2 text-white/45" />
                <input x-ref="panelSearch" type="search" x-model="q" placeholder="{{ __('Search the panel') }}" autocomplete="off"
                    @keydown.enter.prevent="[...document.querySelectorAll('nav a[data-item]')].find((a) => a.offsetParent !== null)?.click()" @keydown.escape="q = ''"
                    class="w-full rounded-xl border border-white/10 bg-white/10 py-2 ps-8 pe-12 text-sm text-white placeholder:text-white/45 focus:border-white/30 focus:outline-none">
                <kbd class="pointer-events-none absolute end-2 top-1/2 hidden -translate-y-1/2 rounded border border-white/20 px-1 text-[11px] text-white/50 lg:block">Ctrl K</kbd>
            </label>

            <nav class="flex flex-col gap-1" aria-label="{{ __('Dashboard') }}">
                <a href="{{ route('dashboard') }}" wire:navigate x-show="! q" data-home @class($link(request()->routeIs('dashboard', 'dashboard.checklist')))>
                    <x-ui.icon name="home" class="size-5" />
                    <span class="flex-1">{{ __('Dashboard') }}</span>
                    @if ($alerts)<span class="rounded-full bg-bad px-1.5 text-xs font-bold text-white">{{ $alerts }}</span>@endif
                </a>

                @foreach ($groups as [$key, $heading, $visible, $items])
                    @continue(! $visible)
                    @php
                        $items = array_filter($items, fn ($i) => $i['show']);
                        $hasActive = collect($items)->contains(fn ($i) => $isActive($i));
                    @endphp
                    @continue($items === [])
                    {{-- Grupa zwijana; panel pamięta w przeglądarce, które grupy są otwarte. Grupa z bieżącą stroną zawsze otwarta. W trybie szukania widać tylko pasujące pozycje. --}}
                    @php $groupWords = array_map(fn ($i) => mb_strtolower($i['label'].' '.$heading), array_values($items)); @endphp
                    <div class="mt-1" x-data="{ key: @js($key), open: {{ $hasActive || $loop->first ? 'true' : 'false' }} }"
                        x-init="if (! {{ $hasActive ? 'true' : 'false' }}) { const saved = window.uiPanelGroups()[key]; if (saved !== undefined) open = saved }"
                        x-show="@js($groupWords).some((w) => hit(w))">
                        <button type="button" @click="open = ! open; window.uiPanelGroups(key, open)" x-show="! q" :aria-expanded="open"
                            class="flex w-full items-center justify-between rounded-lg px-2.5 py-1.5 text-[11px] font-semibold uppercase tracking-wider text-white/45 hover:text-white/80">
                            {{ $heading }}
                            <x-ui.icon name="chevron-down" variant="micro" class="size-3.5 transition" ::class="open && 'rotate-180'" />
                        </button>
                        <div x-show="open || q" class="mt-0.5 flex flex-col gap-0.5">
                            @foreach ($items as $i)
                                @php $words = mb_strtolower($i['label'].' '.$heading); @endphp
                                <a href="{{ route($i['route']) }}" wire:navigate @class($link($isActive($i))) data-item x-show="hit(@js($words))">
                                    <x-ui.icon :name="$i['icon']" class="size-5" />
                                    <span class="flex-1">{{ $i['label'] }}</span>
                                    @if ($i['badge'])<span class="rounded-full bg-gold-soft px-1.5 text-xs font-bold text-gold">{{ $i['badge'] }}</span>@endif
                                </a>
                            @endforeach
                        </div>
                    </div>
                @endforeach
                @php $allWords = collect($groups)->filter(fn ($g) => $g[2])->flatMap(fn ($g) => collect($g[3])->filter(fn ($i) => $i['show'])->map(fn ($i) => mb_strtolower($i['label'].' '.$g[1])))->values()->all(); @endphp
                <p x-show="q && ! @js($allWords).some((w) => hit(w))" x-cloak class="px-2.5 py-2 text-sm text-white/55">{{ __('Nothing found in the panel.') }}</p>
            </nav>

            <div class="mt-auto flex flex-col gap-1 border-t border-white/10 pt-3">
                <a href="{{ route('home') }}" @class($link(false))>
                    <x-ui.icon name="globe-alt" class="size-5" />{{ __('Public site') }}
                </a>
                <a href="{{ route('dashboard.settings.profile') }}" wire:navigate @class($link(request()->routeIs('dashboard.settings.*')))>
                    <x-ui.icon name="cog" class="size-5" />{{ __('Settings') }}
                </a>
                <div class="flex items-center gap-2.5 rounded-xl px-2.5 py-2">
                    <x-ui.avatar :name="$user->name" :initials="$user->initials()" size="sm" />
                    <div class="grid min-w-0 flex-1 text-sm leading-tight">
                        <span class="truncate font-semibold">{{ $user->name }}</span>
                        <span class="truncate text-xs text-white/55">{{ $user->email }}</span>
                    </div>
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit" class="grid size-8 place-items-center rounded-lg text-white/60 hover:bg-white/10 hover:text-white" data-test="logout-button"
                            title="{{ __('Log out') }}" aria-label="{{ __('Log out') }}">
                            <x-ui.icon name="arrow-right-start-on-rectangle" variant="mini" class="size-4" />
                        </button>
                    </form>
                </div>
            </div>
        </aside>

        <div class="min-w-0 flex-1">
            {{-- Pasek na telefonie (20.12.2026): menu, bieżący dział (jak na komputerze), szukanie w menu i plakietka powiadomień. --}}
            <header class="sticky top-0 z-30 flex items-center gap-2 border-b border-ui-line bg-ui-surface/95 px-3 py-2 backdrop-blur lg:hidden">
                <button type="button" class="relative grid size-10 shrink-0 place-items-center rounded-xl hover:bg-ui-raised" @click="nav = true" aria-label="{{ __('Menu') }}">
                    <x-ui.icon name="bars-2" class="size-5" />
                    @if ($alerts + $messages + $requests)<span class="absolute end-1.5 top-1.5 size-2.5 rounded-full bg-bad ring-2 ring-ui-surface"></span>@endif
                </button>
                <span class="grid size-8 shrink-0 place-items-center rounded-lg bg-club/10 text-club"><x-ui.icon :name="$currentIcon" variant="mini" class="size-4" /></span>
                <span class="min-w-0 flex-1 truncate font-semibold">{{ $currentLabel }}</span>
                <button type="button" class="grid size-10 shrink-0 place-items-center rounded-xl text-ui-muted hover:bg-ui-raised hover:text-ui-ink" @click="nav = true; $nextTick(() => $refs.panelSearch.focus())" aria-label="{{ __('Search the panel') }}">
                    <x-ui.icon name="magnifying-glass" class="size-5" />
                </button>
                <a href="{{ route('home') }}" class="grid size-10 shrink-0 place-items-center rounded-xl text-ui-muted hover:bg-ui-raised hover:text-ui-ink" aria-label="{{ __('Public site') }}" title="{{ __('Public site') }}">
                    <x-ui.icon name="globe-alt" class="size-5" />
                </a>
            </header>

            {{-- Górny pasek na komputerze: bieżący dział, strona publiczna, konto. --}}
            <div class="sticky top-0 z-30 hidden items-center gap-3 border-b border-ui-line bg-ui-bg/90 px-8 py-3 backdrop-blur lg:flex">
                <span class="grid size-8 place-items-center rounded-lg bg-club/10 text-club"><x-ui.icon :name="$currentIcon" variant="mini" class="size-4" /></span>
                <div class="min-w-0 flex-1 text-sm">
                    <span class="text-ui-muted">{{ __('Dashboard') }}</span>
                    <span class="mx-1 text-ui-muted" aria-hidden="true">/</span>
                    <span class="font-semibold">{{ $currentLabel }}</span>
                </div>
                <a href="{{ route('home') }}" class="inline-flex items-center gap-1.5 rounded-full border border-ui-line px-3 py-1.5 text-xs font-medium text-ui-muted transition hover:bg-ui-raised hover:text-ui-ink">
                    <x-ui.icon name="globe-alt" variant="micro" class="size-4" />{{ __('Public site') }}
                </a>
                <a href="{{ route('dashboard.settings.profile') }}" wire:navigate title="{{ $user->name }}">
                    <x-ui.avatar :name="$user->name" :initials="$user->initials()" size="sm" />
                </a>
            </div>

            <main class="mx-auto w-full max-w-7xl p-4 sm:p-6 lg:p-8">
                {{ $slot }}
            </main>
        </div>
    </div>

    <x-ui.toast />
    <x-ui.confirm />
</body>

</html>
