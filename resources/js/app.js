// Wygląd 2.0: komponenty Alpine (Alpine przychodzi z Livewire) dla skorupy aplikacji.
// Wszystkie animacje respektują prefers-reduced-motion.

import './news-editor';
import './share-image';
import './fb-gallery';
import './x-queue';
import './wa-queue';
import './carousel-video';
import './count-up';
import './celebrate';
import './reveal';
import './scroll-edge';
import { registerImageCropper } from './image-cropper';
import { registerBannerRotator } from './banner-rotator';
import { registerLiveStudio } from './live-studio';

registerImageCropper();
registerBannerRotator();
registerLiveStudio();

const reducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

// Krótka wibracja przy dotknięciu (telefony, które ją obsługują).
const vibrate = (ms = 12) => {
    try {
        navigator.vibrate?.(ms);
    } catch (e) {
        // Brak wsparcia: nic nie robimy.
    }
};

// Motyw: auto (według telefonu), light, dark. Ten sam klucz co Flux, żeby stare i nowe strony się zgadzały.
const THEME_KEY = 'flux.appearance';

const applyTheme = (mode) => {
    const dark = mode === 'dark' || (mode !== 'light' && window.matchMedia('(prefers-color-scheme: dark)').matches);
    document.documentElement.classList.toggle('dark', dark);
};

window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => {
    applyTheme(localStorage.getItem(THEME_KEY) ?? 'system');
});

// Konfetti w barwach klubu na płótnie przykrywającym ekran.
const confetti = (count = 120) => {
    if (reducedMotion()) {
        return;
    }

    const canvas = document.createElement('canvas');
    canvas.className = 'pointer-events-none fixed inset-0 z-[100]';
    document.body.appendChild(canvas);

    const dpr = window.devicePixelRatio || 1;
    const w = window.innerWidth;
    const h = window.innerHeight;
    canvas.width = w * dpr;
    canvas.height = h * dpr;
    canvas.style.width = w + 'px';
    canvas.style.height = h + 'px';

    const ctx = canvas.getContext('2d');
    ctx.scale(dpr, dpr);

    const css = getComputedStyle(document.documentElement);
    const colors = [css.getPropertyValue('--club-primary'), css.getPropertyValue('--club-primary-dark'), '#ffffff', css.getPropertyValue('--club-accent')];
    const parts = Array.from({ length: count }, () => ({
        x: w / 2,
        y: h * 0.35,
        vx: (Math.random() - 0.5) * 10,
        vy: -Math.random() * 10 - 3,
        s: Math.random() * 6 + 4,
        a: Math.random() * 6,
        va: (Math.random() - 0.5) * 0.4,
        c: colors[Math.floor(Math.random() * colors.length)],
    }));

    let frame = 0;
    const loop = () => {
        ctx.clearRect(0, 0, w, h);
        parts.forEach((p) => {
            p.x += p.vx;
            p.y += p.vy;
            p.vy += 0.28;
            p.vx *= 0.99;
            p.a += p.va;
            ctx.save();
            ctx.translate(p.x, p.y);
            ctx.rotate(p.a);
            ctx.fillStyle = p.c;
            ctx.fillRect(-p.s / 2, -p.s / 4, p.s, p.s / 2);
            ctx.restore();
        });

        if (++frame < 120) {
            requestAnimationFrame(loop);
        } else {
            canvas.remove();
        }
    };
    requestAnimationFrame(loop);
};

// Typowanie, skład w karcie rozgrywek (23.12.2026): „Wybierz zawodnika” przewija do listy wolnych zawodników
// i na chwilę ją podświetla; kliknięty zawodnik przelatuje z listy na pierwsze wolne miejsce w składzie.
const toPlayers = () => {
    const list = document.getElementById('available-players');
    if (!list) return;
    list.scrollIntoView({ behavior: reducedMotion() ? 'auto' : 'smooth', block: 'start' });
    const hint = list.querySelector('[data-players-hint]');
    if (hint) hint.hidden = false;
    list.style.boxShadow = '0 0 0 3px var(--color-club, #2563eb)';
    clearTimeout(list._pulse);
    list._pulse = setTimeout(() => { list.style.boxShadow = ''; if (hint) hint.hidden = true; }, 2400);
};

const flyToSlot = (tile) => {
    const slot = document.querySelector('[data-squad-empty]');
    if (!tile || !slot || reducedMotion()) return;
    const from = tile.getBoundingClientRect();
    const to = slot.getBoundingClientRect();
    const fly = tile.cloneNode(true);
    // Kopia bez Alpine i Livewire (inaczej Alpine próbowałby ją ożywić poza listą).
    [fly, ...fly.querySelectorAll('*')].forEach((el) => [...el.attributes].forEach((attr) => {
        if (/^(x-|wire:|:|@)/.test(attr.name)) el.removeAttribute(attr.name);
    }));
    fly.setAttribute('x-ignore', '');
    Object.assign(fly.style, {
        position: 'fixed', left: `${from.left}px`, top: `${from.top}px`, width: `${from.width}px`, height: `${from.height}px`,
        margin: '0', zIndex: '60', pointerEvents: 'none', order: '', boxShadow: '0 18px 40px -10px rgb(0 0 0 / .55)',
    });
    document.body.appendChild(fly);
    tile.style.visibility = 'hidden';
    const dx = to.left - from.left;
    const dy = to.top - from.top;
    const anim = fly.animate([
        { transform: 'translate(0, 0) scale(1)', opacity: 1 },
        { transform: `translate(${dx / 2}px, ${dy / 2 - 40}px) scale(1.05)`, opacity: 1, offset: 0.55 },
        { transform: `translate(${dx}px, ${dy}px) scale(${to.width / from.width}, ${to.height / from.height})`, opacity: 0.15 },
    ], { duration: 600, easing: 'cubic-bezier(.5, 0, .2, 1)' });
    anim.onfinish = () => fly.remove();
    // Gdy serwer odmówi (np. pełny skład), kafelek wraca na listę.
    setTimeout(() => { if (tile.isConnected) tile.style.visibility = ''; }, 1500);
};

