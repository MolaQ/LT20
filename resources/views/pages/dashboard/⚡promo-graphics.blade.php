<?php

use App\Enums\League;
use App\Support\CompetitionColors;
use App\Support\PromoStats;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Grafiki promocyjne gry (Promocja → Grafiki promocyjne, 09.12.2026): stałe grafiki reklamujące LechTYPERA w czterech
 * formatach (4:5, 1:1, 9:16, 1.91:1) z liczbami z gry (App\Support\PromoStats). Pozyskanie nowych graczy: „Jeden typ,
 * cztery rozgrywki”, „Od podwórka do Ekstraklasy”, „Wybierz zawodników”, karuzela „Jak grać” (5 slajdów),
 * „Przegrasz z botem?”, studio na żywo i „Sezon trwa” oraz „Nowość: sparingi”. Aktywizacja: „Twoja drużyna czeka na typ” i „Pula sparingów”.
 * Zapowiedź z typami kibiców, wyścig o nagrody, mokre szmaty i odznaki są w grafikach i podsumowaniu kolejki,
 * a grafiki gracza (mój typ, moja kolejka, zaproszenie) na jego stronach. Obrazki robi przycisk udostępniania.
 */
new class extends Component
{
    #[Url(except: 'post')]
    public string $fmt = 'post';

    public function mount(): void
    {
        $this->fmt = in_array($this->fmt, ['post', 'square', 'story', 'wide'], true) ? $this->fmt : 'post';
    }

    public function render(): View
    {
        return $this->view()->title(__('Promo graphics'));
    }

    /** Następny sezon i jego start (kampania przed sezonem, App\Support\SeasonLaunch). */
    #[Computed]
    public function launch(): array
    {
        $season = \App\Support\SeasonLaunch::next();

        return [
            'season' => $season,
            'at' => \App\Support\SeasonLaunch::startsAt($season),
            'recipients' => $season ? \App\Support\SeasonLaunch::recipients()->count() : 0,
        ];
    }

    /** Mail „nowy sezon startuje” do wszystkich graczy (raz na sezon). */
    public function sendSeasonInvite(): void
    {
        $season = \App\Support\SeasonLaunch::next();
        abort_unless($season, 404);
        if ($season->invite_mail_at !== null) {
            $this->dispatch('ui-toast', variant: 'warning', text: __('The invitation for this season was already sent.'));

            return;
        }
        $sent = \App\Support\SeasonLaunch::invite($season);
        unset($this->launch);
        $this->dispatch('ui-toast', variant: 'success', text: trans_choice('{1} Sent :count email.|[2,4] Sent :count emails.|[5,*] Sent :count emails.', $sent, ['count' => $sent]));
    }

    /** @return array<string, mixed> */
    #[Computed]
    public function stats(): array
    {
        return PromoStats::all();
    }
}; ?>

@php
    $stats = $this->stats;
    $site = parse_url((string) config('app.url'), PHP_URL_HOST) ?: config('app.name');
    $hashtag = config('club.hashtag') ? ' #' . config('club.hashtag') : '';
    $tile = function (string $key): string {
        $c = CompetitionColors::for($key);

        return 'background: linear-gradient(135deg, ' . $c['bg1'] . ', ' . $c['bg2'] . '); color: ' . $c['ink'] . '; box-shadow: inset 0 0 0 1.5px ' . $c['accent'] . '55';
    };
    $formats = ['post' => __('Post 4:5'), 'square' => __('Square 1:1'), 'story' => __('Story 9:16'), 'wide' => __('Link 1.91:1')];
    $next = $stats['next'];
    $opponent = $next?->opponent ?: __('Rival');
    $num = fn (int $n) => number_format($n, 0, ',', ' ');
@endphp

