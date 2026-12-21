/*
 * Poświata przy prawej krawędzi obszarów przewijanych w bok (22.12.2026), na telefonie: ta sama co w tabelach wyścigu
 * o nagrody (app.css, .scroll-edge): najmocniejsza w połowie widocznej wysokości, w ciemnym motywie w kolorze klubu.
 * Widać ją, dopóki jest co przewijać w prawo; po dojściu do końca gaśnie.
 *
 * Poświata to osobna warstwa doklejona do body (position: fixed, ustawiana z getBoundingClientRect), a nie element
 * wstawiony do tabeli: Livewire przy odświeżeniu komponentu usuwa obce węzły, a wstawka psułaby flexy i tabele.
 * Warstwa jest przycinana do rodziców z ukrytym przepełnieniem i do ekranu, a jej z-index bierze się z najbliższego
 * przodka z z-indexem (np. okno dialogowe), domyślnie 1, więc nagłówek i dolne menu zostają nad nią.
 * Obszar z własną poświatą oznacza się data-scroll-edge="own" (pomijany). Tabele nagród używają tej poświaty na
 * telefonie, a własnej (award-edge) od 768 px.
 */
const SELECTOR = '.overflow-x-auto, .overflow-x-scroll, .overflow-auto, [data-scroll-edge]';
const phone = window.matchMedia('(max-width: 767px)');

/** @type {Map<Element, {edge: HTMLElement, clips: Element[], z: number}>} */
const tracked = new Map();

/** Jasność koloru 0–1 (dowolny zapis CSS, także oklch z Tailwinda) przez płótno 1×1; null = przezroczysty. */
const cache = new Map();
let pen = null;
function lightness(color) {
    if (!cache.has(color)) {
        pen ??= document.createElement('canvas').getContext('2d', { willReadFrequently: true });
        let value = null;
        if (pen) {
            pen.clearRect(0, 0, 1, 1);
            pen.fillStyle = '#000';
            pen.fillStyle = color;
            pen.fillRect(0, 0, 1, 1);
            const [r, g, b, a] = pen.getImageData(0, 0, 1, 1).data;
            value = a < 128 ? null : (0.2126 * r + 0.7152 * g + 0.0722 * b) / 255;
        }
        cache.set(color, value);
    }
    return cache.get(color);
}

/** Czy obszar leży na ciemnym tle (np. granatowy pasek rozgrywek w jasnym motywie): wtedy poświata jasna. */
function onDark(el) {
    for (let p = el; p && p !== document.documentElement; p = p.parentElement) {
        const l = lightness(getComputedStyle(p).backgroundColor);
        if (l !== null) {
            return l < 0.35;
        }
    }
    return document.documentElement.classList.contains('dark');
}

function context(el) {
    const clips = [];
    let z = 1;
    for (let p = el.parentElement; p && p !== document.body && p !== document.documentElement; p = p.parentElement) {
        const cs = getComputedStyle(p);
        if (cs.overflowX !== 'visible' || cs.overflowY !== 'visible') {
            clips.push(p);
        }
        const zi = parseInt(cs.zIndex, 10);
        if (cs.position !== 'static' && !Number.isNaN(zi) && zi > z) {
            z = zi;
        }
    }
    return { clips, z };
}

function scan() {
    const found = new Set();
    if (phone.matches) {
        document.querySelectorAll(SELECTOR).forEach((el) => {
            if (el.dataset.scrollEdge === 'own') {
                return;
            }
            const ox = getComputedStyle(el).overflowX;
            if (ox === 'auto' || ox === 'scroll') {
                found.add(el);
            }
        });
    }
    tracked.forEach((info, el) => {
        if (!found.has(el)) {
            info.edge.remove();
            tracked.delete(el);
        }
    });
    found.forEach((el) => {
        const ctx = context(el);
        const info = tracked.get(el);
        const dark = onDark(el);
        if (info) {
            info.clips = ctx.clips;
            info.z = ctx.z;
            info.edge.classList.toggle('scroll-edge--light', dark);
            return;
        }
        const edge = document.createElement('div');
        edge.className = dark ? 'scroll-edge scroll-edge--light' : 'scroll-edge';
        // Subtelna strzałka na środku widocznej części poświaty (22.12.2026), żeby było jasne, że dalej coś jest.
        edge.classList.add('scroll-edge--arrow');
        edge.setAttribute('aria-hidden', 'true');
        document.body.appendChild(edge);
        tracked.set(el, { edge, ...ctx });
    });
    update();
}

function place(el, info) {
    const { edge } = info;
    const more = el.isConnected && el.scrollWidth - el.clientWidth > 2
        && Math.abs(el.scrollLeft) + el.clientWidth < el.scrollWidth - 2;
    if (!more) {
        edge.classList.remove('is-on');
        return;
    }
    const r = el.getBoundingClientRect();
    // Prawa krawędź bez pionowego suwaka (clientWidth), żeby poświata nie leżała na suwaku.
    const right = r.left + el.clientLeft + el.clientWidth;
    let top = r.top;
    let bottom = r.bottom;
    let left = Math.max(r.left, right - 48);
    let clipRight = Math.min(right, window.innerWidth);
    top = Math.max(top, 0);
    bottom = Math.min(bottom, window.innerHeight);
    for (const c of info.clips) {
        const cr = c.getBoundingClientRect();
        top = Math.max(top, cr.top);
        bottom = Math.min(bottom, cr.bottom);
        left = Math.max(left, cr.left);
        clipRight = Math.min(clipRight, cr.right);
    }
    if (bottom - top < 8 || clipRight - left < 8 || r.width === 0) {
        edge.classList.remove('is-on');
        return;
    }
    // Zaokrąglone rogi obszaru (lub karty, która go przycina) przy prawej krawędzi, żeby warstwa nie wystawała.
    let tr = 0;
    let br = 0;
    for (const n of [el, ...info.clips]) {
        const nr = n.getBoundingClientRect();
        if (Math.abs(nr.right - clipRight) < 2) {
            const cs = getComputedStyle(n);
            if (Math.abs(nr.top - top) < 2) {
                tr = Math.max(tr, parseFloat(cs.borderTopRightRadius) || 0);
            }
            if (Math.abs(nr.bottom - bottom) < 2) {
                br = Math.max(br, parseFloat(cs.borderBottomRightRadius) || 0);
            }
        }
    }
    edge.style.borderRadius = `0 ${tr}px ${br}px 0`;
    edge.style.zIndex = String(info.z);
    edge.style.transform = `translate(${left}px, ${top}px)`;
    edge.style.width = `${clipRight - left}px`;
    edge.style.height = `${bottom - top}px`;
    edge.classList.add('is-on');
}

let frame = 0;
function update() {
    if (frame) {
        return;
    }
    frame = requestAnimationFrame(() => {
        frame = 0;
        tracked.forEach((info, el) => place(el, info));
    });
}

let timer = null;
function later() {
    clearTimeout(timer);
    timer = setTimeout(scan, 150);
}

document.addEventListener('DOMContentLoaded', () => {
    scan();
    // Zmiany samych warstw poświaty (styl, is-on) nie wymagają ponownego szukania obszarów.
    new MutationObserver((list) => {
        if (list.some((m) => !(m.target instanceof Element && m.target.classList.contains('scroll-edge')))) {
            later();
        }
    }).observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['class', 'style', 'hidden'] });
});
document.addEventListener('livewire:navigated', later);
document.addEventListener('scroll', () => tracked.size && update(), { capture: true, passive: true });
window.addEventListener('resize', () => {
    update();
    later();
}, { passive: true });
phone.addEventListener?.('change', scan);
