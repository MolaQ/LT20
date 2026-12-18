/*
 * Lekkie wejścia (18.12.2026): element z data-reveal dostaje klasę is-in, gdy pierwszy raz pojawi się na ekranie
 * (IntersectionObserver, bez nasłuchiwania przewijania). Samą animację robi CSS (app.css, [data-reveal]): tylko
 * transform i opacity, jeden raz. Przy „ogranicz ruch” klasa dochodzi od razu, a CSS i tak nic nie animuje.
 */
let observer = null;

function observe() {
    const fresh = document.querySelectorAll('[data-reveal]:not(.is-in):not([data-reveal-seen])');
    if (fresh.length === 0) {
        return;
    }
    if (!('IntersectionObserver' in window) || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        fresh.forEach((el) => el.classList.add('is-in'));
        return;
    }
    observer ??= new IntersectionObserver((entries) => {
        entries.forEach((entry) => {
            if (entry.isIntersecting) {
                entry.target.classList.add('is-in');
                observer.unobserve(entry.target);
            }
        });
    }, { rootMargin: '0px 0px -8% 0px' });
    fresh.forEach((el) => {
        el.setAttribute('data-reveal-seen', '');
        observer.observe(el);
    });
}

let timer = null;
const later = () => {
    clearTimeout(timer);
    timer = setTimeout(observe, 120);
};

document.addEventListener('DOMContentLoaded', () => {
    observe();
    new MutationObserver(later).observe(document.body, { childList: true, subtree: true });
});
document.addEventListener('livewire:navigated', later);
