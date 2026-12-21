/*
 * Poświaty przy krawędziach obszarów przewijanych w bok (22.12.2026), na telefonie: ta sama co w tabelach wyścigu
 * o nagrody (app.css, .scroll-edge): najmocniejsza w połowie widocznej wysokości, w ciemnym motywie w kolorze klubu.
 * Prawa świeci, dopóki jest co przewijać w prawo, lewa, gdy jest do czego wrócić (w środku obie naraz). Na środku
 * każdej jest strzałka; jej naciśnięcie przesuwa obszar w tę stronę. W tabeli z nieruchomą kolumną lewa poświata
 * zaczyna się za tą kolumną.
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

/** @type {Map<Element, {left: HTMLElement, right: HTMLElement, clips: Element[], z: number, sticky: Element[]}>} */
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

function makeEdge(el, side) {
    const edge = document.createElement('div');
    edge.className = `scroll-edge scroll-edge--${side}`;
    edge.dataset.noSwipe = '';
    // Strzałka na środku widocznej części poświaty (22.12.2026): naciśnięcie przesuwa obszar w jej stronę.
    const arrow = document.createElement('button');
    arrow.type = 'button';
    arrow.className = 'scroll-edge__arrow';
    arrow.tabIndex = -1;
    arrow.setAttribute('aria-hidden', 'true');
    arrow.addEventListener('click', () => {
        el.scrollBy({ left: (side === 'right' ? 1 : -1) * el.clientWidth * 0.7, behavior: 'smooth' });
    });
    edge.appendChild(arrow);
    document.body.appendChild(edge);
    return edge;
}

/** Nieruchome kolumny z lewej (sticky, z jednego wiersza): lewa poświata zaczyna się za ostatnią z nich. */
function stickyColumns(el) {
    for (const n of el.querySelectorAll('.sticky')) {
        if (getComputedStyle(n).position === 'sticky') {
            const row = n.parentElement;
            return [...row.children].filter((c) => c.classList.contains('sticky'));
        }
    }
    return [];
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
            info.left.remove();
            info.right.remove();
            tracked.delete(el);
        }
    });
    found.forEach((el) => {
        let info = tracked.get(el);
        if (!info) {
            info = { left: makeEdge(el, 'left'), right: makeEdge(el, 'right') };
            tracked.set(el, info);
        }
        Object.assign(info, context(el), { sticky: stickyColumns(el) });
        const dark = onDark(el);
        info.left.classList.toggle('scroll-edge--light', dark);
        info.right.classList.toggle('scroll-edge--light', dark);
    });
    update();
}

const WIDTH = 48;

function placeSide(el, info, side, show) {
    const edge = info[side];
    if (!show) {
        edge.classList.remove('is-on');
        return;
    }
    const r = el.getBoundingClientRect();
    // Krawędzie bez pionowego suwaka (clientWidth), żeby poświata nie leżała na suwaku.
    const innerLeft = r.left + el.clientLeft;
    const innerRight = innerLeft + el.clientWidth;
    let top = Math.max(r.top, 0);
    let bottom = Math.min(r.bottom, window.innerHeight);
    let clipLeft = Math.max(innerLeft, 0);
    let clipRight = Math.min(innerRight, window.innerWidth);
    for (const c of info.clips) {
        const cr = c.getBoundingClientRect();
        top = Math.max(top, cr.top);
        bottom = Math.min(bottom, cr.bottom);
        clipLeft = Math.max(clipLeft, cr.left);
        clipRight = Math.min(clipRight, cr.right);
    }
    if (side === 'left') {
        for (const n of info.sticky) {
            const sr = n.isConnected ? n.getBoundingClientRect() : null;
            if (sr && sr.width > 0 && sr.right < innerRight - WIDTH) {
                clipLeft = Math.max(clipLeft, sr.right);
            }
        }
    }
    const left = side === 'right' ? Math.max(clipLeft, clipRight - WIDTH) : clipLeft;
    const right = side === 'right' ? clipRight : Math.min(clipRight, clipLeft + WIDTH);
    if (bottom - top < 8 || right - left < 8 || r.width === 0) {
        edge.classList.remove('is-on');
        return;
    }
    // Zaokrąglone rogi obszaru (lub karty, która go przycina) przy tej krawędzi, żeby warstwa nie wystawała.
    let tr = 0;
    let br = 0;
    for (const n of [el, ...info.clips]) {
        const nr = n.getBoundingClientRect();
        const x = side === 'right' ? right : left;
        if (Math.abs(nr[side] - x) < 2) {
            const cs = getComputedStyle(n);
            const h = side === 'right' ? 'Right' : 'Left';
            if (Math.abs(nr.top - top) < 2) {
                tr = Math.max(tr, parseFloat(cs[`borderTop${h}Radius`]) || 0);
            }
            if (Math.abs(nr.bottom - bottom) < 2) {
                br = Math.max(br, parseFloat(cs[`borderBottom${h}Radius`]) || 0);
            }
        }
    }
    // Lewa warstwa jest lustrzanym odbiciem prawej (scale: -1 1), więc jej rogi też liczą się „z prawej”.
    edge.style.borderRadius = `0 ${tr}px ${br}px 0`;
    edge.style.zIndex = String(info.z);
    // Położenie przez left/top, nie transform: lustro lewej warstwy (scale) odbiłoby też przesunięcie.
    edge.style.left = `${left}px`;
    edge.style.top = `${top}px`;
    edge.style.width = `${right - left}px`;
    edge.style.height = `${bottom - top}px`;
    edge.classList.add('is-on');
}

function place(el, info) {
    const live = el.isConnected && el.scrollWidth - el.clientWidth > 2;
    const x = Math.abs(el.scrollLeft);
    placeSide(el, info, 'left', live && x > 2);
    placeSide(el, info, 'right', live && x + el.clientWidth < el.scrollWidth - 2);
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
        if (list.some((m) => !(m.target instanceof Element && m.target.closest('.scroll-edge')))) {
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
