// Publikacja na kanale WhatsApp (panel → Grafiki → Publikacja na WhatsApp, App\Support\WhatsAppQueue, 25.12.2026).
// WhatsApp nie ma API do kanałów, więc wpis wysyła admin: grafika powstaje tym samym kodem co w galerii i kolejce X
// (strona grafik kolejki w ukrytej ramce, window.shareCapture), a „Udostępnij” na telefonie otwiera systemowe okno
// udostępniania z obrazkiem i tekstem (Web Share API), w którym admin wybiera WhatsApp i swój kanał. Tekst trafia też
// do schowka, bo WhatsApp przy obrazku bywa, że gubi podpis. Na komputerze (bez udostępniania plików) obrazek idzie
// do schowka albo się pobiera, a kanał otwiera się w nowej karcie (WhatsApp Web).

import { openFrame } from './gallery-frame';

const toast = (text, variant = 'success') => window.dispatchEvent(new CustomEvent('ui-toast', { detail: { text, variant } }));

const download = (url, name) => {
    const a = document.createElement('a');
    a.href = url;
    a.download = name;
    document.body.appendChild(a);
    a.click();
    a.remove();
};

document.addEventListener('alpine:init', () => {
    window.Alpine.data('waQueue', (config) => ({
        // Obrazki po kluczu wpisu: { url, blob } albo { missing: true }.
        shots: {},
        loading: false,
        busy: null,

        init() {
            setTimeout(() => this.load(), 400);
            window.Livewire?.hook?.('commit', ({ succeed }) => succeed?.(() => setTimeout(() => this.load(), 0)));
        },

        shot(key) {
            return this.shots[key] || null;
        },

        async load(force = false) {
            if (this.loading) {
                return;
            }
            if (force) {
                Object.values(this.shots).forEach((s) => s.url && URL.revokeObjectURL(s.url));
                this.shots = {};
            }
            const wanted = [...this.$root.querySelectorAll('[data-wa-key]')].filter((el) => !this.shots[el.dataset.waKey]);
            if (wanted.length === 0) {
                return;
            }
            this.loading = true;
            for (const el of wanted) {
                const key = el.dataset.waKey;
                let frame = null;
                try {
                    frame = await openFrame(el.dataset.waUrl);
                    const win = frame.contentWindow;
                    for (const target of frame.contentDocument.querySelectorAll('[data-share-target]')) {
                        const button = target.querySelector('[data-share-title]');
                        if (button?.dataset.shareTitle?.trim() !== el.dataset.waGraphic || !win.shareCapture) {
                            continue;
                        }
                        const blob = await win.shareCapture(target, button.dataset.shareBrand || '');
                        this.shots[key] = { url: URL.createObjectURL(blob), blob };
                        break;
                    }
                } catch (e) {
                    console.warn('wa-queue', el.dataset.waUrl, e);
                } finally {
                    frame?.remove();
                }
                this.shots[key] ??= { missing: true };
            }
            this.loading = false;
        },

        async copy(text) {
            try {
                await navigator.clipboard.writeText(text);
                toast(config.textCopied);
            } catch (e) {
                toast(config.copyFailed, 'warning');
            }
        },

        // Zwraca true, gdy wpis poszedł (albo admin dostał wszystko do wklejenia), false po anulowaniu okna udostępniania.
        async share(key, text) {
            const shot = this.shot(key);
            const file = shot?.blob ? new File([shot.blob], config.fileName, { type: 'image/png' }) : null;
            // Bez await: iPhone pozwala otworzyć okno udostępniania tylko od razu po dotknięciu przycisku.
            navigator.clipboard?.writeText(text).catch(() => {});
            if (navigator.share && (!file || navigator.canShare?.({ files: [file] }))) {
                try {
                    await navigator.share(file ? { files: [file], text } : { text });
                    toast(config.shared);
                    return true;
                } catch (e) {
                    if (e?.name === 'AbortError') {
                        return false;
                    }
                    console.warn('wa-queue share', e);
                }
            }
            // Komputer: obrazek do schowka (zastępuje tekst, który admin skopiuje przyciskiem) albo pobranie, kanał w nowej karcie.
            let copied = false;
            if (shot?.blob && navigator.clipboard?.write && window.ClipboardItem) {
                try {
                    await navigator.clipboard.write([new ClipboardItem({ 'image/png': shot.blob })]);
                    copied = true;
                } catch (e) {
                    console.warn(e);
                }
            }
            if (shot?.url && !copied) {
                download(shot.url, config.fileName);
            }
            window.open(config.channel, '_blank', 'noopener');
            toast(copied ? config.desktopCopied : config.desktopDownloaded, 'warning');
            return true;
        },

        async publish(key, kind, matchday, text) {
            this.busy = key;
            try {
                if (await this.share(key, text)) {
                    await this.$wire.mark(kind, matchday);
                }
            } finally {
                this.busy = null;
            }
        },
    }));
});
