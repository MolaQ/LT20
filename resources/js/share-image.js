// Obrazek na sociale (premium, Admin zawsze): przycisk x-share-image robi PNG z najbliższego elementu
// z atrybutem data-share-target (tabela, wyniki, kolejka, news...). Zdjęcie robi się z oczyszczonej kopii
// (cleanCopy) z klasą is-sharing, bez elementów [data-share-hide] i ze stopką z adresem strony.
// Gotowy obrazek pokazuje się w podglądzie (02.12.2026, bez otwierania X w nowej karcie): „Kopiuj grafikę” wkłada
// obrazek do schowka, „Kopiuj tekst” gotowy tekst posta (tytuł i labels.text, np. „#LechTYPER lechtyper.pl”),
// obok „Pobierz”, a na telefonie systemowe „Udostępnij” (obraz z tekstem, np. do WhatsAppa). Wkleja się wszędzie:
// post na X, Facebook, wiadomość na WhatsAppie. Obraz i tekst w jednym schowku nie działają (X i Facebook
// wklejają z niego tylko jedno), stąd dwa przyciski. Biblioteka html-to-image ładuje się przy najechaniu na przycisk (osobny plik po npm run build).

import { handlesIn, withMentions } from './x-mentions';

const slug = (text) =>
    String(text)
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .replace(/ł/g, 'l')
        .replace(/Ł/g, 'L')
        .replace(/[^a-zA-Z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .toLowerCase()
        .slice(0, 60) || 'lechtyper';

const toast = (text, variant = 'danger') => window.dispatchEvent(new CustomEvent('ui-toast', { detail: { text, variant } }));

let library = null;
const loadLibrary = () => (library ??= import('html-to-image'));

// Podgląd gotowego obrazka (zwykły DOM ze stylami w atrybutach, bez zależności od klas Tailwinda).
const showPreview = (blob, file, labels) => {
    // Tekst posta: tytuł obrazka (albo własny tekst z labels.post), pusta linia i podpis gry (czytelniej niż wszystko w jednej linii).
    const fullText = (labels.post || labels.title) + '\n\n' + labels.text;
    const url = URL.createObjectURL(blob);
    const overlay = document.createElement('div');
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', 'true');
    overlay.setAttribute('aria-label', labels.title);
    overlay.style.cssText =
        'position:fixed;inset:0;z-index:200;display:flex;align-items:center;justify-content:center;padding:16px;background:rgba(10,20,40,.6)';

    const box = document.createElement('div');
    box.style.cssText =
        'display:flex;flex-direction:column;gap:12px;max-width:min(640px,100%);max-height:100%;min-height:0;overflow-y:auto;overscroll-behavior:contain;-webkit-overflow-scrolling:touch;padding:16px;border-radius:16px;background:var(--ui-surface,#fff);color:var(--ui-ink,#0d1a33);box-shadow:0 20px 50px rgba(0,0,0,.3)';

    const heading = document.createElement('div');
    heading.textContent = labels.title;
    heading.style.cssText = 'font-weight:600;font-size:15px';

    const img = document.createElement('img');
    img.src = url;
    img.alt = '';
    img.style.cssText = 'display:block;max-width:100%;max-height:60vh;object-fit:contain;border-radius:10px;border:1px solid var(--ui-line,#d6dfee)';

    // Instrukcja (po kliknięciu zamienia się w wynik: skopiowane albo zapisane).
    const note = document.createElement('p');
    note.textContent = labels.steps;
    note.style.cssText = 'margin:0;padding:10px 12px;border-radius:10px;font-size:13px;line-height:1.45;background:rgba(11,78,162,.08)';

    // Tekst posta do podejrzenia (zaznaczalny, kopiuje go przycisk „Kopiuj tekst”).
    const textBox = document.createElement('pre');
    textBox.textContent = fullText;
    // Administrator może poprawić tekst przed wpisem na Facebooku.
    if (labels.facebookUrl) {
        textBox.contentEditable = 'plaintext-only';
        textBox.style.userSelect = 'text';
    }
    textBox.style.cssText =
        'margin:0;padding:8px 12px;border-radius:10px;font:13px/1.45 inherit;white-space:pre-wrap;user-select:all;border:1px dashed var(--ui-line,#d6dfee)';

    const done = (text, good = true) => {
        note.textContent = text;
        note.style.background = good ? 'rgba(22,163,74,.12)' : 'rgba(245,158,11,.15)';
        note.style.fontWeight = '600';
        toast(text, good ? 'success' : 'warning');
    };

    // Kliknięcie pola z tekstem od razu kopiuje tekst (06.12.2026), jak przycisk „Kopiuj tekst”.
    textBox.style.cursor = 'copy';
    textBox.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(textBox.textContent);
            done(labels.textCopied);
        } catch (e) {
            console.warn(e);
            getSelection()?.selectAllChildren(textBox);
            done(labels.copyFailedText, false);
        }
    });

    const buttons = document.createElement('div');
    buttons.style.cssText = 'display:flex;flex-wrap:wrap;gap:8px;justify-content:flex-end';

    const button = (text, primary, onClick) => {
        const b = document.createElement('button');
        b.type = 'button';
        b.textContent = text;
        b.style.cssText =
            'height:40px;padding:0 16px;border-radius:12px;font-weight:600;font-size:14px;cursor:pointer;' +
            (primary ? 'border:0;background:var(--ui-club,#0b4ea2);color:var(--ui-club-ink,#fff)' : 'border:1px solid var(--ui-line,#d6dfee);background:transparent;color:inherit');
        b.addEventListener('click', onClick);
        buttons.appendChild(b);

        return b;
    };

    const close = () => {
        overlay.remove();
        URL.revokeObjectURL(url);
        document.removeEventListener('keydown', onKey);
    };
    const onKey = (e) => e.key === 'Escape' && close();

    button(labels.close, false, close);
    button(labels.download, false, () => {
        const a = document.createElement('a');
        a.href = url;
        a.download = file.name;
        document.body.appendChild(a);
        a.click();
        a.remove();
    });
    button(labels.copyText, false, async () => {
        try {
            await navigator.clipboard.writeText(textBox.textContent);
            done(labels.textCopied);
        } catch (e) {
            console.warn(e);
            // Bez dostępu do schowka: tekst zaznaczony, wystarczy Ctrl+C.
            getSelection()?.selectAllChildren(textBox);
            done(labels.copyFailedText, false);
        }
    });
    // Grafika do schowka; gdy przeglądarka nie pozwala (np. Firefox), zapisuje się jako plik do dołączenia.
    button(labels.copyImage, true, async () => {
        if (navigator.clipboard?.write && window.ClipboardItem) {
            try {
                await navigator.clipboard.write([new ClipboardItem({ 'image/png': blob })]);
                done(labels.imageCopied);

                return;
            } catch (e) {
                console.warn(e);
            }
        }
        const a = document.createElement('a');
        a.href = url;
        a.download = file.name;
        document.body.appendChild(a);
        a.click();
        a.remove();
        done(labels.copyFailed, false);
    });
    // „Opublikuj na X” (wraca 11.12.2026): obrazek do schowka (zanim nowa karta zabierze stronie fokus), potem nowy post
    // na X z tekstem w nowej karcie; w poście wystarczy Ctrl+V. Bez dostępu do schowka obrazek się pobiera.
    if (labels.x) {
        button(labels.x, false, async () => {
            let copied = false;
            if (navigator.clipboard?.write && window.ClipboardItem) {
                try {
                    await navigator.clipboard.write([new ClipboardItem({ 'image/png': blob })]);
                    copied = true;
                } catch (e) {
                    console.warn(e);
                }
            }
            // Oznaczenia graczy z grafiki (2.4.132, App\Support\XAccounts): tylko w poście na X, nie w tekście do skopiowania
            // ani na Facebooku. Loginy ([data-x-handle]) strona dostaje tylko dla Admina, więc u graczy lista jest pusta.
            const xText = labels.handles?.length ? withMentions(textBox.textContent, labels.handles, labels.maxMentions ?? 50) : textBox.textContent;
            window.open('https://x.com/intent/post?text=' + encodeURIComponent(xText), '_blank', 'noopener');
            if (!copied) {
                const a = document.createElement('a');
                a.href = url;
                a.download = file.name;
                document.body.appendChild(a);
                a.click();
                a.remove();
            }
            done(copied ? labels.xPaste : labels.copyFailed, copied);
        });
    }
    // Systemowe „Udostępnij” tylko na telefonie i tablecie: na komputerze z Windows okno udostępniania często
    // kończy się komunikatem „Spróbuj ponownie” (18.11.2026), tam lepsze są przyciski kopiowania.
    const touch = window.matchMedia?.('(pointer: coarse)').matches;
    if (touch && navigator.canShare?.({ files: [file] })) {
        button(labels.share, false, async () => {
            try {
                await navigator.share({ files: [file], title: labels.title, text: textBox.textContent });
            } catch (e) {
                // Zamknięte okno udostępniania to nie błąd.
                if (e.name !== 'AbortError') {
                    console.error(e);
                    toast(labels.error);
                }
            }
        });
    }

    // Administrator z podłączoną stroną: wpis na Facebooku z tą grafiką i tekstem z pola (App\Support\Facebook).
    if (labels.facebookUrl) {
        const fb = button(labels.facebook, false, async () => {
            if (!confirm(labels.facebookConfirm)) {
                return;
            }
            fb.disabled = true;
            fb.textContent = labels.facebookBusy;
            try {
                const form = new FormData();
                form.append('image', file);
                form.append('message', textBox.textContent);
                const response = await fetch(labels.facebookUrl, {
                    method: 'POST',
                    body: form,
                    headers: { 'X-CSRF-TOKEN': labels.facebookToken, Accept: 'application/json' },
                    credentials: 'same-origin',
                });
                const data = await response.json().catch(() => ({}));
                done(data.message || labels.error, Boolean(data.ok));
            } catch (e) {
                console.error(e);
                done(labels.error, false);
            } finally {
                fb.disabled = false;
                fb.textContent = labels.facebook;
            }
        });
    }

    // Zaplanowanie tej grafiki na Facebooku na wybrany termin (App\Support\SocialSchedules).
    let scheduleRow = null;
    if (labels.scheduleUrl) {
        scheduleRow = document.createElement('label');
        scheduleRow.style.cssText = 'display:flex;flex-wrap:wrap;align-items:center;gap:8px;font-size:13px';
        const caption = document.createElement('span');
        caption.textContent = labels.scheduleWhen;
        const when = document.createElement('input');
        when.type = 'datetime-local';
        when.value = labels.scheduleDefault;
        when.style.cssText = 'height:40px;padding:0 10px;border-radius:12px;border:1px solid var(--ui-line,#d6dfee);background:transparent;color:inherit;font:inherit';
        const plan = document.createElement('button');
        plan.type = 'button';
        plan.textContent = labels.schedule;
        plan.style.cssText = 'height:40px;padding:0 16px;border-radius:12px;font-weight:600;font-size:14px;cursor:pointer;border:1px solid var(--ui-line,#d6dfee);background:transparent;color:inherit';
        plan.addEventListener('click', async () => {
            if (!when.value) {
                when.focus();

                return;
            }
            plan.disabled = true;
            try {
                const form = new FormData();
                form.append('image', file);
                form.append('message', textBox.textContent);
                form.append('publish_at', when.value);
                const response = await fetch(labels.scheduleUrl, {
                    method: 'POST',
                    body: form,
                    headers: { 'X-CSRF-TOKEN': labels.facebookToken, Accept: 'application/json' },
                    credentials: 'same-origin',
                });
                const data = await response.json().catch(() => ({}));
                done(data.message || labels.error, Boolean(data.ok));
            } catch (e) {
                console.error(e);
                done(labels.error, false);
            } finally {
                plan.disabled = false;
            }
        });
        scheduleRow.append(caption, when, plan);
    }

    overlay.addEventListener('click', (e) => e.target === overlay && close());
    document.addEventListener('keydown', onKey);
    box.append(heading, img, note, textBox, ...(scheduleRow ? [scheduleRow] : []), buttons);
    // Na telefonie okno bywa wyższe od ekranu: części nie ściskają się, tylko całe okno się przewija.
    for (const child of box.children) child.style.flexShrink = '0';
    overlay.appendChild(box);
    document.body.appendChild(overlay);
    buttons.lastChild.focus();
};

