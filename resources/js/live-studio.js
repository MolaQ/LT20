/**
 * Studio na żywo (08.12.2026, strona /na-zywo/studio, App\Support\LiveFeed).
 *
 * Plansze rozgrywek zmieniają się same (pasek postępu, pauza, przewijanie w lewo i w prawo: przyciski, strzałki
 * na klawiaturze, przesunięcie palcem). Dane z plików live/*.json, które serwer WWW podaje bez PHP: co 15 sekund
 * mały state.json, a pliki rozgrywek dopiero po zmianie wersji. Nic nie jest przebudowywane od nowa: wiersze tabeli
 * przesuwają się na nowe miejsce (transform), zmieniony wynik świeci raz, powiadomienia pokazują się tylko po zmianach.
 *
 * Personalizacja: zalogowany widzi swoje rozgrywki (mine) i dowolne dodane, niezalogowany „topowe” i dodane (wybór
 * w pamięci przeglądarki). Zdarzenie z udziałem gracza przełącza od razu na jego planszę. Przeglądarka pamięta ostatnio
 * widziane zdarzenie, więc po powrocie karta „Od Twojego ostatniego zerknięcia” streszcza, co się zmieniło.
 *
 * options: me (id gracza albo null), mine (id rozgrywek gracza), duration (ms jednej planszy).
 */
const PICK_KEY = 'studio-competitions';
const SEEN_KEY = 'studio-seen';
const ROW = 44;
const MAX_ROWS = 12;
const MAX_FIXTURES = 12;

const load = (key, fallback) => {
    try {
        const value = JSON.parse(localStorage.getItem(key) ?? 'null');
        return value ?? fallback;
    } catch (e) {
        return fallback;
    }
};

const save = (key, value) => {
    try {
        localStorage.setItem(key, JSON.stringify(value));
    } catch (e) {
        // Bez pamięci przeglądarki wybór działa do odświeżenia strony.
    }
};

