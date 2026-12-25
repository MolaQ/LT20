// Galeria grafik w panelu Facebooka (03.12.2026, App\Support\SocialGallery): strony serwisu otwierają się po kolei
// w ukrytej ramce (ten sam adres i to samo logowanie), a każdy element [data-share-target] z przyciskiem
// udostępniania zamienia się w miniaturę tym samym kodem co przycisk (window.shareCapture w share-image.js).
// Przy każdej grafice: tekst wpisu, termin i przyciski „Zaplanuj”, „Opublikuj teraz”, „Pobierz”.

import { openFrame } from './gallery-frame';
import { bestWithMentions, handlesIn, postOnX } from './x-mentions';

// Szukanie bez polskich znaków i wielkości liter: „zapowiedz poznan” znajdzie „Zapowiedź … Poznań”.
const fold = (text) =>
    String(text || '')
        .toLowerCase()
        .replace(/ł/g, 'l')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '');

// Nazwa pliku z tytułu grafiki: „lechtyper-tabela-ekstraklasy-kolejka-12.png”.
const fileName = (title) =>
    'lechtyper-' +
    (fold(title)
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 80) || 'grafika') +
    '.png';

document.addEventListener('alpine:init', () => {
    window.Alpine.data('fbGallery', (sources, config) => ({
        sources,
        items: [],
        loading: false,
        progress: '',
        // Wybrana grupa (Kolejka, Ligi, Puchary, Nagrody) albo pusta: wszystkie.
        group: '',
        // Rozwinięte sekcje (adresy stron); na start wszystkie zwinięte.
        open: [],
        // Adresy stron już wczytanych (albo w trakcie).
        loaded: [],
        // Wpis z całą sekcją naraz (album i karuzela): tekst, termin i stan wysyłki po adresie sekcji.
        albums: {},
        // Filtry galerii (14.12.2026): szukanie po tytule i dopisek z tytułu (część po „ · ”, np. „Wszystkie sezony”).
        // Od 24.12.2026 szukanie obejmuje też katalog stron (opis, rywal Lecha, drużyny graczy) i tekst na grafice.
        query: '',
        tag: '',
        // Bez podłączonego Facebooka galeria działa (kopiowanie, pobieranie, X), znikają tylko przyciski kolejki FB.
        facebook: !!config.facebook,
        fileName,

        // Słowa z pola szukania (wszystkie muszą pasować).
        get words() {
            return fold(this.query).split(/\s+/).filter(Boolean);
        },

        hits(text) {
            const hay = fold(text);

            return this.words.every((w) => hay.includes(w));
        },

        // Strona z katalogu pasuje po nazwie, opisie, grupie albo słowach kluczowych (rywal, drużyny graczy).
        sourceMatches(source) {
            return this.hits([source.group, source.label, source.description, source.keywords].join(' '));
        },

        // Strony do wyboru: przy szukaniu wszystkie pasujące (z każdej grupy), bez szukania strony wybranej grupy.
        get catalog() {
            if (this.words.length > 0) {
                return sources.filter((s) => this.sourceMatches(s));
            }

            return this.group ? sources.filter((s) => s.group === this.group) : [];
        },

        // Strony z katalogu, które pasują, a nie są jeszcze wczytane.
        get unloadedMatches() {
            return this.catalog.filter((s) => !this.loaded.includes(s.url));
        },

        loadMatches() {
            const list = this.unloadedMatches;
            list.forEach((s) => !this.isOpen(s.url) && this.open.push(s.url));
            this.run(list);
        },

        // Ile grafik strony jest już wczytanych (przy karcie w katalogu).
        loadedCount(url) {
            return this.items.filter((i) => i.url === url).length;
        },

        get filtering() {
            return this.query.trim() !== '' || this.tag !== '';
        },

        clearFilters() {
            this.query = '';
            this.tag = '';
        },

        matches(item) {
            if (this.words.length > 0 && !this.hits(item.search)) {
                return false;
            }

            return !this.tag || item.tags.includes(this.tag);
        },

        // Grafiki wczytane w wybranej grupie (przed filtrami).
        get groupItems() {
            const urls = sources.filter((s) => !this.group || this.words.length > 0 || s.group === this.group).map((s) => s.url);

            return this.items.filter((i) => urls.includes(i.url));
        },

        // Dopiski do filtrowania: te, które ma więcej niż jedna grafika w grupie, najczęstsze najpierw.
        get tags() {
            const counts = {};
            this.groupItems.forEach((i) => i.tags.forEach((t) => (counts[t] = (counts[t] || 0) + 1)));

            return Object.entries(counts)
                .filter(([, n]) => n > 1)
                .sort((a, b) => b[1] - a[1])
                .slice(0, 16)
                .map(([name, n]) => ({ name, n }));
        },

        get shown() {
            return this.groupItems.filter((i) => this.matches(i)).length;
        },

        album(section) {
            if (!this.albums[section.url]) {
                this.albums[section.url] = { message: section.label + '\n\n' + section.url, at: config.defaultAt, busy: false };
            }

            return this.albums[section.url];
        },

        isOpen(url) {
            return this.open.includes(url);
        },

        toggle(url) {
            this.open = this.isOpen(url) ? this.open.filter((u) => u !== url) : [...this.open, url];
        },

        get groups() {
            return [...new Set(sources.map((s) => s.group))];
        },

        // Grafiki pogrupowane po stronie, z której pochodzą (nagłówek sekcji), w wybranej grupie.
        get sections() {
            return sources
                .filter((s) => !this.group || this.words.length > 0 || s.group === this.group)
                .map((s) => ({ ...s, items: this.items.filter((i) => i.url === s.url && this.matches(i)) }))
                .filter((s) => s.items.length > 0);
        },

        count(group) {
            const urls = sources.filter((s) => !group || s.group === group).map((s) => s.url);

            return this.items.filter((i) => urls.includes(i.url)).length;
        },

        // Na start nic się nie wczytuje: najpierw wybór grupy albo jednej strony (np. Ekstraklasa), bo wszystkie
        // grafiki naraz to kilkadziesiąt stron i długie czekanie.
        // Po zmianie filtra sekcje z wynikami same się rozwijają, żeby od razu było widać, co pasuje.
        init() {
            const expand = () => this.filtering && this.sections.forEach((s) => !this.isOpen(s.url) && this.open.push(s.url));
            this.$watch('query', expand);
            this.$watch('tag', expand);
        },

        // Odśwież: od nowa tylko strony, które ktoś już wybrał.
        load() {
            if (this.loading) {
                return;
            }
            const urls = [...this.loaded];
            this.items.forEach((item) => item.thumb && URL.revokeObjectURL(item.thumb));
            this.items = [];
            this.loaded = [];
            this.run(sources.filter((s) => urls.includes(s.url)));
        },

        // Wybór grupy (Kolejka, Ligi, Puchary…) pokazuje przyciski jej stron; grupa z jedną stroną wczytuje się od razu.
        // „Wszystkie” pokazuje to, co już wczytane.
        selectGroup(name) {
            this.group = name;
            this.tag = '';
            const pages = this.pages(name);
            if (pages.length === 1) {
                this.pickPage(pages[0].url);
            }
        },

        pages(name) {
            return name ? sources.filter((s) => s.group === name) : [];
        },

        // Stan przycisku strony: wczytana, w trakcie (bieżąca albo w kolejce) albo jeszcze nie.
        pageState(url) {
            if (this.queue.some((s) => s.url === url) || (this.loading && this.current === url)) {
                return 'busy';
            }

            return this.loaded.includes(url) ? 'done' : '';
        },

        // Cała grupa naraz (przycisk „Wczytaj wszystkie”).
        loadGroup() {
            this.pages(this.group).forEach((s) => !this.isOpen(s.url) && this.open.push(s.url));
            this.run(this.pages(this.group));
        },

        // Adres strony wczytywanej w tej chwili.
        current: '',

        // Jedna strona z listy (np. tabela Ekstraklasy): wczytuje tylko ją i od razu rozwija jej sekcję.
        pickPage(url) {
            const source = sources.find((s) => s.url === url);
            if (!source) {
                return;
            }
            this.group = source.group;
            if (!this.isOpen(url)) {
                this.open = [...this.open, url];
            }
            this.run([source]);
        },

        // Grupa bez żadnej wczytanej strony: zamiast liczby (0) trzy kropki.
        countLabel(group) {
            const urls = sources.filter((s) => !group || s.group === group).map((s) => s.url);

            return urls.some((u) => this.loaded.includes(u)) ? this.count(group) : '…';
        },

        // Kolejka stron do wczytania: kolejny wybór w trakcie wczytywania dopisuje się na koniec.
        queue: [],

        async run(list) {
            list.filter((s) => !this.loaded.includes(s.url) && !this.queue.includes(s)).forEach((s) => this.queue.push(s));
            if (this.loading || this.queue.length === 0) {
                return;
            }
            this.loading = true;

            let index = 0;
            while (this.queue.length > 0) {
                const source = this.queue.shift();
                this.current = source.url;
                index++;
                this.progress = config.progress.replace(':current', index).replace(':total', index + this.queue.length).replace(':page', source.label);
                let frame = null;
                try {
                    this.loaded.push(source.url);
                    frame = await openFrame(source.url);
                    const win = frame.contentWindow;
                    const targets = [...frame.contentDocument.querySelectorAll('[data-share-target]')];
                    for (const target of targets) {
                        const button = target.querySelector('[data-share-title]');
                        if (!button || !win.shareCapture || target.getBoundingClientRect().width === 0) {
                            continue;
                        }
                        const title = button.dataset.shareTitle;
                        // Tytuł „Nazwa · Sezon 3 · Kolejka 12”: nazwa osobno, dopiski jako etykiety i filtry.
                        const [name, ...tags] = title.split(' · ').map((part) => part.trim()).filter(Boolean);
                        // Tekst posta: gotowy z karty grafiki (data-share-text) albo tytuł; strony panelu linkują do serwisu.
                        const base = target.dataset.shareText || title;
                        const link = source.url.includes('/panel/') ? config.siteUrl : source.url;
                        // Oznaczenia graczy na X (App\Support\XAccounts): tylko w tekście na X, nie na Facebooku.
                        const handles = handlesIn(target);
                        // Opis grafiki: pierwsza linijka gotowego tekstu posta (gdy inna niż tytuł), inaczej opis strony.
                        const firstLine = (target.dataset.shareText || '').split('\n').map((l) => l.trim()).find(Boolean) || '';
                        const desc = firstLine && fold(firstLine) !== fold(title) ? firstLine : source.description || '';
                        // Tekst widoczny na grafice (kluby, zawodnicy, rywal): po nim też da się znaleźć grafikę.
                        const text = (target.innerText || '').replace(/\s+/g, ' ').slice(0, 3000);
                        const item = {
                            key: this.items.length + 1,
                            title,
                            name: name || title,
                            tags,
                            when: target.dataset.shareWhen || '',
                            desc,
                            search: [title, desc, source.group, source.label, target.dataset.shareWhen, text, handles.map((h) => h.handle).join(' ')].join(' '),
                            source: source.label,
                            // Stały klucz strony (App\Support\SocialGallery): po nim grafika trafia do zestawu na X.
                            sourceKey: source.key,
                            url: source.url,
                            thumb: null,
                            blob: null,
                            error: false,
                            busy: false,
                            message: base + '\n\n' + link,
                            handles,
                            xText: bestWithMentions([base + '\n\n' + link, title + '\n\n' + link, name + '\n\n' + link], handles, config.maxMentions ?? 50),
                            at: config.defaultAt,
                        };
                        this.items.push(item);
                        try {
                            const blob = await win.shareCapture(target, button.dataset.shareBrand || '');
                            const added = this.items.find((i) => i.key === item.key);
                            added.blob = blob;
                            added.thumb = URL.createObjectURL(blob);
                        } catch (e) {
                            console.warn('fb-gallery', title, e);
                            this.items.find((i) => i.key === item.key).error = true;
                        }
                    }
                } catch (e) {
                    console.warn('fb-gallery', source.url, e);
                } finally {
                    frame?.remove();
                }
            }

            this.loading = false;
            this.current = '';
            this.progress = '';
        },

        async send(item, url, withDate) {
            if (!item.blob || item.busy) {
                return;
            }
            if (!withDate && !confirm(config.confirmNow)) {
                return;
            }
            item.busy = true;
            try {
                const form = new FormData();
                form.append('image', new File([item.blob], 'lechtyper.png', { type: 'image/png' }));
                form.append('message', item.message);
                if (withDate && withDate !== 'next') {
                    form.append('publish_at', item.at);
                }
                await this.post(url, form, withDate);
            } finally {
                item.busy = false;
            }
        },

        // „Kopiuj” (06.12.2026): grafika do schowka, np. do posta na X; bez dostępu do schowka plik się pobiera.
        async copy(item) {
            if (!item.blob) {
                return;
            }
            try {
                await navigator.clipboard.write([new ClipboardItem({ 'image/png': item.blob })]);
                window.dispatchEvent(new CustomEvent('ui-toast', { detail: { text: config.copied, variant: 'success' } }));
            } catch (e) {
                console.warn(e);
                const a = document.createElement('a');
                a.href = item.thumb;
                a.download = fileName(item.title);
                document.body.appendChild(a);
                a.click();
                a.remove();
                window.dispatchEvent(new CustomEvent('ui-toast', { detail: { text: config.copyFailed, variant: 'warning' } }));
            }
        },

        // „Opublikuj na X”: obrazek do schowka i nowy post na X z tekstem (z oznaczeniami graczy).
        async postX(item) {
            if (!item.blob) {
                return;
            }
            const copied = await postOnX(item.blob, item.thumb, item.xText);
            window.dispatchEvent(new CustomEvent('ui-toast', { detail: { text: copied ? config.xCopied : config.xDownloaded, variant: copied ? 'success' : 'warning' } }));
        },

        // „+ Kolejka”: wpis na najbliższy wolny termin w kolejce publikacji (serwer wybiera godzinę).
        // Nazwa enqueue, bo „queue” to lista stron do wczytania: metoda o tej nazwie ją nadpisywała i nic się nie wczytywało.
        enqueue(item) {
            return this.send(item, config.scheduleUrl, 'next');
        },

        queueAll(section) {
            return this.sendAll(section, config.scheduleUrl, 'next');
        },

        // Wszystkie gotowe grafiki sekcji w jednym wpisie (np. 4 grupy Ligi Mistrzów).
        async sendAll(section, url, withDate) {
            const album = this.album(section);
            const blobs = section.items.filter((i) => i.blob).map((i) => i.blob).slice(0, config.max);
            if (blobs.length === 0 || album.busy) {
                return;
            }
            if (!withDate && !confirm(config.confirmNow)) {
                return;
            }
            album.busy = true;
            try {
                const form = new FormData();
                blobs.forEach((blob, i) => form.append('images[]', new File([blob], 'lechtyper-' + (i + 1) + '.png', { type: 'image/png' })));
                form.append('message', album.message);
                if (withDate && withDate !== 'next') {
                    form.append('publish_at', album.at);
                }
                await this.post(url, form, withDate);
            } finally {
                album.busy = false;
            }
        },

        async post(url, form, withDate) {
            try {
                const response = await fetch(url, {
                    method: 'POST',
                    body: form,
                    headers: { 'X-CSRF-TOKEN': config.token, Accept: 'application/json' },
                    credentials: 'same-origin',
                });
                const data = await response.json().catch(() => ({}));
                window.dispatchEvent(new CustomEvent('ui-toast', { detail: { text: data.message || config.error, variant: data.ok ? 'success' : 'danger' } }));
                if (data.ok && withDate) {
                    // Lista zaplanowanych wpisów w panelu odświeża się sama.
                    window.Livewire?.dispatch('social-scheduled');
                }
            } catch (e) {
                console.error(e);
                window.dispatchEvent(new CustomEvent('ui-toast', { detail: { text: config.error, variant: 'danger' } }));
            }
        },

        scheduleAll(section) {
            return this.sendAll(section, config.scheduleUrl, true);
        },

        publishAll(section) {
            return this.sendAll(section, config.publishUrl, false);
        },

        schedule(item) {
            return this.send(item, config.scheduleUrl, true);
        },

        publish(item) {
            return this.send(item, config.publishUrl, false);
        },
    }));
});