// Kopia elementu do zdjęcia. Biblioteka zapisuje element jako obrazek SVG, a w SVG nie wolno używać atrybutów
// o nazwach z „:” i „@” (wire:click, @click, :class z Livewire i Alpine): przeglądarka odrzucała wtedy cały obrazek
// („error”). Kopia bez nich, bez [data-share-hide] i <template>, leży poza ekranem obok oryginału, więc dziedziczy
// te same kolory i zmienne CSS.
const cleanCopy = (target) => {
    const copy = target.cloneNode(true);
    copy.querySelectorAll('[data-share-hide], template, script').forEach((node) => node.remove());
    for (const el of [copy, ...copy.querySelectorAll('*')]) {
        for (const attr of [...el.attributes]) {
            if (!/^[a-zA-Z_][a-zA-Z0-9_.-]*$/.test(attr.name)) {
                el.removeAttribute(attr.name);
            }
        }
    }
    copy.removeAttribute('id');
    copy.classList.add('is-sharing');
    // Grafika o stałej szerokości może być na ekranie przeskalowana (transform), więc liczy się szerokość układu.
    copy.style.width = (target.dataset.shareSize ? target.offsetWidth : target.getBoundingClientRect().width) + 'px';
    copy.style.transform = 'none';
    copy.style.margin = '0';

    const holder = document.createElement('div');
    holder.setAttribute('aria-hidden', 'true');
    holder.style.cssText = 'position:fixed;left:-10000px;top:0;pointer-events:none';
    holder.appendChild(copy);
    target.parentNode.appendChild(holder);

    // Przewijane pola (tabela z suwakami) rozwijamy na całą treść, żeby na obrazku nie było pasków przewijania
    // ani uciętych wierszy i kolumn.
    for (const el of copy.querySelectorAll('*')) {
        const style = getComputedStyle(el);
        if (/(auto|scroll)/.test(style.overflowX + style.overflowY)) {
            el.style.overflow = 'visible';
            el.style.maxHeight = 'none';
            el.style.maxWidth = 'none';
            el.style.height = 'auto';
        }
    }
    // Szeroka tabela: kopia rośnie o tyle, ile brakuje najbardziej ściśniętemu elementowi (nie w grafikach o stałym
    // rozmiarze: tam skrócone napisy z wielokropkiem rozszerzały kadr i psuły proporcje).
    const missing = Math.max(0, ...[copy, ...copy.querySelectorAll('*')].map((el) => el.scrollWidth - el.clientWidth));
    if (missing > 0 && !target.dataset.shareSize) {
        copy.style.width = Math.ceil(copy.getBoundingClientRect().width + missing) + 'px';
    }

    return { holder, copy };
};