// Zdjęcie ze składu (2.4.128): odwrotność flyToSlot. Kopia miejsca zjeżdża i maleje w stronę listy wolnych zawodników
// (pod kartą), samo miejsce gaśnie; kafelek na liście wskakuje z błyskiem po odpowiedzi serwera (klasa ui-tile-back).
const flyToList = (slot) => {
    const list = document.getElementById('available-players');
    if (!slot || reducedMotion()) return;
    const from = slot.getBoundingClientRect();
    const fly = slot.cloneNode(true);
    [fly, ...fly.querySelectorAll('*')].forEach((el) => [...el.attributes].forEach((attr) => {
        if (/^(x-|wire:|:|@)/.test(attr.name)) el.removeAttribute(attr.name);
    }));
    fly.setAttribute('x-ignore', '');
    Object.assign(fly.style, {
        position: 'fixed', left: `${from.left}px`, top: `${from.top}px`, width: `${from.width}px`, height: `${from.height}px`,
        margin: '0', zIndex: '60', pointerEvents: 'none', boxShadow: '0 18px 40px -10px rgb(0 0 0 / .55)',
    });
    document.body.appendChild(fly);
    slot.style.transition = 'opacity .25s, transform .25s';
    slot.style.opacity = '0.25';
    slot.style.transform = 'scale(.96)';
    // Cel: początek listy wolnych, a gdy jest poza ekranem, dół okna (zawodnik „odjeżdża” w dół).
    const to = list ? list.getBoundingClientRect() : null;
    const targetY = to && to.top < window.innerHeight ? to.top + 24 : window.innerHeight + 20;
    const targetX = to ? to.left + Math.min(to.width, from.width) / 2 - from.width / 2 : from.left;
    const dx = targetX - from.left;
    const dy = targetY - from.top;
    const anim = fly.animate([
        { transform: 'translate(0, 0) scale(1)', opacity: 1 },
        { transform: `translate(${dx * 0.3}px, -18px) scale(1.04)`, opacity: 1, offset: 0.25 },
        { transform: `translate(${dx}px, ${dy}px) scale(.45)`, opacity: 0 },
    ], { duration: 650, easing: 'cubic-bezier(.5, 0, .3, 1)' });
    anim.onfinish = () => fly.remove();
    // Gdy serwer odmówi (np. zamknięte typowanie), miejsce wraca do pełnego koloru.
    setTimeout(() => { if (slot.isConnected) { slot.style.opacity = ''; slot.style.transform = ''; } }, 1500);
};

window.ui = { confetti, vibrate, applyTheme, reducedMotion, toPlayers, flyToSlot, flyToList };

// PWA: rejestracja service workera (tryb offline i instalacja na ekranie). Tylko https albo localhost.
if ('serviceWorker' in navigator && (location.protocol === 'https:' || location.hostname === 'localhost')) {
    window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js').catch(() => {}));
}

// Zdarzenie instalacji przychodzi raz, zanim Alpine zbuduje menu, więc trzymamy je globalnie.
let installPrompt = null;
window.addEventListener('beforeinstallprompt', (e) => {
    e.preventDefault();
    installPrompt = e;
    window.dispatchEvent(new CustomEvent('ui-installable'));
});

// Panel admina: które grupy menu są otwarte (pamięć w przeglądarce; bez niej panel działa z domyślnymi grupami).
window.uiPanelGroups = (key, open) => {
    let saved = {};
    try {
        saved = JSON.parse(localStorage.getItem('panel-groups') || '{}') || {};
    } catch (e) {
        saved = {};
    }
    if (key !== undefined) {
        saved[key] = open;
        try {
            localStorage.setItem('panel-groups', JSON.stringify(saved));
        } catch (e) {
            // Prywatne okno albo zablokowana pamięć: grupa i tak się zwija.
        }
    }
    return saved;
};

// Blokada przewijania strony pod otwartym arkuszem, oknem albo menu (19.11.2026, zgłoszenie z Safari na iPhonie).
// Każde okno blokuje pod własnym kluczem, a strona przewija się znowu, gdy zamknie się ostatnie.
const scrollLocks = new Set();
window.uiScrollLock = (key, on) => {
    on ? scrollLocks.add(key) : scrollLocks.delete(key);
    const root = document.documentElement;
    const body = document.body;
    if (scrollLocks.size > 0 && !root.dataset.scrollLocked) {
        // Szerokość paska przewijania na komputerze, żeby strona nie przeskoczyła w bok.
        const gap = window.innerWidth - root.clientWidth;
        root.dataset.scrollLocked = '1';
        root.style.overflow = 'hidden';
        body.style.overflow = 'hidden';
        if (gap > 0) {
            body.style.paddingRight = gap + 'px';
        }
    } else if (scrollLocks.size === 0 && root.dataset.scrollLocked) {
        delete root.dataset.scrollLocked;
        root.style.overflow = '';
        body.style.overflow = '';
        body.style.paddingRight = '';
    }
};

// Przejście wire:navigate (29.12.2026): tuż po tym zdarzeniu Livewire odpina Alpine od starej strony, a x-show
// przy odpinaniu zdejmuje display:none. Bez tego na ułamek sekundy (i w zdjęciu do przejścia między stronami)
// pokazywały się wszystkie ukryte arkusze i okna: „Więcej”, „Kolejność w tabeli”, „Na pewno?”.
// Ukryte teraz elementy dostają data-nav-hidden (app.css), który chowa je niezależnie od Alpine (x-cloak odpada:
// Alpine zauważa nowy atrybut i od razu go zdejmuje). Stara strona i tak zaraz znika.
document.addEventListener('livewire:navigating', () => {
    document.querySelectorAll('[x-show]').forEach((el) => {
        if (el.style.display === 'none') {
            el.setAttribute('data-nav-hidden', '');
        }
    });
});