<div class="flex w-full flex-col gap-6" x-data="{ fmt: $wire.entangle('fmt').live }">
    <x-admin-graphics-tabs />
    <x-admin-hero :title="__('Promo graphics')" icon="megaphone"
        :subtitle="__('Graphics that advertise the game to people who do not play yet, with live numbers from the game. Choose the format, download the image and copy the post text.')">
        <div class="inline-flex flex-wrap rounded-xl bg-white/10 p-1 text-sm font-semibold" role="group" aria-label="{{ __('Format') }}">
            @foreach ($formats as $key => $label)
                <button type="button" class="rounded-lg px-3 py-1.5 transition" :class="fmt === '{{ $key }}' ? 'bg-white text-(--club-deep)' : 'text-white/80'" @click="fmt = '{{ $key }}'">{{ $label }}</button>
            @endforeach
        </div>
    </x-admin-hero>

    {{-- Kampania przed nowym sezonem (15.12.2026): grafika z odliczaniem i jednorazowy mail do wszystkich graczy --}}
    @php $launch = $this->launch; @endphp
    @if ($launch['season'])
        <section class="space-y-3">
            <x-ui.heading size="lg" level="2">{{ __('Before :season', ['season' => $launch['season']->title]) }}</x-ui.heading>
            <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-4">
                <div class="flex flex-col gap-3 rounded-xl border border-ui-line bg-ui-surface p-4 text-sm">
                    <p class="font-semibold">{{ __('Season campaign') }}</p>
                    @if ($launch['at'])
                        <p>{{ __('First match: :date', ['date' => $launch['at']->translatedFormat('l, j F, H:i')]) }}</p>
                        <p class="text-ui-muted">{{ __('The countdown shows on the home page :days days before the start.', ['days' => \App\Support\SeasonLaunch::COUNTDOWN_DAYS]) }}</p>
                    @else
                        <p class="text-ui-muted">{{ __('Set the date of the first matchday of the new season: then the countdown and the graphic appear.') }}</p>
                    @endif
                    <div class="mt-auto space-y-2 border-t border-ui-line pt-3">
                        @if ($launch['season']->invite_mail_at)
                            <p class="flex items-center gap-1.5 text-good"><x-ui.icon name="check-circle" variant="micro" /> {{ __('Invitation sent :date', ['date' => $launch['season']->invite_mail_at->format('d.m.Y H:i')]) }}</p>
                        @else
                            <p class="text-ui-muted">{{ __('One email to all players (also those who stopped playing): the start date, the invitation and their invite link. Once per season.') }}</p>
                            <x-ui.btn size="sm" variant="primary" icon="envelope" wire:click="sendSeasonInvite"
                                wire:confirm="{{ __('Send the new season email to :count players?', ['count' => $launch['recipients']]) }}">{{ __('Send to :count players', ['count' => $launch['recipients']]) }}</x-ui.btn>
                        @endif
                    </div>
                </div>

                @if ($launch['at'])
                    @php $daysLeft = max(0, (int) ceil(now()->diffInHours($launch['at'], false) / 24)); @endphp
                    <x-graphic-card :title="__(':season starts', ['season' => $launch['season']->title])" :when="__('Before the season')"
                        :text="__(':season of :game_name starts on :date. New leagues, cups and duels with fans. Join for free at :site', ['season' => $launch['season']->title, 'date' => $launch['at']->translatedFormat('j F'), 'site' => $site]) . $hashtag">
                        <x-promo-frame :tag="__('New season')" :cta="__('Join now')">
                            <x-slot:title>{{ $launch['season']->title }}<br><em>{{ __('starts soon.') }}</em></x-slot:title>
                            <div class="flex flex-col items-center gap-1 text-center">
                                <div class="pg-poster text-7xl leading-none text-amber-300">{{ $daysLeft }}</div>
                                <div class="text-[12px] font-bold uppercase tracking-widest text-white/85">{{ trans_choice('{1} day left|[2,4] days left|[5,*] days left', $daysLeft) }}</div>
                                <div class="mt-2 rounded-full bg-white/12 px-3 py-1 text-[11px] font-bold ring-1 ring-white/20">{{ $launch['at']->translatedFormat('l, j F, H:i') }}</div>
                            </div>
                            <p class="mt-3 text-center text-[12px] leading-snug text-white/85" data-wide-hide>{{ __('New leagues, promotions, Puchar Polski and the European cups. Everyone starts again.') }}</p>
                        </x-promo-frame>
                    </x-graphic-card>
                @endif
            </div>
        </section>
    @endif

    {{-- Nowi gracze --}}
    <section class="space-y-3">
        <x-ui.heading size="lg" level="2">{{ __('For new players') }}</x-ui.heading>
        <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-4">

            {{-- A1. Jeden typ, cztery rozgrywki --}}
            <x-graphic-card :title="__('One tip. Five matches.')" :when="__('Always')"
                :text="__('You tip the score of Lech\'s match and that one tip plays your five matches in four competitions at once: the league, Puchar Polski, the European cups and Liga Legend. Free at :site.', ['site' => $site]) . $hashtag">
                <x-promo-frame :tag="__('How it works')">
                    <x-slot:title>{{ __('One tip.') }}<br><em>{{ __('Five matches.') }}</em></x-slot:title>
                    <div class="flex flex-col items-center gap-2.5">
                        <div class="flex items-center gap-2 rounded-xl bg-white px-3 py-1.5 text-[#0b2f74] shadow-lg" data-wide-hide>
                            <span class="text-[9px] font-bold uppercase leading-tight tracking-wider">{{ __('Your tip') }}<br>{{ __('on Lech') }}</span>
                            <span class="pg-poster text-3xl leading-none">2 : 1</span>
                        </div>
                        <div class="grid w-full grid-cols-2 gap-1.5">
                            {{-- 09.12.2026: w kolejce gracz ma 5 meczów: liga, Puchar Polski, puchar europejski i 2 w Lidze Legend --}}
                            @foreach (['league_1' => [__('League'), 1], 'cup' => ['Puchar Polski', 1], 'champions' => [__('European cups'), 1], 'legends' => ['Liga Legend', 2]] as $key => [$label, $matches])
                                <div class="rounded-lg px-2 py-1.5 text-center leading-tight" style="{{ $tile($key) }}">
                                    <div class="text-[13px] font-extrabold">{{ $label }}</div>
                                    <div class="text-[10px] font-bold uppercase tracking-wider opacity-80">{{ trans_choice(':n match|:n matches', $matches, ['n' => $matches]) }}</div>
                                </div>
                            @endforeach
                        </div>
                        <p class="text-center text-[12px] leading-snug text-white/85" data-tall-only>{{ __('One score of Lech\'s match plays your five matches in four competitions at once.') }}</p>
                    </div>
                </x-promo-frame>
            </x-graphic-card>

            {{-- A2. Od podwórka do Ekstraklasy: piramida 11 lig w barwach rozgrywek --}}
            <x-graphic-card :title="__('From the backyard to Ekstraklasa')" :when="__('Always')"
                :text="__('You start in Liga podwórkowa. 11 levels of leagues, promotion and relegation every season. How many seasons to Ekstraklasa? :site', ['site' => $site]) . $hashtag">
                <x-promo-frame :tag="__('11 leagues')">
                    <x-slot:title>{{ __('From the backyard') }}<br><em>{{ __('to Ekstraklasa') }}</em></x-slot:title>
                    <div class="promo-ladder flex flex-col items-center">
                        @foreach (League::cases() as $i => $league)
                            <div class="promo-rung flex items-center justify-center truncate rounded font-bold" style="width: {{ 34 + $i * 6.6 }}%; {{ $tile('league_' . $league->value) }}">{{ $league->label() }}</div>
                        @endforeach
                    </div>
                    <p class="mt-2 text-center text-[12px] leading-snug text-white/85" data-tall-only>{{ __('Everyone starts in Liga podwórkowa. How many seasons will it take you?') }}</p>
                </x-promo-frame>
            </x-graphic-card>

            {{-- A3. Skąd biorą się gole (09.12.2026, zamiast boiska): atak (typ + piłkarze + pytania ataku) minus obrona rywala --}}
            @php
                $maxPlayers = \App\Support\Designation::value('max_players');
                $goalRows = [
                    ['+', __('Your tip'), __('up to 3 for the result, difference and exact score'), '2', 'bg-emerald-500'],
                    ['+', __('Your Lech players'), trans_choice('goals and assists of up to :n player|goals and assists of up to :n players', $maxPlayers, ['n' => $maxPlayers]), '1', 'bg-emerald-500'],
                    ['+', __('Attack questions'), __('yes or no about the match'), '1', 'bg-emerald-500'],
                    ['−', __('Rival\'s defence'), __('clean sheets of his players and defence questions'), '2', 'bg-red-500'],
                ];
            @endphp
            <x-graphic-card :title="__('Where do the goals come from?')" :when="__('Always')"
                :text="__('In LechTYPER your team scores with your tip, the goals and assists of your Lech players and the attack questions. The rival defends with clean sheets and defence questions. Check it at :site.', ['site' => $site]) . $hashtag">
                <x-promo-frame :tag="__('Rules')">
                    <x-slot:title>{{ __('Where do') }} <em>{{ __('the goals come from?') }}</em></x-slot:title>
                    <div class="space-y-1.5">
                        @foreach ($goalRows as [$sign, $label, $hint, $value, $color])
                            <div class="flex items-center gap-2 rounded-xl bg-white/10 px-2 py-1.5 ring-1 ring-white/15">
                                <span class="grid size-6 shrink-0 place-items-center rounded-full text-base font-black {{ $color }}">{{ $sign }}</span>
                                <span class="min-w-0 flex-1 leading-tight">
                                    <span class="block text-[13px] font-extrabold">{{ $label }}</span>
                                    <span class="block truncate text-[10px] text-white/70" data-wide-hide>{{ $hint }}</span>
                                </span>
                                <span class="pg-poster shrink-0 text-2xl leading-none">{{ $value }}</span>
                            </div>
                        @endforeach
                        <div class="flex items-center gap-2 rounded-xl bg-amber-400 px-2 py-1.5 text-[#0b2f74]">
                            <span class="grid size-6 shrink-0 place-items-center rounded-full bg-[#0b2f74] text-base font-black text-amber-400">=</span>
                            <span class="flex-1 text-[13px] font-black uppercase">{{ __('Goals of your team') }}</span>
                            <span class="pg-poster shrink-0 text-2xl leading-none">2</span>
                        </div>
                    </div>
                    <p class="mt-2 text-center text-[12px] leading-snug text-white/85" data-tall-only>{{ __('Every match of your team ends with a real score. Example numbers.') }}</p>
                </x-promo-frame>
            </x-graphic-card>

            {{-- A5. Mokre szmaty (09.12.2026): kibicowskie „oberwać mokrą szmatą” = przegrać wygrany mecz; tu: przegrać z botem --}}
            <x-graphic-card :title="__('Wet rags')" :when="__('Always')"
                :text="__('Losing to a bot is like losing a won match: you get hit with a wet rag. After the matchday everyone sees you in the wet rags gallery. :site', ['site' => $site]) . $hashtag"
                :badge="__('This season bots beat players :n times.', ['n' => $stats['bot_wins']])">
                <x-promo-frame :tag="__('Wet rags')">
                    <x-slot:title>{{ __('Will you get hit') }}<br><em>{{ __('with a wet rag?') }}</em></x-slot:title>
                    <div class="flex items-center justify-center gap-4">
                        {{-- Lecąca mokra szmata: ścierka z kroplami, linie ruchu i „PLASK!” --}}
                        <svg viewBox="0 0 120 120" class="size-28 shrink-0 -rotate-12 drop-shadow-lg" aria-hidden="true">
                            <path d="M2 40 H22 M0 54 H20 M4 68 H22" stroke="#e5e7eb" stroke-width="3" stroke-linecap="round" opacity="0.7"/>
                            <text x="70" y="14" text-anchor="middle" font-size="15" font-weight="900" fill="#fbbf24" font-style="italic">PLASK!</text>
                            <path d="M30 20 Q60 26 90 20 L94 74 Q88 82 80 76 Q74 90 64 80 Q56 92 48 80 Q38 88 34 76 Q26 80 26 72 Z" fill="#9ca3af" stroke="#6b7280" stroke-width="2"/>
                            <path d="M36 34 Q60 40 84 34 M38 50 Q60 56 86 50 M36 64 Q58 70 86 64" fill="none" stroke="#6b7280" stroke-width="1.5" opacity="0.7"/>
                            <path d="M42 92 q3 6 0 9 q-3 -3 0 -9 Z M64 96 q3 6 0 9 q-3 -3 0 -9 Z M82 88 q3 6 0 9 q-3 -3 0 -9 Z M54 106 q3 6 0 9 q-3 -3 0 -9 Z" fill="#60a5fa"/>
                        </svg>
                        <div class="min-w-0 space-y-1.5">
                            <div class="flex items-center gap-1.5">
                                <span class="grid size-9 place-items-center rounded-xl bg-white/15 ring-1 ring-white/40"><x-ui.icon name="user" class="size-5" /></span>
                                <span class="pg-poster rounded-lg bg-white px-2 text-xl leading-tight text-[#0b2f74]">0:2</span>
                                <span class="grid size-9 place-items-center rounded-xl bg-amber-400 text-[#0b2f74] ring-1 ring-white/40"><x-ui.icon name="cpu-chip" class="size-5" /></span>
                            </div>
                            <p class="text-[12px] font-semibold leading-snug">{{ __('Lose a won match to a bot and after the matchday you land in the wet rags gallery.') }}</p>
                        </div>
                    </div>
                    @if ($stats['bot_wins'] > 0)
                        <div class="mt-3 rounded-xl bg-black/25 px-3 py-2 text-center text-[12px] leading-snug" data-wide-hide>
                            {{ trans_choice('This season players got hit with a wet rag :n time.|This season players got hit with a wet rag :n times.', $stats['bot_wins'], ['n' => $stats['bot_wins']]) }}
                        </div>
                    @endif
                </x-promo-frame>
            </x-graphic-card>

            {{-- A7. Studio na żywo: prawdziwe pojedynki ostatniej kolejki --}}
            @php
                $duelsTitle = $stats['duels'] > 0 ? trans_choice(':n duel|:n duels', $stats['duels'], ['n' => $num($stats['duels'])]) : __('all your games');
            @endphp
            <x-graphic-card :title="__('Live studio')" :when="__('Before the match')"
                :text="__('One goal by Lech changes :duels at once. Watch it live in the studio at :site.', ['duels' => $duelsTitle, 'site' => $site]) . $hashtag"
                :badge="$stats['sample'] === [] ? __('No played duels yet: the board shows only the headline.') : __('Duels of the last played matchday.')">
                <x-promo-frame :tag="__('Live')">
                    <x-slot:title>{{ __('A Lech goal changes') }} <em>{{ $duelsTitle }}</em> {{ __('at once') }}</x-slot:title>
                    <div class="rounded-xl bg-black/30 p-2 ring-1 ring-white/15">
                        <div class="mb-1.5 flex items-center justify-between text-[10px] font-black uppercase tracking-widest">
                            <span class="flex items-center gap-1.5"><span class="size-2 animate-pulse rounded-full bg-red-500"></span>{{ __('Live') }}</span>
                            <span class="text-amber-300">{{ __('Goal for Lech!') }}</span>
                        </div>
                        <div class="space-y-1" data-fit-list>
                            @foreach ($stats['sample'] as $i => $duel)
                                <div class="flex items-center gap-1.5 rounded-md bg-white/10 px-1.5 py-1 text-[11px]">
                                    <span class="h-4 w-1 shrink-0 rounded-full" style="background: {{ CompetitionColors::for($duel['competition'])['bg2'] }}"></span>
                                    <span class="min-w-0 flex-1 truncate">{{ $duel['home'] }}</span>
                                    <span class="shrink-0 rounded bg-white px-1 font-black tabular-nums text-[#0b2f74]">{{ $duel['score'] }}</span>
                                    <span class="min-w-0 flex-1 truncate text-right">{{ $duel['away'] }}</span>
                                    <span @class(['shrink-0 text-[10px] font-black', 'text-emerald-300' => $i % 2 === 0, 'text-red-300' => $i % 2 === 1])>{{ $i % 2 === 0 ? '▲' : '▼' }}</span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </x-promo-frame>
            </x-graphic-card>

            {{-- A8. Sezon trwa: dołącz teraz --}}
            <x-graphic-card :title="__('The season is on')" :when="__('Always')"
                :text="__('It is not too late! :players players already tip. New players start in Liga podwórkowa and play from the next matchday. :site', ['players' => $num($stats['players']), 'site' => $site]) . $hashtag">
                <x-promo-frame :tag="$stats['season'] ? __('Season :n', ['n' => $stats['season']]) : null" :cta="__('Join now')">
                    <x-slot:title>{{ __('The season is on.') }}<br><em>{{ __('Join now.') }}</em></x-slot:title>
                    <div class="grid grid-cols-3 gap-1.5 text-center">
                        @foreach ([[$num($stats['players']), __('players')], [$num($stats['competitions']), __('competitions')], [$stats['matchdays'] > 0 ? min($stats['played'] + 1, $stats['matchdays']) . '/' . $stats['matchdays'] : '–', __('matchday')]] as [$value, $label])
                            <div class="rounded-xl bg-white/12 px-1 py-2 ring-1 ring-white/20">
                                <div class="pg-poster text-3xl leading-none text-amber-300">{{ $value }}</div>
                                <div class="mt-1 text-[10px] font-bold uppercase tracking-wider text-white/80">{{ $label }}</div>
                            </div>
                        @endforeach
                    </div>
                    <p class="mt-3 text-center text-[12px] leading-snug text-white/85" data-wide-hide>{{ __('New players start in Liga podwórkowa and play from the next matchday.') }}</p>
                </x-promo-frame>
            </x-graphic-card>

            {{-- A9. Nowość: sparingi (11.12.2026): zapowiedź funkcji dla wszystkich, także tych, którzy jeszcze nie grają --}}
            @php
                $friendlyPoints = [
                    ['calendar-days', __('Up to 4 matches in a matchday')],
                    ['bolt', __('Rival matched automatically')],
                    ['arrow-trending-up', __('Players gain only experience')],
                ];
            @endphp
            <x-graphic-card :title="__('New: friendlies')" :when="__('Always')"
                :text="__('New in LechTYPER: friendlies! Join the friendly pool, get a rival automatically and play up to 4 matches in a matchday. Friendlies give your players experience and do not count for the awards. :site', ['site' => $site]) . $hashtag">
                <x-promo-frame :tag="__('New feature')" :cta="__('Join the pool')">
                    <x-slot:title>{{ __('New:') }} <em>{{ __('friendlies') }}</em></x-slot:title>
                    <div class="rounded-xl bg-white p-2.5 text-[#0b2f74] shadow-lg">
                        <div class="text-center text-[10px] font-black uppercase tracking-widest text-[#0b2f74]/70">{{ __('Friendly') }}</div>
                        <div class="mt-1 flex items-center justify-center gap-2">
                            <span class="grid size-9 place-items-center rounded-xl bg-[#0b2f74] text-white"><x-ui.icon name="user" class="size-5" /></span>
                            <span class="pg-poster text-2xl leading-none">2:1</span>
                            <span class="grid size-9 place-items-center rounded-xl bg-amber-400"><x-ui.icon name="user-group" class="size-5" /></span>
                        </div>
                    </div>
                    <div class="mt-2 space-y-1.5" data-wide-hide>
                        @foreach ($friendlyPoints as [$icon, $label])
                            <div class="flex items-center gap-2 rounded-xl bg-white/10 px-2 py-1.5 text-[12px] font-bold ring-1 ring-white/15">
                                <x-ui.icon :name="$icon" class="size-4 shrink-0 text-amber-300" />
                                <span class="min-w-0 truncate">{{ $label }}</span>
                            </div>
                        @endforeach
                    </div>
                </x-promo-frame>
            </x-graphic-card>
        </div>
    </section>

    {{-- A4. Karuzela „Jak grać” (5 slajdów) --}}
    <section class="space-y-3">
        <div>
            <x-ui.heading size="lg" level="2">{{ __('Carousel: how to play') }}</x-ui.heading>
            <x-ui.text class="text-sm">{{ __('Five slides for one post (best as 4:5). Download them in order and add them to one post.') }}</x-ui.text>
        </div>
        @php
            $phone = 'promo-phone mx-auto flex flex-col gap-1.5 rounded-[22px] border-4 border-white/85 bg-[#0a1430] p-2.5 shadow-2xl';
            $slides = [
                1 => [__('How to play LechTYPER?'), __('4 steps')],
                2 => [__('Sign up.'), __('It is free.')],
                3 => [__('Tip the score'), __('of Lech\'s match')],
                4 => [__('Yes or no?'), __('And your players.')],
                5 => [__('Watch your games'), __('live')],
            ];
        @endphp
        <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-5">
            @foreach ($slides as $n => [$line1, $line2])
                <x-graphic-card :title="__('Slide :n of 5', ['n' => $n])" :when="__('Carousel')"
                    :text="$n === 1 ? __('How to play LechTYPER? 4 steps, 30 seconds. Free at :site.', ['site' => $site]) . $hashtag : ''">
                    <x-promo-frame :tag="$n . '/5'" :cta="$n === 5 ? __('Play for free') : __('Swipe')">
                        <x-slot:title>{{ $line1 }} <em>{{ $line2 }}</em></x-slot:title>
                        @if ($n === 1)
                            <ol class="space-y-1.5" data-fit-list>
                                @foreach ([__('Sign up for free'), __('Tip the score of Lech\'s match'), __('Answer yes/no questions and pick players'), __('Watch your games settle live')] as $i => $step)
                                    <li class="flex items-center gap-2 rounded-xl bg-white/12 px-2.5 py-2 text-[13px] font-bold ring-1 ring-white/15">
                                        <span class="pg-poster grid size-7 shrink-0 place-items-center rounded-full bg-amber-400 text-lg text-[#0b2f74]">{{ $i + 1 }}</span>{{ $step }}
                                    </li>
                                @endforeach
                            </ol>
                        @elseif ($n === 2)
                            <div class="{{ $phone }}">
                                <x-app-logo-icon class="mx-auto mt-2 size-10" />
                                <div class="mt-2 h-6 rounded-md bg-white/15 px-2 text-[9px] leading-6 text-white/60">{{ __('Team name') }}</div>
                                <div class="h-6 rounded-md bg-white/15 px-2 text-[9px] leading-6 text-white/60">E-mail</div>
                                <div class="mt-auto rounded-md bg-amber-400 py-1.5 text-center text-[10px] font-black uppercase text-[#0b2f74]">{{ __('Sign up') }}</div>
                            </div>
                        @elseif ($n === 3)
                            <div class="{{ $phone }} justify-center">
                                <div class="text-center text-[9px] font-bold uppercase tracking-wider text-white/60">{{ $next ? __('Matchday :n', ['n' => $next->number]) : __('Your tip') }}</div>
                                @foreach ([config('club.short_name'), $opponent] as $i => $team)
                                    <div class="flex items-center gap-2">
                                        <span class="min-w-0 flex-1 truncate text-[12px] font-extrabold">{{ $team }}</span>
                                        <span class="pg-poster grid h-9 w-8 place-items-center rounded-lg bg-white text-2xl text-[#0b2f74]">{{ $i === 0 ? 2 : 1 }}</span>
                                    </div>
                                @endforeach
                                <div class="mt-1 rounded-md bg-amber-400 py-1 text-center text-[10px] font-black uppercase text-[#0b2f74]">{{ __('Save the tip') }}</div>
                            </div>
                        @elseif ($n === 4)
                            <div class="{{ $phone }} justify-center">
                                <div class="rounded-md bg-white/10 p-1.5 text-[10px] font-semibold leading-tight">{{ __('Will Lech score in the first half?') }}</div>
                                <div class="grid grid-cols-2 gap-1 text-center text-[10px] font-black">
                                    <span class="rounded-md bg-emerald-500 py-1">{{ __('YES') }}</span>
                                    <span class="rounded-md bg-white/15 py-1">{{ __('NO') }}</span>
                                </div>
                                <div class="mt-1 flex flex-wrap gap-1">
                                    @foreach ([9, 10, 7, 4, 1] as $no)
                                        <span class="rounded-full bg-white px-1.5 py-0.5 text-[9px] font-black text-[#0b2f74]">#{{ $no }}</span>
                                    @endforeach
                                </div>
                            </div>
                        @else
                            <div class="{{ $phone }}">
                                <div class="flex items-center gap-1 text-[9px] font-black uppercase tracking-widest"><span class="size-1.5 rounded-full bg-red-500"></span>{{ __('Live') }}</div>
                                @foreach ([['2:1', '▲', 'text-emerald-300'], ['1:1', '=', 'text-white/60'], ['3:0', '▲', 'text-emerald-300'], ['0:1', '▼', 'text-red-300']] as [$score, $arrow, $color])
                                    <div class="flex items-center gap-1 rounded bg-white/10 px-1.5 py-1 text-[10px]">
                                        <span class="h-2 flex-1 rounded-full bg-white/25"></span>
                                        <span class="rounded bg-white px-1 font-black text-[#0b2f74]">{{ $score }}</span>
                                        <span class="h-2 flex-1 rounded-full bg-white/25"></span>
                                        <span class="{{ $color }} font-black">{{ $arrow }}</span>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </x-promo-frame>
                </x-graphic-card>
            @endforeach
        </div>
    </section>

    {{-- Karuzela „Poradnik dla nowych graczy” (15.12.2026, 8 slajdów) --}}
    @include('partials.onboarding-carousel')

    {{-- Obecni gracze --}}
    <section class="space-y-3">
        <x-ui.heading size="lg" level="2">{{ __('For current players') }}</x-ui.heading>
        <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-4">
            {{-- B7. Twoja drużyna czeka na typ (bez walkowerów: brak typu to brak szans, a 5 kolejek bez typu oddaje drużynę botowi) --}}
            <x-graphic-card :title="__('Your team is waiting for a tip')" :when="__('Match day')"
                :text="($next ? __(':fixture, :when. Your team is waiting for your tip until kick-off at :site.', ['fixture' => $next->fixture, 'when' => $next->kickoff_at?->translatedFormat('l, j F, H:i'), 'site' => $site]) : __('Your team is waiting for your tip at :site.', ['site' => $site])) . $hashtag"
                :badge="$next ? '' : __('No upcoming matchday with a kick-off time yet.')">
                <x-promo-frame :tag="__('Reminder')" :cta="__('Tip now')">
                    <x-slot:title>{{ __('Your team') }} <em>{{ __('is waiting for a tip') }}</em></x-slot:title>
                    <div class="rounded-xl bg-white p-3 text-center text-[#0b2f74] shadow-lg">
                        <div class="text-[10px] font-bold uppercase tracking-widest text-[#0b2f74]/70">{{ $next ? ($next->competitionLabel() ?? __('Matchday :n', ['n' => $next->number])) : __('Next match') }}</div>
                        <div class="pg-poster mt-1 text-xl leading-tight">{{ $next?->fixture ?? config('club.short_name') }}</div>
                        @if ($next?->kickoff_at)
                            <div class="mt-1 text-[12px] font-bold">{{ $next->kickoff_at->translatedFormat('l, j F · H:i') }}</div>
                        @endif
                    </div>
                    <p class="mt-3 text-center text-[12px] leading-snug text-white/85" data-wide-hide>{{ __('Tipping is open until kick-off. 5 matchdays without a tip and a bot takes over your team.') }}</p>
                </x-promo-frame>
            </x-graphic-card>

            {{-- B8. Pula sparingów (11.12.2026): do 4 meczów w kolejce, automatyczna akceptacja, bot po rozliczeniu poprzedniej kolejki (16.12.2026) --}}
            @php
                $poolRows = [
                    ['1', __('Join the friendly pool'), __('on the Friendlies page, one click')],
                    ['2', __('Challenges accepted for you'), __('and a rival at once in every matchday')],
                    ['3', __('No rival in the pool?'), __('you play the best free bot')],
                    ['4', __('Your players gain only experience'), __('it can help in cup matches')],
                ];
            @endphp
            <x-graphic-card :title="__('Friendly pool')" :when="__('Always')"
                :text="__('Only in the league? Join the friendly pool in LechTYPER: challenges are accepted for you, you get a rival at once and play up to 4 matches in a matchday. Your Lech players gain experience. :site', ['site' => $site]) . $hashtag">
                <x-promo-frame :tag="__('Friendlies')" :cta="__('Join the pool')">
                    <x-slot:title>{{ __('Up to 4 matches') }}<br><em>{{ __('every matchday') }}</em></x-slot:title>
                    <div class="space-y-1.5">
                        @foreach ($poolRows as [$step, $label, $hint])
                            <div class="flex items-center gap-2 rounded-xl bg-white/10 px-2 py-1.5 ring-1 ring-white/15">
                                <span class="grid size-6 shrink-0 place-items-center rounded-full bg-amber-400 text-[13px] font-black text-[#0b2f74]">{{ $step }}</span>
                                <span class="min-w-0 flex-1 leading-tight">
                                    <span class="block text-[13px] font-extrabold">{{ $label }}</span>
                                    <span class="block truncate text-[10px] text-white/70" data-wide-hide>{{ $hint }}</span>
                                </span>
                            </div>
                        @endforeach
                    </div>
                </x-promo-frame>
            </x-graphic-card>

            <x-ui.card class="space-y-2 self-start">
                <x-ui.heading size="sm">{{ __('More graphics elsewhere') }}</x-ui.heading>
                <ul class="list-disc space-y-1 ps-5 text-sm">
                    <li><a href="{{ route('dashboard.matchday-graphics') }}" wire:navigate class="font-semibold text-club hover:underline">{{ __('Matchday graphics') }}</a>: {{ __('preview, how the fans tip, questions.') }}</li>
                    <li><a href="{{ route('dashboard.matchday-summary') }}" wire:navigate class="font-semibold text-club hover:underline">{{ __('Matchday summary') }}</a>: {{ __('race for the awards, wet rags, badges of the matchday.') }}</li>
                    <li>{{ __('Players share their own graphics: my tip (tips page), my matchday (my games) and the invitation (support page).') }}</li>
                </ul>
            </x-ui.card>
        </div>
    </section>
</div>
