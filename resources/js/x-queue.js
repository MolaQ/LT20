// Kolejka publikacji na X (panel → Publikacja na X, App\Support\XQueue, 11.12.2026). Grafiki z kolejki to elementy
// [data-x-source][data-x-title]: strony z ich źródłami otwierają się po kolei w ukrytej ramce, a grafika o tym tytule
// zamienia się w obrazek tym samym kodem co przycisk udostępniania (window.shareCapture). Gotowy tekst posta bierze
// się z data-share-text karty grafiki. „Opublikuj na X” kopiuje obrazek do schowka (zanim nowa karta zabierze stronie
// fokus, inaczej przeglądarka odmawia), otwiera nowy post na X z tekstem i zdejmuje grafikę z kolejki.

import { openFrame } from './gallery-frame';

const toast = (text, variant = 'success') => window.dispatchEvent(new CustomEvent('ui-toast', { detail: { text, variant } }));

document.addEventListener('alpine:init', () => {
    window.Alpine.data('xQueue', (sources, config) => ({
        // Obrazki po kluczu „źródło|tytuł”: { url, blob, text } albo { missing: true }.
        shots: {},
        loading: false,
        progress: '',

        init() {
            this.$nextTick(() => this.load());
            // Po każdej zmianie listy (np. „Wróć do kolejki”) dorabiamy obrazki grafik, których jeszcze nie ma.
            window.Livewire?.hook?.('commit', ({ succeed }) => succeed(() => setTimeout(() => this.load(), 0)));
        },

        shot(key) {
            return this.shots[key] || null;
        },

        wanted() {
            return [...this.$root.querySelectorAll('[data-x-source]')].map((el) => ({ source: el.dataset.xSource, title: el.dataset.xTitle }));
        },

        async load(force = false) {
            if (this.loading) {
                return;
            }
            if (force) {
                Object.values(this.shots).forEach((s) => s.url && URL.revokeObjectURL(s.url));
                this.shots = {};
            }
            const wanted = this.wanted().filter((w) => !this.shots[w.source + '|' + w.title]);
            const bySource = {};
            wanted.forEach((w) => (bySource[w.source] ??= new Set()).add(w.title));
            const keys = Object.keys(bySource);
            if (keys.length === 0) {
                return;
            }
            this.loading = true;
            let index = 0;
            for (const key of keys) {
                index++;
                const source = sources.find((s) => s.key === key);
                const titles = bySource[key];
                this.progress = config.progress.replace(':page', source?.label || key).replace(':current', index).replace(':total', keys.length);
                if (source) {
                    let frame = null;
                    try {
                        frame = await openFrame(source.url);
                        const win = frame.contentWindow;
                        for (const target of frame.contentDocument.querySelectorAll('[data-share-target]')) {
                            const button = target.querySelector('[data-share-title]');
                            const title = button?.dataset.shareTitle;
                            if (!title || !titles.has(title) || this.shots[key + '|' + title] || !win.shareCapture || target.getBoundingClientRect().width === 0) {
                                continue;
                            }
                            try {
                                const blob = await win.shareCapture(target, button.dataset.shareBrand || '');
                                this.shots[key + '|' + title] = { url: URL.createObjectURL(blob), blob, text: target.dataset.shareText || '' };
                            } catch (e) {
                                console.warn('x-queue', title, e);
                            }
                        }
                    } catch (e) {
                        console.warn('x-queue', source.url, e);
                    } finally {
                        frame?.remove();
                    }
                }
                // Grafika, której strona dziś nie pokazuje (np. brak danych po kolejce).
                titles.forEach((title) => (this.shots[key + '|' + title] ??= { missing: true }));
            }
            this.loading = false;
            this.progress = '';
        },

        text(key, typed, fallback) {
            return typed ?? (this.shot(key)?.text || fallback);
        },

        async post(key, id, text) {
            const shot = this.shot(key);
            let copied = false;
            if (shot?.blob && navigator.clipboard?.write && window.ClipboardItem) {
                try {
                    await navigator.clipboard.write([new ClipboardItem({ 'image/png': shot.blob })]);
                    copied = true;
                } catch (e) {
                    console.warn(e);
                }
            }
            window.open('https://x.com/intent/post?text=' + encodeURIComponent(text), '_blank', 'noopener');
            if (!copied && shot?.blob) {
                const a = document.createElement('a');
                a.href = shot.url;
                a.download = 'lechtyper-x.png';
                document.body.appendChild(a);
                a.click();
                a.remove();
            }
            toast(copied ? config.copied : config.downloaded, copied ? 'success' : 'warning');
            await this.$wire.published(id);
        },
    }));
});