// Obrazek pod X (06.12.2026): wklejona grafika nie chciała się publikować ani z posta, ani ze szkicu. X przyjmuje
// PNG do 5 MB, a zrzut wysokiej tabeli w podwójnej rozdzielczości potrafi być większy. Dlatego dłuższy bok najwyżej
// 2048 px, tło bez przezroczystości i, gdy plik dalej jest za duży, kolejne zmniejszenia aż do zapasu poniżej limitu.
const MAX_SIDE = 2048;
const MAX_BYTES = 4.5 * 1024 * 1024;
const fitForSocial = async (blob) => {
    if (!window.createImageBitmap) {
        return blob;
    }
    const bitmap = await createImageBitmap(blob);
    try {
        let scale = Math.min(1, MAX_SIDE / Math.max(bitmap.width, bitmap.height));
        let out = blob;
        for (let attempt = 0; attempt < 6; attempt++) {
            const canvas = document.createElement('canvas');
            canvas.width = Math.max(1, Math.round(bitmap.width * scale));
            canvas.height = Math.max(1, Math.round(bitmap.height * scale));
            const ctx = canvas.getContext('2d');
            ctx.fillStyle = getComputedStyle(document.body).backgroundColor || '#0b1220';
            ctx.fillRect(0, 0, canvas.width, canvas.height);
            ctx.imageSmoothingQuality = 'high';
            ctx.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
            out = await new Promise((resolve) => canvas.toBlob(resolve, 'image/png'));
            if (!out || out.size <= MAX_BYTES) {
                break;
            }
            scale *= 0.8;
        }

        return out || blob;
    } finally {
        bitmap.close?.();
    }
};