document.addEventListener('alpine:init', () => {
    const Alpine = window.Alpine;

    // Licznik +/− (np. gole w typie). Wartość przez x-modelable, więc działa z wire:model.
    // Strony na żywo (wyniki, „Moja drużyna gra”): zamiast pytać serwer co 20 sekund, czytamy mały plik live/state.json
    // (App\\Support\\LiveFeed, podaje go serwer WWW bez PHP) i prosimy Livewire o nowe dane tylko po zmianie wersji
    // albo etapu meczu, a poza tym raz na 5 minut (szanse płyną z czasem). Brak sieci: spokojnie próbujemy dalej, bez błędów.
    // Sortowanie zawodników przy wyborze (19.12.2026): domyślnie forma Lecha; forma w klubie, doświadczenie w klubie
    // i kondycja: pierwszy klik malejąco, drugi rosnąco, trzeci wraca do formy Lecha. Wybór zostaje na urządzeniu.
    // Kafelki mają data-sort-* z wartościami; kolejność ustawia CSS order, wyszarzeni zawsze na końcu.
    Alpine.data('playerSort', () => ({
        pos: '', sort: '', dir: 'desc', orders: {}, off: null,
        init() {
            try {
                const saved = JSON.parse(localStorage.getItem('player-sort') || '{}');
                if (['form', 'experience', 'fitness'].includes(saved.sort)) { this.sort = saved.sort; this.dir = saved.dir === 'asc' ? 'asc' : 'desc'; }
            } catch (e) { /* zły zapis: zostaje forma Lecha */ }
            this.$nextTick(() => this.apply());
            this.$watch('sort', () => this.apply());
            this.$watch('dir', () => this.apply());
            // Po odświeżeniu przez Livewire wartości (np. kondycja innej kolejki) mogą być inne.
            this.off = Livewire.hook('morphed', () => this.$nextTick(() => this.apply()));
        },
        destroy() {
            if (typeof this.off === 'function') this.off();
        },
        orderOf(id) {
            return this.orders[id] ?? 0;
        },
        cycle(key) {
            if (this.sort !== key) { this.sort = key; this.dir = 'desc'; }
            else if (this.dir === 'desc') { this.dir = 'asc'; }
            else { this.sort = ''; this.dir = 'desc'; }
            localStorage.setItem('player-sort', JSON.stringify({ sort: this.sort, dir: this.dir }));
        },
        apply() {
            const tiles = [...this.$el.querySelectorAll('[data-sort-lech]')];
            const orders = {};
            const num = (el, key) => parseFloat(el.dataset['sort' + key] || '0');
            const field = { form: 'Form', experience: 'Experience', fitness: 'Fitness' }[this.sort];
            const sign = this.dir === 'asc' ? 1 : -1;
            tiles.map((el, index) => ({ el, index }))
                .sort((a, b) => (a.el.dataset.sortBlocked ? 1 : 0) - (b.el.dataset.sortBlocked ? 1 : 0)
                    || (field ? sign * (num(a.el, field) - num(b.el, field)) : 0)
                    || num(b.el, 'Lech') - num(a.el, 'Lech')
                    || a.index - b.index)
                .forEach((row, i) => { orders[row.el.dataset.sortId] = i; });
            this.orders = orders;
        },
    }));

    // Przytrzymanie zawodnika (18.12.2026, baterie): dymek z data-hold pod kafelkiem, bez wyboru zawodnika.
    // Ten sam gest na telefonie i komputerze; zwykłe kliknięcie działa jak dotąd.
    // 23.12.2026: dymek wyśrodkowany pod zawodnikiem (przy brzegu ekranu przesuwa się, strzałka zostaje nad zawodnikiem),
    // po puszczeniu pasek w kolorze baterii (data-hold-color) maleje przez CLOSE_MS do zamknięcia.
    Alpine.data('holdTip', () => ({
        tip: '', x: 0, y: 0, arrow: 120, color: '#2563eb', closing: false, closeMs: 4000,
        show: false, held: false, timer: null, hide: null,
        start(event) {
            const el = event.target.closest('[data-hold]');
            this.held = false;
            clearTimeout(this.timer);
            if (!el) return;
            this.timer = setTimeout(() => {
                const r = el.getBoundingClientRect();
                const half = 120;
                const center = r.left + r.width / 2;
                clearTimeout(this.hide);
                this.closing = false;
                this.tip = el.dataset.hold;
                this.color = el.dataset.holdColor || '#2563eb';
                this.x = Math.min(Math.max(center, half + 8), window.innerWidth - half - 8);
                this.arrow = Math.min(Math.max(center - this.x + half, 16), 2 * half - 16);
                this.y = r.bottom + 8;
                this.show = true;
                this.held = true;
                navigator.vibrate?.(15);
            }, 450);
        },
        cancel() { clearTimeout(this.timer); },
        end() {
            clearTimeout(this.timer);
            clearTimeout(this.hide);
            if (!this.show) return;
            // Pasek rusza w następnej klatce, żeby przejście szerokości z 100% do 0 zadziałało.
            requestAnimationFrame(() => { this.closing = true; });
            this.hide = setTimeout(() => { this.show = false; this.closing = false; }, this.closeMs);
        },
        click(event) {
            if (!this.held) return;
            event.stopPropagation();
            event.preventDefault();
            this.held = false;
        },
    }));

    // Zegary czasu gry przy składzie (23.12.2026): przytrzymanie (mysz, palec, spacja) pokazuje kondycję składu
    // na gwizdek następnego meczu, puszczenie wraca do stanu teraz.
    Alpine.data('squadPeek', () => ({
        peek: 0,
        off: null,
        init() {
            this.off = () => { this.peek = 0; };
            ['pointerup', 'pointercancel', 'blur'].forEach((ev) => window.addEventListener(ev, this.off));
        },
        destroy() {
            ['pointerup', 'pointercancel', 'blur'].forEach((ev) => window.removeEventListener(ev, this.off));
        },
        hold(step) {
            this.peek = step;
            navigator.vibrate?.(10);
        },
        release() { this.peek = 0; },
    }));

    Alpine.data('liveWatch', (method = 'livePing') => ({
        seen: null,
        last: Date.now(),
        timer: null,
        delay: 15000,
        onVisible: null,
        init() {
            // Przy oszczędzaniu danych albo słabym zasięgu (2G) sprawdzamy dwa razy rzadziej (18.12.2026).
            const net = navigator.connection;
            this.base = net && (net.saveData || /2g/.test(net.effectiveType || '')) ? 30000 : 15000;
            this.delay = this.base;
            // Powrót do karty: od razu sprawdzenie, zamiast czekać do końca odliczania.
            this.onVisible = () => {
                if (!document.hidden) {
                    clearTimeout(this.timer);
                    this.check();
                }
            };
            document.addEventListener('visibilitychange', this.onVisible);
            this.schedule();
        },
        destroy() {
            clearTimeout(this.timer);
            document.removeEventListener('visibilitychange', this.onVisible);
        },
        schedule() {
            clearTimeout(this.timer);
            this.timer = setTimeout(() => this.check(), this.delay);
        },
        async check() {
            if (document.hidden) {
                this.schedule();
                return;
            }
            try {
                const res = await fetch(`/live/state.json?t=${Math.floor(Date.now() / 10000)}`, { cache: 'no-store' });
                const state = await res.json();
                const mark = `${state.v}|${state.matchday?.phase ?? ''}`;
                const changed = this.seen !== null && mark !== this.seen;
                this.seen = mark;
                this.delay = this.base;
                if (changed || Date.now() - this.last > 300000) {
                    this.last = Date.now();
                    await this.$wire[method]();
                }
            } catch (e) {
                this.delay = Math.min(this.delay * 2, 60000);
            }
            this.schedule();
        },
    }));

    // Grafika kolejki (x-graphic-card): stałe 360 px szerokości, na ekranie skalowana do szerokości karty.
    Alpine.data('graphicScale', () => ({
        scale: 1,
        height: 360,
        observer: null,
        init() {
            const target = this.$el.querySelector('[data-share-target]');
            let lastHeight = 0;
            const fit = () => {
                this.scale = this.$el.clientWidth / 360;
                this.height = target.offsetHeight * this.scale;
                if (target.offsetHeight !== lastHeight) {
                    lastHeight = target.offsetHeight;
                    this.shorten(target);
                }
            };
            this.observer = new ResizeObserver(fit);
            this.observer.observe(this.$el);
            this.observer.observe(target);
            fit();
            document.fonts?.ready.then(() => this.shorten(target));
        },
        // Krótsza wersja zamiast uciętej (głównie kwadrat): gdy treść nie mieści się w kadrze, najpierw znikają szczegóły
        // ([data-fit-detail]), potem ostatnie pozycje najdłuższej listy ([data-fit-list]), a na końcu listy pojawia się
        // „i N więcej” (tekst z data-fit-more grafiki).
        shorten(target) {
            const lists = [...target.querySelectorAll('[data-fit-list]')];
            const details = [...target.querySelectorAll('[data-fit-detail]')];
            target.querySelectorAll('.fit-more').forEach((el) => el.remove());
            details.forEach((el) => { el.style.display = ''; });
            lists.forEach((list) => [...list.children].forEach((el) => { el.style.display = ''; }));
            const over = () => target.scrollHeight > target.clientHeight + 1;
            if (!over()) {
                return;
            }
            details.forEach((el) => { el.style.display = 'none'; });
            const label = target.dataset.fitMore || '+:n';
            for (let guard = 0; guard < 60 && over(); guard++) {
                const visible = (list) => [...list.children].filter((el) => !el.classList.contains('fit-more') && el.style.display !== 'none');
                const list = lists.filter((l) => visible(l).length > 1).sort((a, b) => visible(b).length - visible(a).length)[0];
                if (!list) {
                    break;
                }
                const items = visible(list);
                items[items.length - 1].style.display = 'none';
                const hidden = [...list.children].filter((el) => !el.classList.contains('fit-more') && el.style.display === 'none').length;
                let more = list.querySelector(':scope > .fit-more');
                if (!more) {
                    more = document.createElement('div');
                    more.className = 'fit-more col-span-full text-center text-[11px] text-white/70';
                    list.appendChild(more);
                }
                more.textContent = label.replace(':n', hidden);
            }
        },
        destroy() {
            this.observer?.disconnect();
        },
    }));

    // Lista, której elementy Livewire przestawia (np. rozstrzygnięte pytania w protokole idą na koniec): przed kliknięciem
    // zapamiętuje położenie dzieci z [data-flip], po przestawieniu płynnie przesuwa je z dawnego miejsca (FLIP, 350 ms).
    Alpine.data('flipList', () => ({
        rects: null,
        observer: null,
        init() {
            this.observer = new MutationObserver(() => this.play());
            this.observer.observe(this.$el, { childList: true });
        },
        destroy() {
            this.observer?.disconnect();
        },
        snap() {
            this.rects = new Map([...this.$el.querySelectorAll(':scope > [data-flip]')].map((el) => [el.dataset.flip, el.getBoundingClientRect().top]));
        },
        play() {
            if (!this.rects || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
                return;
            }
            const rects = this.rects;
            this.rects = null;
            this.$el.querySelectorAll(':scope > [data-flip]').forEach((el) => {
                const before = rects.get(el.dataset.flip);
                const delta = before === undefined ? 0 : before - el.getBoundingClientRect().top;
                if (Math.abs(delta) < 2) {
                    return;
                }
                el.animate([{ transform: `translateY(${delta}px)`, opacity: 0.6 }, { transform: 'translateY(0)', opacity: 1 }],
                    { duration: 350, easing: 'cubic-bezier(.2,.7,.2,1)' });
            });
        },
    }));

    // Minuta meczu na żywo (x-live-minute): od chwili początku połowy, po 45./90. minucie jako doliczony czas („45+2'”).
    Alpine.data('liveMinute', (from, base, cap, prefix = '') => ({
        label: '',
        timer: null,
        init() {
            this.tick();
            this.timer = setInterval(() => this.tick(), 15000);
        },
        destroy() {
            clearInterval(this.timer);
        },
        tick() {
            const minute = base + Math.floor(Math.max(0, Date.now() / 1000 - from) / 60);
            this.label = prefix + (minute > cap ? `${cap}+${minute - cap}'` : `${minute}'`);
        },
    }));

    // Liczba odliczana w górę przy pierwszym pokazaniu (25.12.2026, typy kibiców i podsumowanie sezonu): od zera do
    // wartości w ok. 0,9 s, gdy element wjedzie na ekran. Bez ruchu przy prefers-reduced-motion. Tekst w HTML to
    // gotowa liczba, więc bez JavaScriptu i dla czytników ekranu wszystko się zgadza.
    Alpine.data('uiCountUp', (to = 0, duration = 900) => ({
        init() {
            if (window.matchMedia('(prefers-reduced-motion: reduce)').matches || !('IntersectionObserver' in window) || to <= 0) {
                return;
            }
            const el = this.$el;
            const format = (n) => n.toLocaleString(document.documentElement.lang || 'pl');
            el.textContent = format(0);
            const observer = new IntersectionObserver((entries) => {
                if (!entries.some((e) => e.isIntersecting)) {
                    return;
                }
                observer.disconnect();
                const start = performance.now();
                const step = (now) => {
                    const p = Math.min(1, (now - start) / duration);
                    el.textContent = format(Math.round(to * (1 - Math.pow(1 - p, 3))));
                    if (p < 1) {
                        requestAnimationFrame(step);
                    }
                };
                requestAnimationFrame(step);
            });
            observer.observe(el);
        },
    }));

    Alpine.data('uiCounter', (min = 0, max = 9) => ({
        value: min,
        bump: false,
        change(step) {
            const next = Math.min(max, Math.max(min, Number(this.value) + step));
            if (next === Number(this.value)) {
                return;
            }
            // Pole Livewire może być tekstem ('2'), więc zachowujemy typ wartości.
            this.value = typeof this.value === 'string' ? String(next) : next;
            vibrate();
            this.bump = false;
            this.$nextTick(() => (this.bump = true));
        },
    }));

    // Przycisk „przytrzymaj, żeby potwierdzić” (20.12.2026, x-ui.hold-btn) dla akcji, których nie da się cofnąć
    // (usunięcie sezonu, rozgrywek, listy drużyn…). Zwykłe stuknięcie tylko podpowiada, żeby przytrzymać; po pełnym
    // przytrzymaniu przycisk wysyła zdarzenie held (x-on:held="$wire.delete()"). Działa palcem, myszą i klawiszem Enter/Spacja.
    Alpine.data('uiHold', (duration = 1000) => ({
        progress: 0,
        hint: false,
        busy: false,
        frame: null,
        startedAt: 0,
        start(event) {
            if (this.busy || (event.button !== undefined && event.button !== 0)) {
                return;
            }
            this.hint = false;
            this.startedAt = performance.now();
            const tick = (now) => {
                this.progress = Math.min(1, (now - this.startedAt) / duration);
                if (this.progress >= 1) {
                    this.frame = null;
                    this.busy = true;
                    vibrate(30);
                    this.$refs.hold.dispatchEvent(new CustomEvent('held', { bubbles: true }));
                    setTimeout(() => {
                        this.busy = false;
                        this.progress = 0;
                    }, 1500);
                    return;
                }
                this.frame = requestAnimationFrame(tick);
            };
            this.frame = requestAnimationFrame(tick);
        },
        stop() {
            if (this.frame) {
                cancelAnimationFrame(this.frame);
                this.frame = null;
                // Puszczone za wcześnie: podpowiedź zamiast akcji.
                if (this.progress < 1) {
                    this.hint = true;
                    this.progress = 0;
                }
            }
        },
    }));

    // Pole „Rywal” z podpowiedziami (20.12.2026, x-rival-picker) zamiast <datalist>, który na telefonach działa różnie
    // (iOS pokazuje podpowiedzi tylko nad klawiaturą, Android gubi je po odświeżeniu Livewire). Szukamy po początku
    // dowolnego słowa nazwy albo skrótu, bez wielkości liter i polskich znaków („leg”, „wars”, „lks”, „gornik”).
    // Wartość idzie do Livewire przez entangle bez żądania przy każdej literze; dopiero wybór z listy albo wyjście
    // z pola wysyła ją od razu, gdy live = true (formularz kolejki pokazuje wtedy barwy albo „Nowy rywal”).
    Alpine.data('rivalPicker', (rivals, value, live = false) => {
        const norm = (s) => String(s ?? '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/ł/g, 'l').trim();
        const list = rivals.map((r) => ({ ...r, key: norm(r.name), words: norm(r.name + ' ' + (r.short || '')).split(/[\s\-.]+/) }));

        return {
            value,
            open: false,
            active: 0,
            sent: null,
            get hits() {
                const q = norm(this.value);
                if (q === '') {
                    return list.slice(0, 8);
                }
                const hits = list
                    .filter((r) => r.key.startsWith(q) || r.words.some((w) => w.startsWith(q)) || (q.length > 2 && r.key.includes(q)))
                    .sort((a, b) => (b.key.startsWith(q) ? 1 : 0) - (a.key.startsWith(q) ? 1 : 0));
                // Wpisana dokładnie nazwa z bazy: lista nie jest już potrzebna.
                return hits.length === 1 && hits[0].key === q ? [] : hits.slice(0, 8);
            },
            init() {
                this.sent = this.value;
            },
            typed() {
                this.open = true;
                this.active = 0;
            },
            move(step) {
                this.open = true;
                const n = this.hits.length;
                if (n) {
                    this.active = (this.active + step + n) % n;
                }
            },
            pick(rival) {
                this.value = rival.name;
                this.open = false;
                this.commit();
            },
            clear() {
                this.value = '';
                this.open = true;
                this.$refs.field.focus();
            },
            // Wyjście z pola: chwila zwłoki, żeby stuknięcie w podpowiedź zdążyło ją wybrać.
            blur() {
                setTimeout(() => {
                    if (this.$refs.field !== document.activeElement) {
                        this.open = false;
                        this.commit();
                    }
                }, 180);
            },
            commit() {
                if (live && this.value !== this.sent) {
                    this.sent = this.value;
                    this.$wire.$refresh();
                }
            },
        };
    });

    // Arkusz od dołu: otwierany zdarzeniem, zamykany tłem, klawiszem Esc albo przeciągnięciem w dół.
    // Przeciągać można cały arkusz (palcem, gdy jego treść jest przewinięta do góry) albo uchwyt (myszą).
    // Gdy arkusz jest otwarty, strona pod nim się nie przewija.
    Alpine.data('uiSheet', (name) => ({
        open: false,
        drag: 0,
        startY: null,
        startAt: 0,
        lockKey: 'sheet-' + name + '-' + Math.random().toString(36).slice(2),
        init() {
            window.addEventListener('ui-sheet', (e) => {
                // { name } otwiera, { name, open: false } zamyka (też z serwera: $this->dispatch('ui-sheet', name: …, open: false)).
                if (e.detail?.name === name) {
                    e.detail.open === false ? this.close() : (this.open = true);
                }
            });
            this.$watch('open', (value) => window.uiScrollLock(this.lockKey, value));
        },
        destroy() {
            window.uiScrollLock(this.lockKey, false);
        },
        close() {
            // Zdarzenie close na oknie (jak we Flux: @close="resetForm"), tylko gdy było otwarte.
            if (this.open) {
                this.$root.dispatchEvent(new CustomEvent('close'));
            }
            this.open = false;
            this.drag = 0;
        },
        // Uchwyt (mysz i rysik): ciągnięcie w dół.
        down(e) {
            if (e.pointerType === 'touch' || e.target.closest('a,button,input,select,textarea')) {
                return;
            }
            this.startY = e.clientY;
            this.startAt = Date.now();
            e.currentTarget.setPointerCapture(e.pointerId);
        },
        move(e) {
            if (this.startY !== null && e.pointerType !== 'touch') {
                this.drag = Math.max(0, e.clientY - this.startY);
            }
        },
        up() {
            this.finish();
        },
        // Palec w dowolnym miejscu arkusza: w dół zamyka, ale tylko gdy treść jest przewinięta do samej góry.
        touchStart(e) {
            if (e.touches.length !== 1 || e.target.closest('input,select,textarea,[data-sheet-nodrag]')) {
                this.startY = null;
                return;
            }
            this.startY = e.touches[0].clientY;
            this.startAt = Date.now();
        },
        touchMove(e) {
            if (this.startY === null) {
                return;
            }
            const dy = e.touches[0].clientY - this.startY;
            const scroller = e.currentTarget;
            if (this.drag === 0 && (dy <= 0 || scroller.scrollTop > 0)) {
                // Ruch w górę albo przewijanie treści: zwykłe przewijanie arkusza, bez przeciągania.
                if (dy < 0 || scroller.scrollTop > 0) {
                    this.startY = null;
                }
                return;
            }
            e.preventDefault();
            this.drag = Math.max(0, dy);
        },
        touchEnd() {
            this.finish();
        },
        finish() {
            if (this.startY === null && this.drag === 0) {
                return;
            }
            // Daleko albo szybkim ruchem w dół: zamknij.
            const flick = this.drag > 40 && Date.now() - this.startAt < 250;
            this.startY = null;
            if (this.drag > 90 || flick) {
                this.close();
            }
            this.drag = 0;
        },
    }));

    // Liczba, która się „nabija” od zera po pojawieniu się na ekranie.
    Alpine.data('uiCountUp', (to, prefix = '') => ({
        shown: prefix + '0',
        init() {
            const run = () => {
                const dur = reducedMotion() ? 0 : 900;
                const t0 = performance.now();
                const step = (now) => {
                    const k = dur ? Math.min(1, (now - t0) / dur) : 1;
                    // Spacja co trzy cyfry, tak jak liczby z serwera (1 445, 38 271).
                    this.shown = prefix + String(Math.round(to * (1 - Math.pow(1 - k, 3)))).replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
                    if (k < 1) {
                        requestAnimationFrame(step);
                    }
                };
                requestAnimationFrame(step);
            };
            const io = new IntersectionObserver((entries) => {
                if (entries[0].isIntersecting) {
                    io.disconnect();
                    run();
                }
            });
            io.observe(this.$el);
        },
    }));

    // Liczba „na żywo” (strona główna): najpierw nabija się od zera, a gdy serwer przyśle nową wartość
    // (Livewire podmienia atrybut data-to przy odświeżeniu), płynnie dochodzi do niej i na chwilę się podświetla.
    Alpine.data('uiTween', () => ({
        shown: '0',
        cur: 0,
        bump: false,
        init() {
            const read = () => parseInt(this.$el.dataset.to || '0', 10) || 0;
            new MutationObserver(() => this.go(read(), true)).observe(this.$el, { attributes: true, attributeFilter: ['data-to'] });
            const io = new IntersectionObserver((entries) => {
                if (entries[0].isIntersecting) {
                    io.disconnect();
                    this.go(read(), false);
                }
            });
            io.observe(this.$el);
        },
        go(to, flash) {
            const from = this.cur;
            if (to === from && this.shown !== '0') {
                return;
            }
            const dur = reducedMotion() ? 0 : 900;
            const t0 = performance.now();
            const fmt = (n) => String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
            const step = (now) => {
                const k = dur ? Math.min(1, (now - t0) / dur) : 1;
                this.cur = Math.round(from + (to - from) * (1 - Math.pow(1 - k, 3)));
                this.shown = fmt(this.cur);
                if (k < 1) {
                    requestAnimationFrame(step);
                }
            };
            requestAnimationFrame(step);
            if (flash && to !== from) {
                this.bump = true;
                setTimeout(() => (this.bump = false), 1200);
            }
        },
    }));

    // Tablica „Na żywo” (partials/live-board): kolejność kafelków w przeglądarce, układanie (przeciąganie albo strzałki),
    // okno pojedynku i przewijane zmiany co 4 sekundy w kafelku meczu Lecha.
    // Kolejka publikacji w panelu mediów (06.12.2026): lista przeciągana myszą (albo palcem przez strzałki obok).
    // Po upuszczeniu wywołuje metodę komponentu Livewire z nową kolejnością kluczy (data-sort-key).
    Alpine.data('queueSort', (method) => ({
        dragging: null,
        over: null,
        keys() {
            return [...this.$el.querySelectorAll('[data-sort-key]')].map((li) => li.dataset.sortKey);
        },
        start(key) {
            this.dragging = key;
        },
        enter(key) {
            if (this.dragging !== null) {
                this.over = key;
            }
        },
        drop(key) {
            const from = this.dragging;
            this.dragging = null;
            this.over = null;
            if (from === null || from === key) {
                return;
            }
            const keys = this.keys().filter((k) => k !== from);
            keys.splice(keys.indexOf(key), 0, from);
            this.$wire.call(method, keys);
        },
        move(key, step) {
            const keys = this.keys();
            const i = keys.indexOf(key);
            const j = i + step;
            if (i < 0 || j < 0 || j >= keys.length) {
                return;
            }
            [keys[i], keys[j]] = [keys[j], keys[i]];
            this.$wire.call(method, keys);
        },
    }));

    Alpine.data('liveBoard', (keys) => ({
        order: [],
        arranging: false,
        dragging: null,
        open: null,
        spot: 0,
        timer: null,
        init() {
            let saved = [];
            try {
                saved = JSON.parse(localStorage.getItem('live-board-order') || '[]');
            } catch (e) {
                saved = [];
            }
            saved = Array.isArray(saved) ? saved : [];
            this.order = [...saved.filter((k) => keys.includes(k)), ...keys.filter((k) => !saved.includes(k))];
            this.timer = setInterval(() => {
                const count = this.$refs.feed ? this.$refs.feed.children.length : 0;
                if (count > 1 && !this.arranging) {
                    this.spot = (this.spot + 1) % count;
                }
            }, 8000);
        },
        destroy() {
            clearInterval(this.timer);
        },
        pos(key) {
            const i = this.order.indexOf(key);
            return i < 0 ? this.order.length : i;
        },
        save() {
            try {
                localStorage.setItem('live-board-order', JSON.stringify(this.order));
            } catch (e) {
                // bez zapisu: kolejność tylko do odświeżenia strony
            }
        },
        move(key, step) {
            const i = this.order.indexOf(key);
            const j = i + step;
            if (i < 0 || j < 0 || j >= this.order.length) {
                return;
            }
            [this.order[i], this.order[j]] = [this.order[j], this.order[i]];
            this.save();
        },
        drop(key) {
            if (!this.dragging || this.dragging === key) {
                return;
            }
            this.order.splice(this.order.indexOf(this.dragging), 1);
            this.order.splice(this.order.indexOf(key), 0, this.dragging);
            this.dragging = null;
            this.save();
        },
    }));

    // Kafelek pojedynku na tablicy: po odświeżeniu danych (data-sig: gole|trafione|pudła) mignięcie zależnie od zmiany:
    // gol złoty, trafione pytanie zielone, pudło czerwone z drżeniem; liczba goli wjeżdża od dołu.
    Alpine.data('liveTile', () => ({
        sig: '',
        observer: null,
        init() {
            this.sig = this.$el.dataset.sig || '';
            this.observer = new MutationObserver(() => this.check());
            this.observer.observe(this.$el, { attributes: true, attributeFilter: ['data-sig'] });
        },
        destroy() {
            this.observer?.disconnect();
        },
        check() {
            const next = this.$el.dataset.sig || '';
            if (next === this.sig) {
                return;
            }
            const [goals, hits, misses] = this.sig.split('|');
            const [goals2, hits2, misses2] = next.split('|');
            this.sig = next;
            if (reducedMotion()) {
                return;
            }
            const flash = goals !== goals2 ? 'live-flash-goal' : Number(misses2) > Number(misses) ? 'live-flash-miss' : Number(hits2) > Number(hits) ? 'live-flash-hit' : null;
            if (!flash) {
                return;
            }
            const el = this.$el;
            el.classList.remove('live-flash-goal', 'live-flash-miss', 'live-flash-hit');
            void el.offsetWidth;
            el.classList.add(flash);
            setTimeout(() => el.classList.remove(flash), 1800);
            if (flash === 'live-flash-goal') {
                el.querySelectorAll('[data-live-score]').forEach((score) => {
                    score.classList.remove('live-roll');
                    void score.offsetWidth;
                    score.classList.add('live-roll');
                });
            }
        },
    }));

    // Pytanie w panelu pojedynku na żywo (partials/live-team-panel, 18.12.2026): po odświeżeniu danych, gdy pytanie
    // przejdzie z „czeka” na trafione albo pudło, wiersz miga: trafienie zielone z pieczątką na plakietce, pudło czerwone
    // z drżeniem. U właściciela zespołu do tego wibracja, a przy trafieniu krótkie konfetti.
    Alpine.data('liveQ', () => ({
        key: '',
        state: '',
        observer: null,
        init() {
            this.key = this.$el.dataset.key || '';
            this.state = this.$el.dataset.state || '';
            this.observer = new MutationObserver(() => this.check());
            this.observer.observe(this.$el, { attributes: true, attributeFilter: ['data-state', 'data-key'] });
        },
        destroy() {
            this.observer?.disconnect();
        },
        check() {
            const key = this.$el.dataset.key || '';
            const next = this.$el.dataset.state || '';
            const was = this.key === key ? this.state : null;
            this.key = key;
            this.state = next;
            if (was !== 'open' || (next !== 'hit' && next !== 'miss') || reducedMotion()) {
                return;
            }
            const el = this.$el;
            const flash = next === 'hit' ? 'live-q-hit' : 'live-q-miss';
            el.classList.remove('live-q-hit', 'live-q-miss');
            void el.offsetWidth;
            el.classList.add(flash);
            setTimeout(() => el.classList.remove(flash), 2200);
            if (el.dataset.own) {
                vibrate();
                if (next === 'hit') {
                    confetti(45);
                }
            }
        },
    }));

    // To samo dla zwiniętej listy pytań na karcie strony w oknie pojedynku (partials/live-side-card): data-state to
    // „trafione|pudła”; przybyło pudło = mignięcie czerwone, przybyło trafienie = zielone.
    Alpine.data('liveQSet', () => ({
        key: '',
        state: '',
        observer: null,
        init() {
            this.key = this.$el.dataset.key || '';
            this.state = this.$el.dataset.state || '';
            this.observer = new MutationObserver(() => this.check());
            this.observer.observe(this.$el, { attributes: true, attributeFilter: ['data-state', 'data-key'] });
        },
        destroy() {
            this.observer?.disconnect();
        },
        check() {
            const key = this.$el.dataset.key || '';
            const next = this.$el.dataset.state || '';
            const was = this.key === key ? this.state : next;
            this.key = key;
            this.state = next;
            const [hits, misses] = was.split('|').map(Number);
            const [hits2, misses2] = next.split('|').map(Number);
            const flash = misses2 > misses ? 'live-q-miss' : hits2 > hits ? 'live-q-hit' : null;
            if (!flash || reducedMotion()) {
                return;
            }
            const el = this.$el;
            el.classList.remove('live-q-hit', 'live-q-miss');
            void el.offsetWidth;
            el.classList.add(flash);
            setTimeout(() => el.classList.remove(flash), 2200);
            if (el.dataset.own) {
                vibrate();
                if (flash === 'live-q-hit') {
                    confetti(45);
                }
            }
        },
    }));

    // Klapka tablicy jak na starym dworcu (odliczanie na stronie głównej): przy zmianie cyfry górna połówka
    // ze starą cyfrą opada, a dolna z nową dochodzi do końca. CSS: .flap w app.css.
    Alpine.data('uiFlap', (initial) => ({
        cur: initial,
        prev: initial,
        flipping: false,
        set(value) {
            if (value === this.cur) {
                return;
            }
            this.prev = this.cur;
            this.cur = value;
            if (reducedMotion()) {
                return;
            }
            this.flipping = false;
            requestAnimationFrame(() => (this.flipping = true));
        },
    }));

    // Przycisk „Zainstaluj aplikację”. Na iPhonie i iPadzie zamiast przycisku podpowiedź z „Udostępnij”.
    // Android bez okna instalacji (Samsung Internet, Firefox, przeglądarki w Messengerze/Facebooku/Instagramie, Chrome,
    // który jeszcze nie zaproponował instalacji): po chwili podpowiedź z menu przeglądarki albo „Otwórz w Chrome”.
    Alpine.data('uiInstall', () => {
        const ua = navigator.userAgent;
        const standalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
        const ipad = /Macintosh/.test(ua) && navigator.maxTouchPoints > 1;

        return {
            canInstall: !!installPrompt,
            ios: !standalone && (/iphone|ipad|ipod/i.test(ua) || ipad),
            android: !standalone && /android/i.test(ua),
            inApp: /FBAN|FBAV|FB_IAB|Instagram|Messenger|Line\/|; wv\)/i.test(ua),
            noPrompt: false,
            init() {
                window.addEventListener('ui-installable', () => (this.canInstall = true));
                setTimeout(() => (this.noPrompt = this.android && !this.canInstall), 3000);
            },
        async install() {
            if (!installPrompt) {
                return;
            }
            installPrompt.prompt();
            await installPrompt.userChoice;
            installPrompt = null;
            this.canInstall = false;
        },
        };
    });

    // Powiadomienia push (ustawienia konta): zgoda przeglądarki, subskrypcja w service workerze i zapis na serwerze.
    // key: publiczny klucz VAPID; save(sub) i remove(endpoint) to metody Livewire.
    Alpine.data('uiPush', (key) => ({
        supported: 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window,
        permission: 'Notification' in window ? Notification.permission : 'denied',
        subscribed: false,
        busy: false,
        async init() {
            if (!this.supported) {
                return;
            }
            const reg = await navigator.serviceWorker.getRegistration();
            this.subscribed = Boolean(reg && (await reg.pushManager.getSubscription()));
        },
        // Klucz VAPID w base64url na bajty (format applicationServerKey).
        keyBytes() {
            const pad = '='.repeat((4 - (key.length % 4)) % 4);
            const raw = atob((key + pad).replace(/-/g, '+').replace(/_/g, '/'));
            return Uint8Array.from(raw, (c) => c.charCodeAt(0));
        },
        async enable() {
            this.busy = true;
            try {
                this.permission = await Notification.requestPermission();
                if (this.permission !== 'granted') {
                    return;
                }
                const reg = await navigator.serviceWorker.register('/sw.js');
                await navigator.serviceWorker.ready;
                const sub = (await reg.pushManager.getSubscription())
                    || (await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: this.keyBytes() }));
                await this.$wire.save(sub.toJSON());
                this.subscribed = true;
                vibrate();
            } catch (e) {
                window.dispatchEvent(new CustomEvent('ui-toast', { detail: { text: e.message, variant: 'danger' } }));
            } finally {
                this.busy = false;
            }
        },
        async disable() {
            this.busy = true;
            try {
                const reg = await navigator.serviceWorker.getRegistration();
                const sub = reg && (await reg.pushManager.getSubscription());
                if (sub) {
                    await this.$wire.remove(sub.endpoint);
                    await sub.unsubscribe();
                }
                this.subscribed = false;
            } finally {
                this.busy = false;
            }
        },
        async test() {
            await this.$wire.test();
        },
    }));

    // Przełącznik motywu: system / light / dark.
    Alpine.data('uiTheme', () => ({
        mode: localStorage.getItem(THEME_KEY) ?? 'system',
        set(mode) {
            this.mode = mode;
            if (mode === 'system') {
                localStorage.removeItem(THEME_KEY);
            } else {
                localStorage.setItem(THEME_KEY, mode);
            }
            applyTheme(mode);
            vibrate();
        },
    }));

    // Przesunięcie palcem w lewo/prawo przechodzi do sąsiedniej zakładki dolnego paska.
    Alpine.data('uiSwipeNav', (urls, current) => ({
        x0: null,
        y0: 0,
        start(e) {
            // Tabele i paski przewijane w bok mają pierwszeństwo przed zmianą zakładki.
            if (e.target.closest('[data-no-swipe], .overflow-x-auto, input, textarea')) {
                this.x0 = null;
                return;
            }
            this.x0 = e.touches[0].clientX;
            this.y0 = e.touches[0].clientY;
        },
        end(e) {
            if (this.x0 === null) {
                return;
            }
            const dx = e.changedTouches[0].clientX - this.x0;
            const dy = e.changedTouches[0].clientY - this.y0;
            this.x0 = null;
            if (Math.abs(dx) < 70 || Math.abs(dx) < Math.abs(dy) * 1.5) {
                return;
            }
            const next = urls[current + (dx < 0 ? 1 : -1)];
            if (next) {
                window.Livewire?.navigate ? window.Livewire.navigate(next) : (window.location.href = next);
            }
        },
    }));
});
