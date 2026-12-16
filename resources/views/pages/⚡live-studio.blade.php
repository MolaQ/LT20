<?php

use App\Enums\MatchdayStatus;
use App\Models\CompetitionEntry;
use App\Models\Matchday;
use App\Models\Season;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Studio na żywo (08.12.2026): plansze rozgrywek zmieniają się same, z tabelą na żywo, pojedynkami i powiadomieniami
 * po zmianach (resources/js/live-studio.js). Strona rysuje się raz, a dane bierze z plików live/*.json
 * (App\Support\LiveFeed), więc oglądający nie obciążają serwera. Dla wszystkich, także niezalogowanych.
 */
new #[Layout('layouts::shell')] class extends Component {
    public function mount(): void
    {
        abort_unless(\App\Support\Modules::enabled(\App\Support\Modules::LIVE_STUDIO), 404);
    }

    public function render(): View
    {
        return $this->view()->title(__('Live studio'));
    }

    /** Rozgrywki zalogowanego gracza w bieżącym sezonie (domyślne plansze). @return list<int> */
    #[Computed]
    public function mine(): array
    {
        $season = Season::current();
        if (! auth()->check() || $season === null) {
            return [];
        }

        return CompetitionEntry::query()
            ->whereHas('seasonTeam', fn ($q) => $q->where('season_id', $season->id)->where('user_id', auth()->id()))
            ->pluck('competition_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /** Wybór rozgrywek z konta (null = domyślne): ten sam na telefonie i komputerze. @return list<int>|null */
    #[Computed]
    public function picks(): ?array
    {
        $picks = auth()->user()?->live_studio_picks;

        return is_array($picks) ? array_values(array_map('intval', $picks)) : null;
    }

    /** Zapis wyboru rozgrywek na koncie (null = domyślne). @param  array<int, mixed>|null  $ids */
    public function savePicks(?array $ids): void
    {
        $user = auth()->user();
        if ($user === null) {
            return;
        }
        $user->forceFill(['live_studio_picks' => $ids === null ? null : array_values(array_unique(array_map('intval', array_slice($ids, 0, 200))))])->save();
        $this->skipRender();
    }

    /** Najbliższy mecz, gdy teraz nic nie gra. */
    #[Computed]
    public function next(): ?Matchday
    {
        $season = Season::current();

        return $season ? Matchday::where('season_id', $season->id)->where('status', MatchdayStatus::Planned->value)
            ->where('kickoff_at', '>', now())->orderBy('kickoff_at')->first() : null;
    }
}; ?>

<div x-data="liveStudio({ me: @js(auth()->id()), mine: @js($this->mine), picks: @js($this->picks), duration: 20000 })"
    x-init="try { localStorage.setItem('lt-seen-studio', '1') } catch (e) {}"
    class="studio relative mx-auto w-full max-w-7xl"
    :class="fullscreen ? 'studio-full' : ''"
    @touchstart.passive="touchStart($event)" @touchend.passive="touchEnd($event)" data-no-swipe>

    {{-- Przed pierwszym pobraniem i gdy nic nie gra --}}
    <template x-if="state && !live">
        <div class="studio-card px-6 py-10 text-center">
            <p class="studio-eyebrow">{{ __('Live studio') }}</p>
            <p class="mt-2 font-display text-2xl font-bold">{{ __('No match is live right now') }}</p>
            <p class="mt-2 text-sm text-white/70">
                @if ($this->next)
                    {{ __('The studio comes alive at the first whistle: :match, :when.', ['match' => $this->next->fixture, 'when' => $this->next->kickoff_at?->timezone(config('app.timezone'))->translatedFormat('j F, H:i')]) }}
                @else
                    {{ __('The studio comes alive at the first whistle of the next matchday.') }}
                @endif
            </p>
        </div>
    </template>
    <template x-if="!state">
        <div class="studio-card px-6 py-10 text-center text-white/70">{{ __('Loading…') }}</div>
    </template>

    <template x-if="live">
        {{-- data-share-target: „Udostępnij” robi grafikę planszy (nagłówek, tabela i pojedynki), bez ustawień i powiadomień --}}
        <div class="studio-board space-y-3 pb-20" data-share-target>
            {{-- Nagłówek planszy w kolorach rozgrywek, wynik i minuta meczu Lecha --}}
            <div class="studio-top" :style="current ? `--s1: ${current.colors.bg1}; --s2: ${current.colors.bg2}; --sink: ${current.colors.ink}` : ''">
                <div class="min-w-0">
                    <p class="studio-eyebrow"><span class="live-dot mr-1.5 inline-block size-2 rounded-full bg-red-500 align-middle"></span>{{ __('Live') }} · <span x-text="`{{ __('Matchday') }} ${state.matchday.number}`"></span></p>
                    <p class="truncate font-display text-2xl font-bold sm:text-3xl" x-text="current ? current.name : '{{ __('Pick competitions') }}'"></p>
                </div>
                <div class="studio-score">
                    <div class="min-w-0">
                        <p class="truncate text-[11px] font-bold uppercase tracking-widest opacity-75" x-text="state.matchday.is_home ? `${clubName} – ${state.matchday.opponent}` : `${state.matchday.opponent} – ${clubName}`" x-data="{ clubName: @js(config('club.short_name')) }"></p>
                        <p class="font-display text-3xl font-bold tabular-nums sm:text-4xl" x-text="state.matchday.is_home ? `${state.matchday.score[0]}:${state.matchday.score[1]}` : `${state.matchday.score[1]}:${state.matchday.score[0]}`"></p>
                    </div>
                    <span class="rounded-lg bg-red-500 px-2 py-0.5 text-sm font-bold tabular-nums text-white" x-text="minute() || state.matchday.phase_label"></span>
                    <x-share-image :title="__('Live studio')" free />
                </div>
            </div>

            <p x-show="offline" x-cloak data-share-hide class="text-center text-xs font-semibold text-amber-300">{{ __('No connection, reconnecting… The last state stays on screen.') }}</p>

            {{-- Od ostatniego zerknięcia --}}
            <div x-show="digest" x-cloak x-transition.opacity.duration.400ms data-share-hide class="studio-card studio-digest">
                <div class="flex items-start justify-between gap-3">
                    <p class="studio-eyebrow" x-text="digest ? `{{ __('Since your last glance') }} · ${digest.minutes} min` : ''"></p>
                    <button type="button" class="studio-chip" @click="digest = null">{{ __('Close') }}</button>
                </div>
                <ul class="mt-2 space-y-1.5">
                    <template x-for="item in (digest ? digest.items : [])" :key="item.id">
                        <li class="flex gap-2 text-sm" :class="mineEvent(item) ? 'font-semibold' : 'text-white/80'">
                            <span x-text="icon(item)"></span>
                            <span><span x-text="item.title"></span><span x-show="item.text" class="text-white/60" x-text="` · ${item.text}`"></span></span>
                        </li>
                    </template>
                </ul>
                <p x-show="digest && digest.more" class="mt-1 text-xs text-white/60" x-text="digest ? `+${digest.more} {{ __('more changes') }}` : ''"></p>
            </div>

            <template x-if="!current">
                <div class="studio-card px-6 py-8 text-center text-white/70">{{ __('None of your competitions plays in this matchday. Add some in the settings below.') }}</div>
            </template>

            <template x-if="current">
                <div class="grid gap-3 lg:grid-cols-[1.05fr_1fr]" @click="if (!$event.target.closest('a, button')) togglePause()">
                    {{-- Tabela na żywo: wiersze przesuwają się na nowe miejsca --}}
                    <section class="studio-card" x-show="current.table">
                        <p class="studio-eyebrow mb-2 flex justify-between"><span>{{ __('Live table') }}</span><span class="hidden sm:inline">{{ __('M · goals · pts') }}</span></p>
                        <div class="relative" :style="`height: ${tableHeight(current)}`">
                            <template x-for="row in rows(current)" :key="row.entry">
                                <div class="studio-row" :class="row.user !== null && row.user === me ? 'studio-me' : ''" :style="`transform: translateY(${row.y}px)`">
                                    <span class="w-7 font-bold text-white/60 tabular-nums" x-text="row.place"></span>
                                    <span class="w-8 text-xs font-extrabold" :class="move(row) > 0 ? 'text-green-400' : (move(row) < 0 ? 'text-red-400' : '')"
                                        x-text="move(row) > 0 ? `▲${move(row)}` : (move(row) < 0 ? `▼${-move(row)}` : '')"></span>
                                    <span class="min-w-0 flex-1 truncate font-semibold">
                                        <span x-text="row.name"></span>
                                        <span x-show="row.live" class="ml-1 text-xs font-bold text-amber-300" x-text="row.live ? `● ${row.live[0]}:${row.live[1]}` : ''"></span>
                                    </span>
                                    <span class="hidden w-10 text-right text-white/60 tabular-nums sm:inline" x-text="row.played"></span>
                                    <span class="hidden w-16 text-right text-white/60 tabular-nums sm:inline" x-text="`${row.for}:${row.against}`"></span>
                                    <span class="w-10 text-right font-extrabold tabular-nums" x-text="row.points"></span>
                                </div>
                            </template>
                        </div>
                        <a x-show="current.url" :href="current.url" data-share-hide class="mt-2 inline-block text-xs font-semibold text-white/60 hover:text-white">{{ __('Full table') }} →</a>
                    </section>

                    {{-- Pojedynki kolejki --}}
                    <section class="studio-card" :class="current.table ? '' : 'lg:col-span-2'">
                        <p class="studio-eyebrow mb-2 flex justify-between"><span>{{ __('Duels of the matchday') }}</span><span x-text="minute() ? `{{ __('as of') }} ${minute()}` : state.matchday.phase_label"></span></p>
                        <div class="space-y-1">
                            <template x-for="fx in fixtures(current)" :key="fx.id">
                                <div class="studio-fx" :class="(isMe(fx.home) || isMe(fx.away)) ? 'studio-me' : ''">
                                    <span class="min-w-0 truncate text-right font-semibold">
                                        <span x-show="fx.home.attack_lost || fx.home.defense_lost" class="studio-tag" x-text="fx.home.attack_lost ? '{{ __('−att. bonus') }}' : '{{ __('−def. bonus') }}'"></span>
                                        <span x-text="fx.home.name"></span>
                                    </span>
                                    <span class="studio-goals" :class="flashing(fx) ? 'studio-flash' : ''" x-text="`${fx.home.goals}:${fx.away.goals}`"></span>
                                    <span class="min-w-0 truncate font-semibold">
                                        <span x-text="fx.away.name"></span>
                                        <span x-show="fx.away.attack_lost || fx.away.defense_lost" class="studio-tag" x-text="fx.away.attack_lost ? '{{ __('−att. bonus') }}' : '{{ __('−def. bonus') }}'"></span>
                                    </span>
                                </div>
                            </template>
                        </div>
                        <p x-show="hiddenFixtures(current) > 0" class="mt-2 flex justify-between gap-3 text-xs text-white/60">
                            <span x-text="`+${hiddenFixtures(current)} {{ __('more duels') }}`"></span>
                            <a x-show="current.url" :href="current.url" data-share-hide class="font-semibold hover:text-white">{{ __('All results') }} →</a>
                        </p>
                    </section>
                </div>
            </template>

            {{-- Ustawienia: wybór rozgrywek --}}
            <div x-show="settings" x-cloak x-transition.opacity data-share-hide class="studio-card">
                <div class="flex items-center justify-between gap-3">
                    <p class="studio-eyebrow">{{ __('Competitions on screen') }}</p>
                    <button type="button" class="studio-chip" @click="resetPicks()">{{ __('Default') }}</button>
                </div>
                <div class="mt-3 flex flex-wrap gap-2">
                    <template x-for="c in state.competitions" :key="c.id">
                        <button type="button" class="studio-chip" :class="isPicked(c) ? 'studio-chip-on' : ''" @click="toggle(c.id)">
                            <span class="mr-1.5 inline-block size-2 rounded-full" :style="`background: ${c.colors.bg2}`"></span><span x-text="c.name"></span>
                            <span x-show="mine.includes(c.id)" class="ml-1 opacity-60">★</span>
                        </button>
                    </template>
                </div>
                <p class="mt-2 text-xs text-white/60">
                    @auth
                        {{ __('The choice is saved on your account. ★ your competitions.') }}
                    @else
                        {{ __('The choice is kept in this browser. ★ your competitions.') }}
                    @endauth
                </p>
                @auth
                    <a href="{{ route('notifications.edit') }}" wire:navigate class="mt-2 inline-block text-xs font-semibold text-white/80 underline hover:text-white">🔔 {{ __('Push notifications about my duels (switch on in settings)') }}</a>
                @endauth
            </div>
        </div>
    </template>

    {{-- Powiadomienia po zmianach --}}
    <div class="studio-toasts" aria-live="polite">
        <template x-for="t in toasts" :key="t.key">
            <div class="studio-toast" :class="t.type === 'bonus_lost' ? 'studio-toast-bad' : ''" x-transition:enter="transition duration-500 ease-out" x-transition:enter-start="opacity-0 translate-y-3" x-transition:leave="transition duration-300" x-transition:leave-end="opacity-0">
                <span class="text-2xl leading-none" x-text="icon(t)"></span>
                <div class="min-w-0">
                    <p class="font-bold" x-text="t.title"></p>
                    <p x-show="t.text" class="text-sm text-slate-600" x-text="t.text"></p>
                    <p x-show="t.mine" class="mt-0.5 text-[11px] font-bold uppercase tracking-wide text-blue-700">{{ __('Your duel') }}</p>
                </div>
            </div>
        </template>
        <div x-show="more > 0" x-cloak class="studio-toast justify-center py-2 text-sm font-semibold" x-text="`+${more} {{ __('more changes') }}`"></div>
    </div>

    {{-- Pasek: plansze, postęp, pauza, przewijanie, pełny ekran --}}
    <div x-show="live" x-cloak class="studio-bar">
        <div class="studio-progress" :style="`width: ${progress}%; background: ${current ? current.colors.bg2 : '#60a5fa'}`"></div>
        <button type="button" class="studio-chip" @click="go(index - 1)" aria-label="{{ __('Previous') }}">‹</button>
        <div class="studio-chips flex min-w-0 flex-1 gap-1.5 overflow-x-auto [scrollbar-width:none]">
            <template x-for="(id, i) in order" :key="id">
                <button type="button" class="studio-chip shrink-0" :class="i === index ? 'studio-chip-on' : ''" @click="go(i)">
                    <span class="mr-1.5 inline-block size-2 rounded-full" :style="`background: ${boards[id].colors.bg2}`"></span><span x-text="boards[id].name"></span>
                    <span x-show="queued[id] && queued[id].length" class="ml-1 rounded-full bg-amber-400 px-1.5 text-[11px] font-bold text-black" x-text="queued[id] ? queued[id].length : ''"></span>
                </button>
            </template>
        </div>
        <button type="button" class="studio-chip" @click="go(index + 1)" aria-label="{{ __('Next') }}">›</button>
        <button type="button" class="studio-chip" @click="togglePause()" x-text="paused ? '▶ {{ __('Play') }}' : '⏸ {{ __('Pause') }}'"></button>
                <button type="button" class="studio-chip" @click="toggleFullscreen()" x-text="canFullscreen ? (fullscreen ? '{{ __('Exit full screen') }}' : '⛶ {{ __('Full screen') }}') : (wakeLock ? '☀ {{ __('Screen stays on') }}' : '☀ {{ __('Keep screen on') }}')"></button>
        <button type="button" class="studio-chip" @click="settings = !settings">⚙</button>
    </div>
</div>
