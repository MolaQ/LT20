// Oznaczenia graczy na X (14.12.2026, App\Support\XAccounts): loginy z [data-x-handle] w grafice, w losowej kolejności,
// tyle, ile zmieści się w limicie znaków X (od 23.12.2026 bez limitu 5; `max` to tylko bezpiecznik) (adres liczy się jak link: 23 znaki).
// Wspólne dla kolejki publikacji na X (x-queue.js) i galerii grafik (fb-gallery.js).
const X_LIMIT = 280;
const xLength = (text) => text.replace(/(https?:\/\/)?([\w-]+\.)+[a-z]{2,}(\/\S*)?/gi, 'x'.repeat(23)).length;

// Gracze do oznaczenia z grafiki: login i nazwa drużyny (data-x-team), bez powtórzeń.
export const handlesIn = (target) => {
    const seen = new Map();
    target.querySelectorAll('[data-x-handle]').forEach((el) => {
        if (el.dataset.xHandle && !seen.has(el.dataset.xHandle)) {
            seen.set(el.dataset.xHandle, { handle: el.dataset.xHandle, team: el.dataset.xTeam || '' });
        }
    });
    return [...seen.values()];
};

const escape = (text) => text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

// Nazwa drużyny w tekście zamienia się na @login (14.12.2026: tak mieści się więcej oznaczeń); gracz, którego
// drużyny w tekście nie ma, dostaje @login na końcu. Najwyżej `max` oznaczeń i tylko w limicie znaków X.
const mention = (text, handles, max) => {
    const pool = [...(handles || [])].map((h) => (typeof h === 'string' ? { handle: h, team: '' } : h));
    for (let i = pool.length - 1; i > 0; i--) {
        const j = Math.floor(Math.random() * (i + 1));
        [pool[i], pool[j]] = [pool[j], pool[i]];
    }
    let out = text;
    let tail = [];
    let added = 0;
    const join = (body, rest) => (rest.length ? body + '\n\n' + rest.join(' ') : body);
    for (const { handle, team } of pool) {
        if (added >= max) {
            break;
        }
        const pattern = team ? new RegExp('(?<![\\p{L}\\p{N}_@])' + escape(team) + '(?![\\p{L}\\p{N}_])', 'gu') : null;
        if (pattern && pattern.test(out)) {
            const next = out.replace(pattern, '@' + handle);
            if (xLength(join(next, tail)) <= X_LIMIT) {
                out = next;
                added++;
                continue;
            }
        }
        if (xLength(join(out, [...tail, '@' + handle])) <= X_LIMIT) {
            tail = [...tail, '@' + handle];
            added++;
        }
    }
    return { out: join(out, tail), added };
};

export const withMentions = (text, handles, max) => mention(text, handles, max).out;

// Kilka wersji tekstu (np. pełny opis z listą drużyn i krótki tytuł): wygrywa pierwsza, która zmieści najwięcej
// oznaczeń (14.12.2026: długi opis grafiki zajmował cały limit X i oznaczenia się nie mieściły).
export const bestWithMentions = (texts, handles, max) => {
    let best = null;
    for (const text of texts.filter(Boolean)) {
        const result = mention(text, handles, max);
        if (best === null || result.added > best.added) {
            best = result;
        }
    }
    return best?.out ?? '';
};

// Obrazek do schowka (zanim nowa karta zabierze stronie fokus) i nowy post na X z tekstem; bez schowka obrazek się pobiera.
// Zwraca true, gdy obrazek trafił do schowka.
export const postOnX = async (blob, url, text) => {
    let copied = false;
    if (blob && navigator.clipboard?.write && window.ClipboardItem) {
        try {
            await navigator.clipboard.write([new ClipboardItem({ 'image/png': blob })]);
            copied = true;
        } catch (e) {
            console.warn(e);
        }
    }
    window.open('https://x.com/intent/post?text=' + encodeURIComponent(text), '_blank', 'noopener');
    if (!copied && blob && url) {
        const a = document.createElement('a');
        a.href = url;
        a.download = 'lechtyper-x.png';
        document.body.appendChild(a);
        a.click();
        a.remove();
    }

    return copied;
};
