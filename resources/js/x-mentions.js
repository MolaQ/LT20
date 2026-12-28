// Oznaczenia graczy na X (14.12.2026, App\Support\XAccounts): loginy z [data-x-handle] w grafice, w losowej kolejności,
// najwyżej `max` (ustawiane w kolejce X). Od 23.12.2026 bez limitu znaków: admin sam usuwa w X nadmiar ponad 280 (adres liczy się jak link: 23 znaki).
// Wspólne dla kolejki publikacji na X (x-queue.js) i galerii grafik (fb-gallery.js).
const X_LIMIT = 280;
const xLength = (text) => text.replace(/(https?:\/\/)?([\w-]+\.)+[a-z]{2,}(\/\S*)?/gi, 'x'.repeat(23)).length;

const escape = (text) => text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

// Spis „nazwa drużyny → login” ze strony grafiki (2.4.165, App\Support\XAccounts::directory, tylko u Admina).
const directories = new WeakMap();
const directoryOf = (doc) => {
    if (!doc) {
        return [];
    }
    if (!directories.has(doc)) {
        let list = [];
        try {
            list = JSON.parse(doc.getElementById('x-handles')?.textContent || '[]');
        } catch (e) {
            console.warn('x-handles', e);
        }
        directories.set(doc, Array.isArray(list) ? list : []);
    }
    return directories.get(doc);
};

// Gracze do oznaczenia z grafiki: login i nazwa drużyny, bez powtórzeń. Najpierw herby i ukryte oznaczenia
// ([data-x-handle]), potem drużyny stojące na grafice samą nazwą (2.4.165: np. „Pod prąd”, „Odznaki kolejki”).
export const handlesIn = (target) => {
    const seen = new Map();
    target.querySelectorAll('[data-x-handle]').forEach((el) => {
        if (el.dataset.xHandle && !seen.has(el.dataset.xHandle)) {
            seen.set(el.dataset.xHandle, { handle: el.dataset.xHandle, team: el.dataset.xTeam || '' });
        }
    });
    const list = directoryOf(target.ownerDocument);
    if (list.length > 0) {
        // Tekst grafiki bez przycisków udostępniania (data-share-hide) i skryptów.
        const copy = target.cloneNode(true);
        copy.querySelectorAll('[data-share-hide], template, script, style').forEach((node) => node.remove());
        const text = (copy.textContent || '') + '\n' + (target.dataset.shareText || '');
        for (const { team, handle } of list) {
            if (!team || !handle || seen.has(handle)) {
                continue;
            }
            if (new RegExp('(?<![\\p{L}\\p{N}_@])' + escape(team) + '(?![\\p{L}\\p{N}_])', 'u').test(text)) {
                seen.set(handle, { handle, team });
            }
        }
    }
    return [...seen.values()];
};

// Nazwa drużyny w tekście zamienia się na @login (14.12.2026: tak mieści się więcej oznaczeń); gracz, którego
// drużyny w tekście nie ma, dostaje @login na końcu. Najwyżej `max` oznaczeń, także ponad limit znaków X (23.12.2026).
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
            out = out.replace(pattern, '@' + handle);
        } else {
            tail = [...tail, '@' + handle];
        }
        added++;
    }
    return { out: join(out, tail), added };
};

export const withMentions = (text, handles, max) => mention(text, handles, max).out;

// Kilka wersji tekstu (np. pełny opis z listą drużyn i krótki tytuł): wszystkie mają te same oznaczenia (23.12.2026),
// więc wygrywa pierwsza, która mieści się w limicie znaków X, a gdy żadna, to pierwsza (pełna).
export const bestWithMentions = (texts, handles, max) => {
    let best = null;
    for (const text of texts.filter(Boolean)) {
        const result = mention(text, handles, max);
        if (xLength(result.out) <= X_LIMIT) {
            return result.out;
        }
        best ??= result;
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
