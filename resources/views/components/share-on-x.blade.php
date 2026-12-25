{{--
    „Udostępnij na X” jednym kliknięciem (23.12.2026, resources/js/share-image.js: shareOnX). Grafika to element
    z data-share-target wskazany selektorem (for), robiona zawczasu, gdy przycisk pojawi się na ekranie. Telefon:
    systemowe „Udostępnij” z grafiką i tekstem; komputer: grafika do schowka i nowy post na X z tekstem (post)
    i linkiem zapraszającym gracza (App\Support\Referrals::link: wejścia z posta liczą się do nagród za zaproszenia).
    Tylko dla zalogowanych. Użycie: <x-share-on-x for="#moja-kolejka" :title="__('My matchday')" :post="…" />
--}}
@props(['for', 'title', 'post'])

@auth
    @php
        $brand = parse_url((string) config('app.url'), PHP_URL_HOST) ?: config('app.name');
        $hashtag = config('club.hashtag') ? '#' . config('club.hashtag') : '';
        $labels = [
            'title' => $title,
            // Tekst posta: opis wyniku, hashtag gry i link zapraszający w osobnej linii.
            'post' => trim($post) . "\n\n" . trim($hashtag . ' ' . \App\Support\Referrals::link(auth()->user())),
            'error' => __('Could not create the image. Try again.'),
            'copied' => __('Image copied and a new post on X opened: paste the image (Ctrl+V) and publish.'),
            'downloaded' => __('The browser does not allow copying images, so the image was downloaded: attach it to the post.'),
        ];
        // Oznaczenia graczy z grafiki w poście (2.4.132, tylko Admin dostaje loginy: App\Support\XAccounts).
        if (\App\Support\XAccounts::forViewer()) {
            $labels['maxMentions'] = \App\Support\XAccounts::maxMentions();
        }
    @endphp
    <button type="button" data-share-hide x-data="shareOnX(@js($for), @js($brand), @js($labels))"
        @mouseenter.once="prepare()" @touchstart.passive.once="prepare()" @click="share()" :disabled="busy"
        {{ $attributes->class('inline-flex h-11 items-center justify-center gap-2 rounded-xl bg-black px-5 text-sm font-bold text-white shadow transition hover:-translate-y-0.5 hover:bg-zinc-800 disabled:opacity-60 dark:bg-white dark:text-black dark:hover:bg-zinc-200') }}>
        <svg x-show="!busy" class="size-4" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M18.244 2.25h3.308l-7.227 8.26 8.502 11.24H16.17l-5.214-6.817L4.99 21.75H1.68l7.73-8.835L1.254 2.25H8.08l4.713 6.231zm-1.161 17.52h1.833L7.084 4.126H5.117z" /></svg>
        <svg x-show="busy" x-cloak class="size-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true">
            <circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="3" opacity=".25" />
            <path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round" />
        </svg>
        {{ __('Share on X') }}
    </button>
@endauth
