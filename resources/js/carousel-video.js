// Filmik z karuzeli „Jak grać” (Promocja → Grafiki promocyjne, 15.12.2026): slajdy karuzeli zamienione w krótki film
// 9:16 (TikTok, Reels, Shorts, relacje) albo 16:9 (YouTube, Facebook). Wszystko dzieje się w przeglądarce: każdy slajd
// to zdjęcie z window.shareCapture (to samo co „Pobierz grafikę”), potem rysujemy je na canvasie z płynnym przejściem,
// lekkim przybliżeniem i paskami postępu u góry, a MediaRecorder nagrywa obraz do pliku (MP4, gdy przeglądarka umie,
// inaczej WebM). Filmik nie ma dźwięku: muzykę dodaje się w aplikacji TikToka lub Instagrama.

const FPS = 30;
const SLIDE_MS = 3200;
const FADE_MS = 500;

const SIZES = {
    story: [1080, 1920],
    wide: [1920, 1080],
};

const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const frames = () => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));

const pickMime = () =>
    ['video/mp4;codecs=avc1.42E01E', 'video/mp4', 'video/webm;codecs=vp9', 'video/webm;codecs=vp8', 'video/webm'].find(
        (type) => window.MediaRecorder?.isTypeSupported?.(type),
    ) ?? '';

const loadImage = (blob) =>
    new Promise((resolve, reject) => {
        const img = new Image();
        img.onload = () => resolve(img);
        img.onerror = reject;
        img.src = URL.createObjectURL(blob);
    });

// Tło kadru (pasy po bokach slajdu w 16:9): granat jak na grafikach.
const paintBackground = (ctx, w, h) => {
    const g = ctx.createLinearGradient(0, 0, w, h);
    g.addColorStop(0, '#061331');
    g.addColorStop(0.45, '#0b1f4d');
    g.addColorStop(1, '#1740b0');
    ctx.fillStyle = g;
    ctx.fillRect(0, 0, w, h);
};

// Slajd wpisany w kadr (contain), z przybliżeniem od 1 do 1.04 w czasie swojego pokazu.
const paintSlide = (ctx, img, w, h, progress, alpha) => {
    if (!img || alpha <= 0) {
        return;
    }
    const zoom = 1 + 0.04 * Math.min(1, Math.max(0, progress));
    const fit = Math.min(w / img.width, h / img.height) * zoom;
    const dw = img.width * fit;
    const dh = img.height * fit;
    ctx.globalAlpha = alpha;
    ctx.drawImage(img, (w - dw) / 2, (h - dh) / 2, dw, dh);
    ctx.globalAlpha = 1;
};

// Paski postępu u góry jak w relacjach: wypełniony slajd za nami, bieżący rośnie.
const paintProgress = (ctx, w, count, index, progress) => {
    const pad = Math.round(w * 0.03);
    const gap = Math.round(w * 0.008);
    const barH = Math.max(4, Math.round(w * 0.005));
    const barW = (w - pad * 2 - gap * (count - 1)) / count;
    for (let i = 0; i < count; i++) {
        const x = pad + i * (barW + gap);
        ctx.fillStyle = 'rgba(255,255,255,0.3)';
        ctx.fillRect(x, pad, barW, barH);
        const fill = i < index ? 1 : i === index ? progress : 0;
        if (fill > 0) {
            ctx.fillStyle = '#fbbf24';
            ctx.fillRect(x, pad, barW * Math.min(1, fill), barH);
        }
    }
};

const record = async (images, format) => {
    const [w, h] = SIZES[format];
    const canvas = document.createElement('canvas');
    canvas.width = w;
    canvas.height = h;
    const ctx = canvas.getContext('2d');
    ctx.imageSmoothingQuality = 'high';

    const mime = pickMime();
    const stream = canvas.captureStream(FPS);
    const recorder = new MediaRecorder(stream, { ...(mime ? { mimeType: mime } : {}), videoBitsPerSecond: 8_000_000 });
    const chunks = [];
    recorder.ondataavailable = (e) => e.data.size && chunks.push(e.data);
    const stopped = new Promise((resolve) => (recorder.onstop = resolve));

    const total = images.length * SLIDE_MS;
    const draw = (t) => {
        const index = Math.min(images.length - 1, Math.floor(t / SLIDE_MS));
        const local = t - index * SLIDE_MS;
        const progress = local / SLIDE_MS;
        paintBackground(ctx, w, h);
        paintSlide(ctx, images[index], w, h, progress, 1);
        // Przejście: ostatnie FADE_MS slajdu przenika w następny.
        const next = images[index + 1];
        if (next && local > SLIDE_MS - FADE_MS) {
            paintSlide(ctx, next, w, h, 0, (local - (SLIDE_MS - FADE_MS)) / FADE_MS);
        }
        paintProgress(ctx, w, images.length, index, progress);
    };

    draw(0);
    recorder.start(250);
    const start = performance.now();
    await new Promise((resolve) => {
        const tick = () => {
            const t = performance.now() - start;
            draw(Math.min(t, total));
            if (t >= total + 300) {
                resolve();
            } else {
                requestAnimationFrame(tick);
            }
        };
        requestAnimationFrame(tick);
    });
    recorder.stop();
    await stopped;
    stream.getTracks().forEach((track) => track.stop());

    const type = (mime || 'video/webm').split(';')[0];

    return new Blob(chunks, { type });
};

document.addEventListener('alpine:init', () => {
    window.Alpine.data('carouselVideo', (labels) => ({
        busy: false,
        status: '',
        url: null,
        file: '',

        // fmt należy do strony (format grafik); na czas nagrania przełączamy go na 9:16 albo 1.91:1 i potem przywracamy.
        async make(format) {
            if (this.busy) {
                return;
            }
            if (!window.MediaRecorder || !HTMLCanvasElement.prototype.captureStream) {
                this.status = labels.unsupported;

                return;
            }
            this.busy = true;
            const before = this.fmt;
            const ctas = [...this.$root.querySelectorAll('.promo-cta')];
            const texts = ctas.map((el) => el.textContent);
            try {
                this.fmt = format === 'wide' ? 'wide' : 'story';
                await wait(900);
                await frames();
                // W filmie nie ma „Przesuń”: na każdym slajdzie adres strony i zaproszenie.
                ctas.forEach((el) => (el.textContent = labels.cta));
                const targets = [...this.$root.querySelectorAll('[data-share-target]')];
                const images = [];
                for (const [i, target] of targets.entries()) {
                    this.status = labels.capturing.replace(':n', i + 1).replace(':total', targets.length);
                    images.push(await loadImage(await window.shareCapture(target, labels.brand)));
                }
                ctas.forEach((el, i) => (el.textContent = texts[i]));
                this.fmt = before;
                this.status = labels.recording;
                const blob = await record(images, format);
                images.forEach((img) => URL.revokeObjectURL(img.src));
                if (this.url) {
                    URL.revokeObjectURL(this.url);
                }
                this.url = URL.createObjectURL(blob);
                this.file = labels.file + '-' + (format === 'wide' ? '16x9' : '9x16') + (blob.type.includes('mp4') ? '.mp4' : '.webm');
                this.status = blob.type.includes('mp4') ? labels.ready : labels.readyWebm;
            } catch (e) {
                console.error('carousel-video', e);
                this.status = labels.error;
            } finally {
                ctas.forEach((el, i) => (el.textContent = texts[i]));
                this.fmt = before;
                this.busy = false;
            }
        },
    }));
});
