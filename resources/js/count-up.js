/*
 * Liczby, które „dobiegają” (16.12.2026): duże liczby (.font-display bez dzieci, np. punkty, miejsca, doświadczenie)
 * odliczają się od zera przy pierwszym pokazaniu na ekranie, a paski postępu (element z szerokością w % w zaokrąglonym
 * torze overflow-hidden) wypełniają się od lewej. Tylko wygląd: tekst i styl wracają do wartości z serwera.
 * Pomijamy x-text (Alpine pilnuje tekstu sam), godziny i wyniki z dwukropkiem oraz data-no-count.
 * Wyłączone przy „ogranicz ruch”.
 */
const NUMBER = /^([^\d:]*?)(\d{1,3}(?:[   ]\d{3})+|\d+)(,\d+)?([^\d:]*)$/;
const seen = new WeakSet();

function reduced() {
    return window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

function countUp(el) {
    const original = el.textContent;
    const match = original.trim().match(NUMBER);
    if (!match) {
        return;
    }
    const [, prefix, whole, fraction = '', suffix] = match;
    const separator = (whole.match(/[   ]/) || [''])[0];
    const decimals = fraction ? fraction.length - 1 : 0;
    const target = parseFloat(whole.replace(/[   ]/g, '') + (fraction ? '.' + fraction.slice(1) : ''));
    if (!Number.isFinite(target) || target === 0) {
        return;
    }
    const format = (value) => {
        const [int, dec] = value.toFixed(decimals).split('.');
        const grouped = separator ? int.replace(/\B(?=(\d{3})+(?!\d))/g, separator) : int;
        return prefix + grouped + (dec ? ',' + dec : '') + suffix;
    };
    const duration = Math.min(1100, 500 + target * 15);
    const start = performance.now();
    const step = (now) => {
        // Livewire mógł w międzyczasie podmienić tekst: wtedy przestajemy.
        if (!el.isConnected || el.dataset.countRun !== '1') {
            return;
        }
        const t = Math.min(1, (now - start) / duration);
        const eased = 1 - Math.pow(1 - t, 3);
        if (t < 1) {
            el.textContent = format(target * eased);
            requestAnimationFrame(step);
        } else {
            el.textContent = original;
            delete el.dataset.countRun;
        }
    };
    el.dataset.countRun = '1';
    el.textContent = format(0);
    requestAnimationFrame(step);
}

function fillBar(el) {
    el.animate([{ transform: 'scaleX(0)' }, { transform: 'scaleX(1)' }], {
        duration: 800,
        easing: 'cubic-bezier(0.2, 0.8, 0.2, 1)',
        fill: 'backwards',
    });
}

const observer = 'IntersectionObserver' in window
    ? new IntersectionObserver((entries) => {
        entries.forEach((entry) => {
            if (!entry.isIntersecting) {
                return;
            }
            observer.unobserve(entry.target);
            entry.target.dataset.countKind === 'bar' ? fillBar(entry.target) : countUp(entry.target);
        });
    }, { threshold: 0.4 })
    : null;

function scan() {
    if (!observer || reduced()) {
        return;
    }
    const root = document.querySelector('main') || document.body;
    root.querySelectorAll('.font-display').forEach((el) => {
        if (seen.has(el) || el.childElementCount > 0 || el.hasAttribute('x-text') || el.closest('[data-no-count]')) {
            return;
        }
        seen.add(el);
        if (NUMBER.test(el.textContent.trim())) {
            el.dataset.countKind = 'number';
            observer.observe(el);
        }
    });
    root.querySelectorAll('.overflow-hidden.rounded-full > [style*="width"]').forEach((el) => {
        if (seen.has(el) || el.closest('[data-no-count]') || !/width:\s*[\d.]+%/.test(el.getAttribute('style') || '')) {
            return;
        }
        seen.add(el);
        el.style.transformOrigin = 'left center';
        el.dataset.countKind = 'bar';
        observer.observe(el);
    });
}

document.addEventListener('DOMContentLoaded', () => setTimeout(scan, 50));
document.addEventListener('livewire:navigated', () => setTimeout(scan, 50));
