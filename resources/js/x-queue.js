// Kolejka publikacji na X (panel → Publikacja na X, App\Support\XQueue, 11.12.2026). Grafiki z kolejki to elementy
// [data-x-source][data-x-title]: strony z ich źródłami otwierają się po kolei w ukrytej ramce, a grafika o tym tytule
// zamienia się w obrazek tym samym kodem co przycisk udostępniania (window.shareCapture). Tytuł „*” to wszystkie
// grafiki strony (np. gwiazdy kolejki, których bywa raz jedna, raz kilka): każda ma wtedy własne „Opublikuj na X”,
// a wpis schodzi z kolejki po opublikowaniu (albo pominięciu) wszystkich. Gotowy tekst posta bierze się
// z data-share-text karty grafiki. „Opublikuj na X” kopiuje obrazek do schowka (zanim nowa karta zabierze stronie
// fokus, inaczej przeglądarka odmawia), otwiera nowy post na X z tekstem i zdejmuje grafikę z kolejki.

import { openFrame } from './gallery-frame';

const ALL = '*';

// Oznaczenia graczy (14.12.2026, App\Support\XAccounts): loginy z [data-x-handle] w grafice, w losowej kolejności,
// najwyżej config.maxMentions i tyle, ile zmieści się w limicie znaków X (adres liczy się jak link: 23 znaki).
const X_LIMIT = 280;
const xLength = (text) => text.replace(/(https?:\/\/)?([\w-]+\.)+[a-z]{2,}(\/\S*)?/gi, 'x'.repeat(23)).length;
const handlesIn = (target) => [...new Set([...target.querySelectorAll('[data-x-handle]')].map((el) => el.dataset.xHandle).filter(Boolean))];
const withMentions = (text, handles, max) => {
    const pool = [...(handles || [])];
    for (let i = pool.length - 1; i > 0; i--) {
        const j = Math.floor(Math.random() * (i + 1));
        [pool[i], pool[j]] = [pool[j], pool[i]];
    }
    let out = text;
    let added = 0;
    for (const handle of pool) {
        if (added >= max) {
            break;
        }
        const next = out + (added === 0 ? '\n\n' : ' ') + '@' + handle;
        if (xLength(next) > X_LIMIT) {
            continue;
        }
        out = next;
        added++;
    }
    return out;
};

const toast = (text, variant = 'success') => window.dispatchEvent(new CustomEvent('ui-toast', { detail: { text, variant } }));

document.addEventListener('alpine:init', () => {
    window.Alpine.data('xQueue', (sources, config) => ({
        // Obrazki po kluczu „źródło|tytuł”: { url, blob, text, title } albo { missing: true };
        // dla „źródło|*”: { many: [{ url, blob, text, title, done }] }.
        shots: {},
        loading: false,
        progress: '',

        init() {
            // Chwila na Livewire, zanim lista będzie gotowa (11.12.2026: bez tego obrazki robiły się dopiero po kliknięciu).
            setTimeout(() => this.load(), 400);
            document.addEventListener('livewire:navigated', () => setTimeout(() => this.load(), 400), { once: true });
            // Po każdej zmianie listy (np. „Wróć do kolejki”) dorabiamy obrazki grafik, których jeszcze nie ma.
            window.Livewire?.hook?.('commit', ({ succeed }) => succeed?.(() => setTimeout(() => this.load(), 0)));
        },

        shot(key) {
            return this.shots[key] || null;
        },

        many(key) {
            return this.shots[key]?.many || [];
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
                const all = titles.has(ALL);
                const many = [];
                this.progress = config.progress.replace(':page', source?.label || key).replace(':current', index).replace(':total', keys.length);
                if (source) {
                    let frame = null;
                    try {
                        frame = await openFrame(source.url);
                        const win = frame.contentWindow;
                        const found = [];
                        for (const target of frame.contentDocument.querySelectorAll('[data-share-target]')) {
                            const button = target.querySelector('[data-share-title]');
                            const title = button?.dataset.shareTitle?.trim();
                            if (!title || !win.shareCapture || target.getBoundingClientRect().width === 0) {
                                continue;
                            }
                            found.push(title);
                            if (!all && (!titles.has(title) || this.shots[key + '|' + title])) {
                                continue;
                            }
                            try {
                                const blob = await win.shareCapture(target, button.dataset.shareBrand || '');
                                const shot = { url: URL.createObjectURL(blob), blob, text: target.dataset.shareText || '', title, handles: handlesIn(target) };
                                if (titles.has(title)) {
                                    this.shots[key + '|' + title] = shot;
                                }
                                if (all) {
                                    many.push({ ...shot, done: false });
                                }
                            } catch (e) {
                                console.warn('x-queue', title, e);
                            }
                        }
                        const lost = [...titles].filter((t) => t !== ALL && !found.includes(t));
                        if (lost.length > 0) {
                            console.info('x-queue: not on the page', source.url, lost, 'found:', found);
                        }
                    } catch (e) {
                        console.warn('x-queue', source.url, e);
                    } finally {
                        frame?.remove();
                    }
                }
                if (all) {
                    this.shots[key + '|' + ALL] = many.length > 0 ? { many } : { missing: true };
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

        // Obrazek do schowka, nowy post na X w nowej karcie; bez schowka obrazek się pobiera.
        async share(shot, text) {
            let copied = false;
            if (shot?.blob && navigator.clipboard?.write && window.ClipboardItem) {
                try {
                    await navigator.clipboard.write([new ClipboardItem({ 'image/png': shot.blob })]);
                    copied = true;
                } catch (e) {
                    console.warn(e);
                }
            }
            text = withMentions(text, shot?.handles, config.maxMentions ?? 5);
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
        },

        async post(key, id, text) {
            await this.share(this.shot(key), text);
            await this.$wire.published(id);
        },

        // Jedna grafika z całej strony: po ostatniej (opublikowanej albo pominiętej) wpis schodzi z kolejki.
        async postOne(key, id, n, publish = true) {
            const item = this.many(key)[n];
            if (!item) {
                return;
            }
            if (publish) {
                await this.share(item, item.text || item.title + '\n\n' + config.signature);
            }
            item.done = true;
            if (this.many(key).every((g) => g.done)) {
                delete this.shots[key];
                await this.$wire.published(id);
            }
        },
    }));
});
