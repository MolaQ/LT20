{{--
    Karuzela „Poradnik dla nowych graczy” (Promocja → Grafiki promocyjne, 15.12.2026): osiem slajdów 4:5, które
    tłumaczą całą grę: drużyna i herb, typ, skład, pytania (atak albo obrona), pojedynek, pięć meczów w kolejce
    i studio na żywo. Zasady jak w poradniku /jak-grac (pages/⚡howto), liczby z ustawień gry. Te same slajdy
    są podstawą filmiku na sociale. Zmienne ze strony: $site, $hashtag, $tile (kafelek w barwach rozgrywek).
--}}
@php
    $maxPlayers = \App\Support\Designation::value('max_players');
    $perSet = \App\Support\Questions::PER_SET;
    $phone = 'promo-phone mx-auto flex w-full max-w-[13rem] flex-col gap-1.5 rounded-[22px] border-4 border-white/85 bg-[#0a1430] p-2.5 shadow-2xl';
    // Stałe przykładowe herby (te same przy każdym wczytaniu, więc grafiki się nie zmieniają).
    mt_srand(2026);
    $crests = [\App\Support\Crests::random(), \App\Support\Crests::random(), \App\Support\Crests::random()];
    mt_srand();
    $attack = 'background: var(--q-attack, #16a34a)';
    $defence = 'background: var(--q-defense, #2563eb)';
    $slides = [
        1 => [__('New to the game?'), __('Here is how it works.')],
        2 => [__('Your team.'), __('Your crest.')],
        3 => [__('Tip the score'), __('of the club\'s match')],
        4 => [__('Pick your players.'), __('Up to :n.', ['n' => $maxPlayers])],
        5 => [__('Yes or no?'), __('Attack or defence.')],
        6 => [__('Your duel.'), __('Attack minus defence.')],
        7 => [__('Five matches'), __('every matchday.')],
        8 => [__('Watch it live.'), __('Join for free.')],
    ];
    $total = count($slides);
@endphp

