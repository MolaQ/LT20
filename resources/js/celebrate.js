/*
 * Nagroda za dokładny wynik (16.12.2026): gdy na stronie pojawi się kafelek [data-celebrate] (składnik „dokładny wynik”
 * pewny, tylko u właściciela zespołu: partials/live-side-card i live-team-panel), z jego miejsca wystrzeliwuje krótkie
 * konfetti w barwach klubu. Każdy klucz raz (localStorage), więc odświeżenie strony nie powtarza efektu.
 * Wyłączone przy „ogranicz ruch”.
 */
const STORE = 'ui-celebrated';

function done() {
    try {
        return JSON.parse(localStorage.getItem(STORE) || '[]');
    } catch {
        return [];
    }
}

function remember(key) {
    try {
        localStorage.setItem(STORE, JSON.stringify([...done(), key].slice(-50)));
    } catch {
        // tryb prywatny: trudno, efekt może się powtórzyć
    }
}

function confetti(x, y) {
    const style = getComputedStyle(document.documentElement);
    const colors = [style.getPropertyValue('--club-primary'), style.getPropertyValue('--club-accent'), '#ffffff', '#22c55e']
        .map((c) => c.trim())
        .filter(Boolean);
    const canvas = document.createElement('canvas');
    const ratio = Math.min(2, window.devicePixelRatio || 1);
    canvas.width = window.innerWidth * ratio;
    canvas.height = window.innerHeight * ratio;
    canvas.style.cssText = 'position:fixed;inset:0;width:100vw;height:100vh;pointer-events:none;z-index:60';
    document.body.appendChild(canvas);
    const ctx = canvas.getContext('2d');
    ctx.scale(ratio, ratio);
    const pieces = Array.from({ length: 110 }, () => {
        const angle = -Math.PI / 2 + (Math.random() - 0.5) * Math.PI * 0.9;
        const speed = 6 + Math.random() * 9;
        return {
            x, y,
            vx: Math.cos(angle) * speed,
            vy: Math.sin(angle) * speed,
            size: 5 + Math.random() * 6,
            spin: Math.random() * Math.PI,
            vs: (Math.random() - 0.5) * 0.4,
            color: colors[Math.floor(Math.random() * colors.length)],
        };
    });
    const start = performance.now();
    const frame = (now) => {
        const t = now - start;
        ctx.clearRect(0, 0, canvas.width, canvas.height);
        ctx.globalAlpha = Math.max(0, 1 - Math.max(0, t - 1200) / 600);
        pieces.forEach((p) => {
            p.vy += 0.32;
            p.vx *= 0.985;
            p.x += p.vx;
            p.y += p.vy;
            p.spin += p.vs;
            ctx.save();
            ctx.translate(p.x, p.y);
            ctx.rotate(p.spin);
            ctx.fillStyle = p.color;
            ctx.fillRect(-p.size / 2, -p.size / 4, p.size, p.size / 2);
            ctx.restore();
        });
        if (t < 1800) {
            requestAnimationFrame(frame);
        } else {
            canvas.remove();
        }
    };
    requestAnimationFrame(frame);
}

function scan() {
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        return;
    }
    const seen = done();
    document.querySelectorAll('[data-celebrate]').forEach((el) => {
        const key = el.dataset.celebrate;
        if (!key || seen.includes(key) || el.offsetParent === null) {
            return;
        }
        remember(key);
        seen.push(key);
        const box = el.getBoundingClientRect();
        el.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        setTimeout(() => {
            const r = el.getBoundingClientRect();
            confetti(r.left + r.width / 2, r.top + r.height / 2 || box.top);
            window.ui?.vibrate?.();
        }, 350);
    });
}

let timer = null;
const later = () => {
    clearTimeout(timer);
    timer = setTimeout(scan, 300);
};

document.addEventListener('DOMContentLoaded', () => {
    later();
    new MutationObserver(later).observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['data-celebrate'] });
});
document.addEventListener('livewire:navigated', later);