// Zdjęcie elementu [data-share-target] jako PNG (Blob). Używa go przycisk udostępniania i galeria grafik
// w panelu Facebooka (window.shareCapture, wołane z ukrytej ramki ze stroną serwisu).
const capture = async (target, brand) => {
    const footer = document.createElement('div');
    footer.className = 'share-footer';
    footer.textContent = brand + ' · ' + new Date().toLocaleDateString('pl-PL');

    const { toBlob } = await loadLibrary();
    const { holder, copy } = cleanCopy(target);
    try {
        // Grafika o stałej szerokości (data-share-size, np. grafiki kolejki 1080 px): bez stopki,
        // bo ma własną markę, a skala obrazka wynika z żądanej szerokości.
        const size = Number(target.dataset.shareSize || 0);
        if (!size) {
            copy.appendChild(footer);
        }

        const options = {
            pixelRatio: size ? size / target.offsetWidth : 2,
            // Obrazek, który się nie wczyta (np. z innej domeny), zamienia się w przezroczysty zamiast przerywać zdjęcie.
            imagePlaceholder: 'data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==',
            backgroundColor: getComputedStyle(document.body).backgroundColor,
        };
        let blob = null;
        try {
            blob = await toBlob(copy, options);
        } catch (e) {
            // Czcionki, których nie da się wczytać, nie mogą blokować obrazka: druga próba bez nich.
            console.warn(e);
            blob = await toBlob(copy, { ...options, skipFonts: true });
        }
        if (!blob) {
            throw new Error('empty image');
        }

        try {
            return await fitForSocial(blob);
        } catch (e) {
            console.warn(e);

            return blob;
        }
    } finally {
        holder.remove();
    }
};