{{--
    Filmik (15.12.2026, resources/js/carousel-video.js): te same slajdy jako film 9:16 albo 16:9, nagrywany w przeglądarce.
--}}
<section class="space-y-3" x-data="carouselVideo(@js([
    'brand' => $site,
    'cta' => $site . ' · ' . __('Play for free'),
    'file' => 'jak-grac',
    'capturing' => __('Preparing slide :n of :total…'),
    'recording' => __('Recording the video, do not switch the tab…'),
    'ready' => __('Ready. Download the video and add music in the app.'),
    'readyWebm' => __('Ready (WebM). TikTok and YouTube accept it; for Instagram convert it to MP4 or use Chrome.'),
    'unsupported' => __('This browser cannot record a video. Use Chrome or Edge on a computer.'),
    'error' => __('The video could not be made. Try again or use Chrome.'),
]))">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <x-ui.heading size="lg" level="2">{{ __('Carousel: guide for new players') }}</x-ui.heading>
            <x-ui.text class="text-sm">{{ __('Eight slides that explain the whole game: team and crest, tip, squad, questions, duel, competitions and live studio. Post them together, best as 4:5.') }}</x-ui.text>
        </div>
        <div class="flex flex-wrap gap-2">
            <x-ui.button size="sm" class="w-auto!" x-on:click="make('story')" ::disabled="busy"><x-ui.icon name="play" variant="micro" /> {{ __('Video 9:16') }}</x-ui.button>
            <x-ui.button size="sm" variant="ghost" class="w-auto!" x-on:click="make('wide')" ::disabled="busy"><x-ui.icon name="play" variant="micro" /> {{ __('Video 16:9') }}</x-ui.button>
        </div>
    </div>
    <div x-show="status || url" x-cloak class="flex flex-col gap-3 rounded-xl border border-ui-line bg-ui-surface p-3 sm:flex-row sm:items-center">
        <template x-if="url">
            <video :src="url" controls playsinline muted class="max-h-80 w-auto max-w-full rounded-lg bg-black"></video>
        </template>
        <div class="flex flex-col gap-2 text-sm">
            <p class="flex items-center gap-2"><x-ui.icon name="arrow-path" variant="micro" class="animate-spin" x-show="busy" /> <span x-text="status"></span></p>
            <a x-show="url && ! busy" :href="url" :download="file" class="inline-flex w-fit items-center gap-1.5 rounded-lg bg-(--club-deep) px-3 py-1.5 font-semibold text-white">
                <x-ui.icon name="arrow-down-tray" variant="micro" /> {{ __('Download the video') }}
            </a>
        </div>
    </div>
    <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-4">
        @foreach ($slides as $n => [$line1, $line2])
            <x-graphic-card :title="__('Guide :n of :total', ['n' => $n, 'total' => $total])" :when="__('Carousel')"
                :text="$n === 1 ? __('New to :game_name? Eight slides and you know how to play: team and crest, tip, squad, questions, duel, competitions and the live studio. Free at :site.', ['site' => $site]) . $hashtag : ''">
                <x-promo-frame :tag="$n . '/' . $total" :cta="$n === $total ? __('Play for free') : __('Swipe')">
                    <x-slot:title>{{ $line1 }} <em>{{ $line2 }}</em></x-slot:title>

                    @if ($n === 1)
                        {{-- Spis treści: siedem kroków --}}
                        <ol class="space-y-1" data-fit-list>
                            @foreach ([__('Team and crest'), __('Tip the score'), __('Squad'), __('Questions: attack or defence'), __('Your duel'), __('Five matches a matchday'), __('Live studio')] as $i => $step)
                                <li class="flex items-center gap-2 rounded-xl bg-white/12 px-2.5 py-1.5 text-[12px] font-bold ring-1 ring-white/15">
                                    <span class="pg-poster grid size-6 shrink-0 place-items-center rounded-full bg-amber-400 text-base text-[#0b2f74]">{{ $i + 2 }}</span>{{ $step }}
                                </li>
                            @endforeach
                        </ol>

                    @elseif ($n === 2)
                        {{-- Drużyna i herb: nazwa i trzy herby do wyboru --}}
                        <div class="{{ $phone }}">
                            <div class="h-6 rounded-md bg-white/15 px-2 text-[10px] font-bold leading-6">{{ __('Team name') }}</div>
                            <div class="mt-1 grid grid-cols-3 gap-1.5">
                                @foreach ($crests as $i => $spec)
                                    <div class="grid place-items-center rounded-lg p-1.5 {{ $i === 1 ? 'bg-amber-400/90 ring-2 ring-amber-300' : 'bg-white/10' }}">{!! \App\Support\Crest::svg($spec, 40) !!}</div>
                                @endforeach
                            </div>
                            <div class="mt-1 rounded-md bg-amber-400 py-1 text-center text-[10px] font-black uppercase text-[#0b2f74]">{{ __('Sign up') }}</div>
                        </div>
                        <p class="text-center text-[12px] leading-snug text-white/85" data-tall-only>{{ __('Sign up for free, name your team and pick colours and a crest. It shows in every table.') }}</p>

                    @elseif ($n === 3)
                        {{-- Typ i punkty: mecz kończy się 2:1 --}}
                        <div class="space-y-1">
                            <div class="text-center text-[10px] font-bold uppercase tracking-wider text-white/70">{{ __('The match ends 2:1') }}</div>
                            @foreach ([['2:1', 3, __('Exact score')], ['3:2', 2, __('Outcome and difference')], ['3:0', 1, __('Only the outcome')], ['1:1', 0, __('Miss')]] as [$score, $pts, $label])
                                <div class="flex items-center gap-2 rounded-xl bg-white/10 px-2 py-1 ring-1 ring-white/15">
                                    <span class="pg-poster rounded-md bg-white px-1.5 text-lg leading-tight text-[#0b2f74]">{{ $score }}</span>
                                    <span class="min-w-0 flex-1 truncate text-[12px] font-bold">{{ $label }}</span>
                                    <span class="pg-poster shrink-0 text-xl leading-none {{ $pts ? 'text-amber-300' : 'text-white/50' }}">{{ __(':n pts', ['n' => $pts]) }}</span>
                                </div>
                            @endforeach
                        </div>

                    @elseif ($n === 4)
                        {{-- Skład: zawodnicy dają atak (gole, asysty) i obronę (czyste konto) --}}
                        <div class="space-y-1.5">
                            <div class="flex flex-wrap justify-center gap-1">
                                @foreach ([1, 4, 5, 8, 10, 9] as $i => $no)
                                    @if ($i < $maxPlayers)
                                        <span class="pg-poster grid size-8 place-items-center rounded-full bg-white text-base text-[#0b2f74] shadow">{{ $no }}</span>
                                    @endif
                                @endforeach
                            </div>
                            @foreach ([['swords', __('Goal or assist: +1 attack'), $attack], ['shield', __('Clean sheet: +1 defence'), $defence], ['star', __('Every match adds experience'), 'background: #d97706']] as [$icon, $label, $style])
                                <div class="flex items-center gap-2 rounded-xl bg-white/10 px-2 py-1.5 text-[12px] font-bold ring-1 ring-white/15">
                                    <span class="grid size-6 shrink-0 place-items-center rounded-full" style="{{ $style }}"><x-ui.icon :name="$icon" variant="micro" class="size-4" /></span>{{ $label }}
                                </div>
                            @endforeach
                        </div>

                    @elseif ($n === 5)
                        {{-- Pytania tak/nie: trafienie w ataku albo w obronie --}}
                        <div class="space-y-1.5">
                            <div class="rounded-xl bg-white/10 p-2 text-[12px] font-semibold leading-tight ring-1 ring-white/15">
                                {{ __('Will Lech score in the first half?') }}
                                <div class="mt-1.5 grid grid-cols-2 gap-1 text-center text-[10px] font-black">
                                    <span class="rounded-md bg-emerald-500 py-1">{{ __('YES') }}</span>
                                    <span class="rounded-md bg-white/15 py-1">{{ __('NO') }}</span>
                                </div>
                            </div>
                            @foreach ([['swords', __('A hit in attack adds you a goal'), $attack], ['shield', __('A hit in defence takes one from your rival'), $defence]] as [$icon, $label, $style])
                                <div class="flex items-center gap-2 rounded-xl bg-white/10 px-2 py-1.5 text-[12px] font-bold ring-1 ring-white/15">
                                    <span class="grid size-6 shrink-0 place-items-center rounded-full" style="{{ $style }}"><x-ui.icon :name="$icon" variant="micro" class="size-4" /></span>{{ $label }}
                                </div>
                            @endforeach
                            <p class="text-center text-[11px] leading-snug text-white/80" data-tall-only>{{ trans_choice('Up to :n question per competition. One miss wipes the bonus of its side.|Up to :n questions per competition. One miss wipes the bonus of its side.', $perSet, ['n' => $perSet]) }}</p>
                        </div>

                    @elseif ($n === 6)
                        {{-- Pojedynek: punkty za typ + atak − obrona rywala --}}
                        <div class="space-y-1.5">
                            @foreach ([[__('You'), 3, 1, 1, 3], [__('Rival'), 2, 0, 1, 1]] as [$who, $tipPts, $att, $def, $goals])
                                <div class="flex items-center gap-2 rounded-xl bg-white/10 px-2 py-1.5 ring-1 ring-white/15">
                                    <span class="w-12 shrink-0 text-[12px] font-extrabold">{{ $who }}</span>
                                    <span class="min-w-0 flex-1 text-[10px] font-semibold leading-tight text-white/80">{{ $tipPts }} {{ __('tip') }} + {{ $att }} {{ __('attack') }} − {{ $def }} {{ __('rival defence') }}</span>
                                    <span class="pg-poster shrink-0 text-2xl leading-none">{{ $goals }}</span>
                                </div>
                            @endforeach
                            <div class="flex items-center justify-center gap-2 rounded-xl bg-amber-400 px-2 py-1.5 text-[#0b2f74]">
                                <span class="text-[12px] font-black uppercase">{{ __('Your win') }}</span>
                                <span class="pg-poster text-2xl leading-none">3 : 1</span>
                            </div>
                        </div>

                    @elseif ($n === 7)
                        {{-- Pięć meczów w kolejce: liga, Puchar Polski, puchar europejski i dwa w Lidze Legend --}}
                        <div class="space-y-2">
                            <div class="grid w-full grid-cols-2 gap-1.5">
                                @foreach (['league_1' => [__('League'), 1], 'cup' => ['Puchar Polski', 1], 'champions' => [__('European cups'), 1], 'legends' => ['Liga Legend', 2]] as $key => [$label, $matches])
                                    <div class="rounded-lg px-2 py-1.5 text-center leading-tight" style="{{ $tile($key) }}">
                                        <div class="text-[13px] font-extrabold">{{ $label }}</div>
                                        <div class="text-[10px] font-bold uppercase tracking-wider opacity-80">{{ trans_choice(':n match|:n matches', $matches, ['n' => $matches]) }}</div>
                                    </div>
                                @endforeach
                            </div>
                            <p class="text-center text-[12px] leading-snug text-white/85">{{ __('One tip plays them all. Results and tables are in the Results tab.') }}</p>
                        </div>

                    @else
                        {{-- Studio na żywo --}}
                        <div class="{{ $phone }}">
                            <div class="flex items-center gap-1 text-[9px] font-black uppercase tracking-widest"><span class="size-1.5 animate-pulse rounded-full bg-red-500"></span>{{ __('Live') }}</div>
                            @foreach ([['2:1', '▲', 'text-emerald-300'], ['1:1', '=', 'text-white/60'], ['3:0', '▲', 'text-emerald-300'], ['0:1', '▼', 'text-red-300']] as $i => [$score, $arrow, $color])
                                <div class="flex items-center gap-1 rounded bg-white/10 px-1.5 py-1 text-[10px]">
                                    <span class="shrink-0">{!! \App\Support\Crest::svg($crests[$i % 3], 14) !!}</span>
                                    <span class="h-2 flex-1 rounded-full bg-white/25"></span>
                                    <span class="rounded bg-white px-1 font-black text-[#0b2f74]">{{ $score }}</span>
                                    <span class="h-2 flex-1 rounded-full bg-white/25"></span>
                                    <span class="{{ $color }} font-black">{{ $arrow }}</span>
                                </div>
                            @endforeach
                        </div>
                        <p class="text-center text-[12px] leading-snug text-white/85" data-tall-only>{{ __('Your duels change with every goal of the club. Free, all season.') }}</p>
                    @endif
                </x-promo-frame>
            </x-graphic-card>
        @endforeach
    </div>
</section>
