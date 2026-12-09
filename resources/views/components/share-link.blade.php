{{--
    Udostępnianie linku (09.12.2026, newsy): telefon otwiera systemowe „Udostępnij” (tytuł, lead i adres), komputer
    menu z Facebookiem, X i kopiowaniem linku. Facebook i X same pokazują okładkę i lead z podglądu linku (og:image,
    og:description), więc wpis to krótki tekst z linkiem, a nie zdjęcie karty. Kolor bierze z otoczenia.
    Użycie: <x-share-link :url="…" :title="…" :text="lead" />
--}}
@props(['url', 'title', 'text' => ''])

@php
    $base = 'inline-flex size-8 shrink-0 items-center justify-center rounded-full border border-current/30 transition hover:bg-current/10';
    $item = 'flex w-full items-center gap-2 rounded-lg px-3 py-2 text-left text-sm text-ui-ink hover:bg-ui-raised';
    $post = trim($text) !== '' ? trim($text) : $title;
@endphp

<div {{ $attributes->class('relative') }} data-share-hide
    x-data="{
        open: false,
        copied: false,
        async share() {
            if (navigator.share && window.matchMedia('(pointer: coarse)').matches) {
                try { await navigator.share({ title: @js($title), text: @js($post), url: @js($url) }); } catch (e) {}
                return;
            }
            this.open = !this.open;
        },
        copy() {
            navigator.clipboard?.writeText(@js($post . ' ' . $url)).then(() => { this.copied = true; setTimeout(() => { this.copied = false; this.open = false }, 1500) });
        },
    }" @click.outside="open = false" @keydown.escape.window="open = false">
    <button type="button" class="{{ $base }}" @click.prevent="share()" title="{{ __('Share') }}" aria-label="{{ __('Share') }}">
        <x-ui.icon name="share" variant="micro" class="size-4" />
    </button>
    <div x-show="open" x-cloak x-transition.opacity
        class="absolute right-0 top-10 z-30 w-56 rounded-xl border border-ui-line bg-ui-surface p-1.5 shadow-lg">
        <a class="{{ $item }}" target="_blank" rel="noopener" href="https://www.facebook.com/sharer/sharer.php?u={{ urlencode($url) }}">Facebook</a>
        <a class="{{ $item }}" target="_blank" rel="noopener" href="https://x.com/intent/post?text={{ urlencode($post) }}&url={{ urlencode($url) }}">X</a>
        <button type="button" class="{{ $item }}" @click="copy()">
            <span x-show="!copied">{{ __('Copy the lead and link') }}</span>
            <span x-show="copied" x-cloak>{{ __('Copied') }}</span>
        </button>
    </div>
</div>