window.shareCapture = capture;

document.addEventListener('alpine:init', () => {
    window.Alpine.data('shareImage', (title, brand, labels) => ({
        busy: false,

        // Najechanie albo dotknięcie przycisku: biblioteka zaczyna się ładować, zanim padnie kliknięcie.
        prepare() {
            loadLibrary().catch(() => {});
        },

        async make() {
            // data-share-for="#id": grafika przygotowana osobno (np. karta 4:5 tabeli nagród poza ekranem) zamiast otoczenia przycisku.
            const target = this.$el.dataset.shareFor ? document.querySelector(this.$el.dataset.shareFor) : this.$el.closest('[data-share-target]');
            if (!target || this.busy) {
                return;
            }
            this.busy = true;

            try {
                const blob = await capture(target, brand);
                showPreview(blob, new File([blob], slug(title) + '.png', { type: 'image/png' }), { ...labels, title, handles: handlesIn(target) });
            } catch (e) {
                // Szczegóły błędu w konsoli (F12) i w dymku, żeby łatwiej było zgłosić problem.
                console.error('share-image', e);
                const reason = e instanceof Error ? e.message : e?.type ?? String(e);
                toast(labels.error + (reason ? ' (' + reason + ')' : ''));
            } finally {
                this.busy = false;
            }
        },
    }));

    // „Udostępnij na X” jednym kliknięciem (x-share-on-x, 23.12.2026): grafika robi się zawczasu (gdy przycisk pojawi się
    // na ekranie), żeby kliknięcie od razu mogło użyć schowka i otworzyć nową kartę (przeglądarki pozwalają na to tylko
    // chwilę po kliknięciu). Telefon: systemowe „Udostępnij” z grafiką i tekstem (wybiera się aplikację X). Komputer:
    // grafika do schowka i nowy post na X z gotowym tekstem i linkiem do gry; w poście wystarczy Ctrl+V. X nie pozwala
    // dołączyć obrazka adresem posta, stąd wklejanie. Bez dostępu do schowka grafika się pobiera.
    window.Alpine.data('shareOnX', (selector, brand, labels) => ({
        busy: false,
        blob: null,
        pending: null,

        init() {
            if (!('IntersectionObserver' in window)) {
                return;
            }
            const observer = new IntersectionObserver((entries) => {
                if (entries.some((entry) => entry.isIntersecting)) {
                    observer.disconnect();
                    setTimeout(() => this.prepare(), 400);
                }
            });
            observer.observe(this.$el);
        },

        target() {
            return document.querySelector(selector);
        },

        // Tekst posta z oznaczeniami graczy z grafiki (2.4.132; loginy strona ma tylko u Admina).
        text() {
            const target = this.target();
            const handles = target ? handlesIn(target) : [];

            return handles.length ? withMentions(labels.post, handles, labels.maxMentions ?? 50) : labels.post;
        },

        // Jedna grafika na wczytanie strony; kolejne wywołania czekają na tę samą.
        prepare() {
            const target = this.target();
            if (!target) {
                return Promise.resolve(null);
            }
            this.pending ??= capture(target, brand)
                .then((blob) => (this.blob = blob))
                .catch((e) => {
                    console.warn('share-on-x', e);
                    this.pending = null;

                    return null;
                });

            return this.pending;
        },

        download(blob) {
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = slug(labels.title) + '.png';
            document.body.appendChild(a);
            a.click();
            a.remove();
            setTimeout(() => URL.revokeObjectURL(url), 10000);
        },

        async share() {
            if (this.busy) {
                return;
            }
            this.busy = true;
            try {
                const blob = this.blob ?? (await this.prepare());
                if (!blob) {
                    throw new Error('empty image');
                }
                const file = new File([blob], slug(labels.title) + '.png', { type: 'image/png' });
                const touch = window.matchMedia?.('(pointer: coarse)').matches;
                if (touch && navigator.canShare?.({ files: [file] })) {
                    try {
                        await navigator.share({ files: [file], text: this.text() });
                    } catch (e) {
                        if (e.name !== 'AbortError') {
                            console.error(e);
                            toast(labels.error);
                        }
                    }

                    return;
                }

                // Obrazek do schowka, zanim nowa karta zabierze stronie fokus.
                let copied = false;
                if (navigator.clipboard?.write && window.ClipboardItem) {
                    try {
                        await navigator.clipboard.write([new ClipboardItem({ 'image/png': blob })]);
                        copied = true;
                    } catch (e) {
                        console.warn(e);
                    }
                }
                window.open('https://x.com/intent/post?text=' + encodeURIComponent(this.text()), '_blank', 'noopener');
                if (!copied) {
                    this.download(blob);
                }
                toast(copied ? labels.copied : labels.downloaded, copied ? 'success' : 'warning');
            } catch (e) {
                console.error('share-on-x', e);
                toast(labels.error);
            } finally {
                this.busy = false;
            }
        },
    }));
});