export function registerLiveStudio() {
    document.addEventListener('alpine:init', () => {
        // Pasek „Na żywo” na stronie głównej: state.json co 20 sekund, ostatnie 3 zdarzenia (najpierw gracza).
        window.Alpine.data('liveStrip', (options = {}) => ({
            me: options.me ?? null,
            state: null,
            version: null,
            events: [],
            now: Date.now(),
            timer: null,
            init() {
                this.poll();
            },
            destroy() {
                clearTimeout(this.timer);
            },
            async poll() {
                this.now = Date.now();
                if (!document.hidden) {
                    try {
                        const res = await fetch(`/live/state.json?t=${Math.floor(Date.now() / 10000)}`, { cache: 'no-store' });
                        const state = await res.json();
                        if (state.live && state.v !== this.version) {
                            const files = await Promise.all((state.competitions ?? []).slice(0, 12).map((c) => fetch(c.file, { cache: 'force-cache' }).then((r) => r.json()).catch(() => null)));
                            const all = files.filter(Boolean).flatMap((f) => f.events ?? []);
                            const unique = [...new Map(all.map((e) => [e.id, e])).values()]
                                .map((e) => ({ ...e, mine: this.me !== null && (e.users ?? []).includes(this.me) }))
                                .sort((a, b) => Number(b.mine) - Number(a.mine) || b.id - a.id);
                            this.events = unique.slice(0, 3);
                        }
                        this.version = state.v;
                        this.state = state;
                    } catch (e) {
                        // Bez sieci zostaje ostatni stan.
                    }
                }
                this.timer = setTimeout(() => this.poll(), 20000);
            },
            minute() {
                const clock = this.state?.matchday?.clock;
                if (!clock) {
                    return '';
                }
                const minute = clock.base + Math.floor(Math.max(0, this.now / 1000 - clock.from) / 60);
                return minute > clock.cap ? `${clock.cap}+${minute - clock.cap}'` : `${minute}'`;
            },
        }));

        window.Alpine.data('liveStudio', (options = {}) => ({
            me: options.me ?? null,
            mine: options.mine ?? [],
            duration: options.duration ?? 20000,
            state: null,
            version: null,
            boards: {},
            picked: null,
            index: 0,
            elapsed: 0,
            paused: false,
            offline: false,
            settings: false,
            fullscreen: false,
            toasts: [],
            more: 0,
            queued: {},
            digest: null,
            flash: {},
            seen: 0,
            hiddenAt: null,
            wakeLock: null,
            touchX: null,
            timers: [],
            now: Date.now(),

            init() {
                // Zalogowany: wybór z konta (ten sam na każdym urządzeniu), gość: z pamięci przeglądarki.
                this.picked = this.me ? (options.picks ?? null) : load(PICK_KEY, null);
                this.seen = Number(load(SEEN_KEY, 0)) || 0;
                this.poll();
                this.timers.push(setInterval(() => this.tick(), 250));
                this.onKey = (e) => this.key(e);
                this.onVisible = () => this.visibility();
                this.onFullscreen = () => (this.fullscreen = Boolean(document.fullscreenElement));
                window.addEventListener('keydown', this.onKey);
                document.addEventListener('visibilitychange', this.onVisible);
                document.addEventListener('fullscreenchange', this.onFullscreen);
            },

            destroy() {
                this.timers.forEach((t) => clearInterval(t));
                clearTimeout(this.pollTimer);
                window.removeEventListener('keydown', this.onKey);
                document.removeEventListener('visibilitychange', this.onVisible);
                document.removeEventListener('fullscreenchange', this.onFullscreen);
                this.wakeLock?.release?.();
            },

            /* ---------- dane ---------- */

            async poll() {
                let delay = 15000;
                if (!document.hidden) {
                    try {
                        const res = await fetch(`/live/state.json?t=${Math.floor(Date.now() / 10000)}`, { cache: 'no-store' });
                        const state = await res.json();
                        this.offline = false;
                        if (state.v !== this.version) {
                            await this.loadBoards(state);
                            this.version = state.v;
                        }
                        this.state = state;
                    } catch (e) {
                        this.offline = true;
                        delay = 30000;
                    }
                }
                this.pollTimer = setTimeout(() => this.poll(), delay);
            },

            async loadBoards(state) {
                const wanted = (state.competitions ?? []).filter((c) => this.isPicked(c, state));
                const fresh = {};
                await Promise.all(wanted.map(async (c) => {
                    try {
                        const res = await fetch(c.file, { cache: 'force-cache' });
                        fresh[c.id] = await res.json();
                    } catch (e) {
                        if (this.boards[c.id]) {
                            fresh[c.id] = this.boards[c.id];
                        }
                    }
                }));
                const first = this.version === null;
                const current = this.current?.id;
                Object.values(fresh).forEach((board) => this.markChanges(board));
                this.boards = fresh;
                if (current && this.order.includes(current)) {
                    this.index = this.order.indexOf(current);
                } else if (this.index >= this.order.length) {
                    this.index = 0;
                }
                const events = Object.values(fresh).flatMap((b) => b.events ?? []);
                const unique = [...new Map(events.map((e) => [e.id, e])).values()].sort((a, b) => a.id - b.id);
                if (first) {
                    this.showDigest(unique);
                } else {
                    this.announce(unique);
                }
            },

            // Wynik pojedynku inny niż przy poprzednim pobraniu: świeci raz (flash), bez przebudowy planszy.
            markChanges(board) {
                const before = this.boards[board.id];
                if (!before) {
                    return;
                }
                const old = new Map((before.fixtures ?? []).map((f) => [f.id, `${f.home.goals}:${f.away.goals}`]));
                (board.fixtures ?? []).forEach((f) => {
                    if (old.has(f.id) && old.get(f.id) !== `${f.home.goals}:${f.away.goals}`) {
                        this.flash[f.id] = Date.now();
                    }
                });
            },

            isPicked(competition, state = this.state) {
                if (Array.isArray(this.picked)) {
                    return this.picked.includes(competition.id);
                }
                return this.me ? this.mine.includes(competition.id) : competition.top;
            },

            toggle(id) {
                const all = (this.state?.competitions ?? []).filter((c) => this.isPicked(c)).map((c) => c.id);
                this.picked = all.includes(id) ? all.filter((x) => x !== id) : [...all, id];
                this.storePicks();
                this.version = null;
                this.loadBoards(this.state).then(() => (this.version = this.state?.v ?? null));
            },

            resetPicks() {
                this.picked = null;
                this.storePicks();
                this.version = null;
                this.loadBoards(this.state).then(() => (this.version = this.state?.v ?? null));
            },

            storePicks() {
                if (this.me) {
                    this.$wire.savePicks(this.picked).catch?.(() => {});
                } else {
                    save(PICK_KEY, this.picked);
                }
            },

            get order() {
                // Kolejność: najpierw rozgrywki gracza, potem reszta jak w state.json.
                const ids = (this.state?.competitions ?? []).map((c) => c.id).filter((id) => this.boards[id]);
                return [...ids.filter((id) => this.mine.includes(id)), ...ids.filter((id) => !this.mine.includes(id))];
            },

            get current() {
                return this.boards[this.order[this.index]] ?? null;
            },

            get live() {
                return Boolean(this.state?.live);
            },

            /* ---------- rotacja ---------- */

            tick() {
                this.now = Date.now();
                if (this.paused || this.settings || document.hidden || this.order.length < 2) {
                    return;
                }
                this.elapsed += 250;
                if (this.elapsed >= this.duration) {
                    this.go(this.index + 1);
                }
            },

            go(i) {
                const n = this.order.length;
                if (n === 0) {
                    return;
                }
                this.index = ((i % n) + n) % n;
                this.elapsed = 0;
                this.releaseQueued();
            },

            togglePause() {
                this.paused = !this.paused;
            },

            key(e) {
                if (e.target.closest?.('input, textarea, select')) {
                    return;
                }
                if (e.key === 'ArrowRight') {
                    this.go(this.index + 1);
                } else if (e.key === 'ArrowLeft') {
                    this.go(this.index - 1);
                } else if (e.key === ' ') {
                    e.preventDefault();
                    this.togglePause();
                } else if (e.key === 'f' || e.key === 'F') {
                    this.toggleFullscreen();
                }
            },

            touchStart(e) {
                this.touchX = e.touches[0].clientX;
            },

            touchEnd(e) {
                if (this.touchX === null) {
                    return;
                }
                const dx = e.changedTouches[0].clientX - this.touchX;
                this.touchX = null;
                if (Math.abs(dx) > 60) {
                    this.go(this.index + (dx < 0 ? 1 : -1));
                }
            },

            get progress() {
                return this.order.length < 2 ? 100 : Math.min(100, (this.elapsed / this.duration) * 100);
            },

            /* ---------- pełny ekran i wygaszanie ---------- */

            get canFullscreen() {
                return Boolean(document.fullscreenEnabled);
            },

            async toggleFullscreen() {
                try {
                    if (document.fullscreenElement) {
                        await document.exitFullscreen();
                    } else if (document.fullscreenEnabled) {
                        await this.$root.requestFullscreen();
                    }
                } catch (e) {
                    // Przeglądarka odmówiła: zostaje zwykły widok.
                }
                this.keepAwake();
            },

            // Ekran bez wygaszania (także na iPhonie, gdzie nie ma pełnego ekranu w przeglądarce).
            async keepAwake() {
                try {
                    if ('wakeLock' in navigator && !this.wakeLock) {
                        this.wakeLock = await navigator.wakeLock.request('screen');
                        this.wakeLock.addEventListener?.('release', () => (this.wakeLock = null));
                    }
                } catch (e) {
                    this.wakeLock = null;
                }
            },

            visibility() {
                if (document.hidden) {
                    this.hiddenAt = Date.now();
                    return;
                }
                if (this.hiddenAt && Date.now() - this.hiddenAt > 120000) {
                    // Powrót po dłuższej chwili: streszczenie od ostatniego zerknięcia.
                    const events = Object.values(this.boards).flatMap((b) => b.events ?? []);
                    this.showDigest([...new Map(events.map((e) => [e.id, e])).values()].sort((a, b) => a.id - b.id));
                }
                this.hiddenAt = null;
                if (this.wakeLock === null && this.fullscreen) {
                    this.keepAwake();
                }
            },

            /* ---------- powiadomienia ---------- */

            mineEvent(e) {
                return this.me !== null && (e.users ?? []).includes(this.me);
            },

            announce(events) {
                const fresh = events.filter((e) => e.id > this.seen);
                if (fresh.length === 0) {
                    return;
                }
                this.remember(fresh[fresh.length - 1].id);
                const myEvent = [...fresh].reverse().find((e) => this.mineEvent(e) && e.competition !== null);
                if (myEvent && this.order.includes(myEvent.competition)) {
                    this.go(this.order.indexOf(myEvent.competition));
                }
                const here = this.current?.id;
                const now = fresh.filter((e) => e.competition === null || e.competition === here);
                fresh.filter((e) => e.competition !== null && e.competition !== here).forEach((e) => {
                    (this.queued[e.competition] ??= []).push(e);
                });
                this.push(now);
            },

            // Zdarzenia innych rozgrywek czekają, aż przyjdzie ich plansza.
            releaseQueued() {
                const id = this.current?.id;
                if (id && this.queued[id]?.length) {
                    const list = this.queued[id];
                    delete this.queued[id];
                    this.push(list);
                }
            },

            push(list) {
                if (list.length === 0) {
                    return;
                }
                const sorted = [...list].sort((a, b) => Number(this.mineEvent(b)) - Number(this.mineEvent(a)) || b.id - a.id);
                const shown = sorted.slice(0, 3);
                this.more = Math.max(0, sorted.length - shown.length);
                shown.forEach((e, i) => {
                    const toast = { ...e, key: `${e.id}-${Date.now()}`, mine: this.mineEvent(e) };
                    setTimeout(() => {
                        this.toasts = [toast, ...this.toasts].slice(0, 3);
                        setTimeout(() => (this.toasts = this.toasts.filter((t) => t.key !== toast.key)), 9000);
                    }, i * 700);
                });
                if (this.more > 0) {
                    setTimeout(() => (this.more = 0), 9000);
                }
            },

            remember(id) {
                if (id > this.seen) {
                    this.seen = id;
                    save(SEEN_KEY, id);
                }
            },

            showDigest(events) {
                const fresh = events.filter((e) => e.id > this.seen);
                if (fresh.length > 0) {
                    const mineFirst = [...fresh].sort((a, b) => Number(this.mineEvent(b)) - Number(this.mineEvent(a)) || b.id - a.id);
                    const minutes = Math.max(1, Math.round((Date.now() / 1000 - fresh[0].at) / 60));
                    this.digest = { minutes, items: mineFirst.slice(0, 5), more: Math.max(0, fresh.length - 5) };
                    this.remember(fresh[fresh.length - 1].id);
                } else if (events.length > 0) {
                    this.remember(events[events.length - 1].id);
                }
            },

            icon(e) {
                return { goal: '⚽', lech_goal: '⚽', opponent_goal: '🥅', bonus_lost: '🛡️' }[e.type] ?? '•';
            },

            /* ---------- plansza ---------- */

            // Wiersze tabeli: najwyżej MAX_ROWS (czołówka i okolice drużyny gracza), każdy z pozycją do przesunięcia.
            rows(board) {
                const table = board?.table ?? [];
                let list = table;
                if (table.length > MAX_ROWS) {
                    const mineAt = table.findIndex((r) => r.user === this.me);
                    if (mineAt >= MAX_ROWS - 1) {
                        list = [...table.slice(0, MAX_ROWS - 3), ...table.slice(mineAt - 1, mineAt + 2)];
                    } else {
                        list = table.slice(0, MAX_ROWS);
                    }
                }
                return list.map((r, i) => ({ ...r, y: i * ROW }));
            },

            // Pojedynki: gdy mieszczą się wszystkie (do MAX_FIXTURES, np. puchary europejskie), wszystkie w kolejności
            // z kolejki. W dużym pucharze i lidze: 11 pojedynków, w których coś się zmieniło (gol albo stracony bonus),
            // plus pojedynek zalogowanego gracza, a gdy gracz nie gra, 12. Kolejność od góry tabeli (według lepiej
            // ustawionej drużyny pary), w pucharze od najwyżej rozstawionych.
            fixtures(board) {
                const all = board?.fixtures ?? [];
                if (all.length <= MAX_FIXTURES) {
                    return all;
                }
                const place = new Map((board.table ?? []).map((r) => [r.entry, r.place]));
                const of = (side) => (board.table ? place.get(side.entry) : side.seed) ?? 9999;
                const rank = (fx) => Math.min(of(fx.home), of(fx.away));
                const changed = (fx) => fx.home.goals + fx.away.goals > 0
                    || fx.home.attack_lost || fx.home.defense_lost || fx.away.attack_lost || fx.away.defense_lost;
                const own = all.find((fx) => this.isMe(fx.home) || this.isMe(fx.away)) ?? null;
                // Najpierw pojedynki ze zmianą, wolne miejsca (np. na początku meczu) dopełniają najwyżej ustawione bez zmian.
                const ranked = all
                    .map((fx, i) => ({ fx, i }))
                    .filter(({ fx }) => fx !== own)
                    .sort((a, b) => rank(a.fx) - rank(b.fx) || a.i - b.i);
                const picked = [...ranked.filter(({ fx }) => changed(fx)), ...ranked.filter(({ fx }) => !changed(fx))]
                    .slice(0, own ? MAX_FIXTURES - 1 : MAX_FIXTURES)
                    .sort((a, b) => rank(a.fx) - rank(b.fx) || a.i - b.i)
                    .map(({ fx }) => fx);

                return own ? [...picked, own] : picked;
            },

            hiddenFixtures(board) {
                return Math.max(0, (board?.fixtures ?? []).length - this.fixtures(board).length);
            },

            tableHeight(board) {
                return `${this.rows(board).length * ROW}px`;
            },

            move(row) {
                return row.before ? row.before - row.place : 0;
            },

            isMe(side) {
                return this.me !== null && side?.user === this.me;
            },

            flashing(fixture) {
                return Boolean(this.flash[fixture.id] && this.now - this.flash[fixture.id] < 4000);
            },

            minute() {
                const clock = this.state?.matchday?.clock;
                if (!clock) {
                    return '';
                }
                const minute = clock.base + Math.floor(Math.max(0, this.now / 1000 - clock.from) / 60);
                return minute > clock.cap ? `${clock.cap}+${minute - clock.cap}'` : `${minute}'`;
            },
        }));
    });
}
