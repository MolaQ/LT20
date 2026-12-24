{{--
    Przycisk „Obrazek na sociale” (resources/js/share-image.js). Zdjęcie obejmuje najbliższy element nadrzędny
    z atrybutem data-share-target. Tylko dla premium (Admin zawsze); zalogowany bez premium widzi kłódkę
    z linkiem do strony wsparcia, gość nie widzi nic. Kolor bierze z otoczenia, więc pasuje też na kolorowych belkach.
    free: bez blokady premium. Użycie: <section data-share-target> ... <x-share-image :title="__('Table')" /> ... </section>
    post (23.12.2026): własny tekst posta zamiast samego tytułu. invite: zamiast gołego adresu strony link zapraszający gracza
    (App\Support\Referrals::link), więc wejścia z posta liczą się do nagród za zaproszenia.
--}}
@props(['title', 'free' => false, 'post' => null, 'invite' => false])

@auth
    @php
        // free: grafika dla każdego zalogowanego (np. „Mój typ”, który zaprasza znajomych do gry).
        $premium = $free || \App\Support\Premium::isActive(auth()->user());
        $brand = parse_url((string) config('app.url'), PHP_URL_HOST) ?: config('app.name');
        // Sam znaczek w kółku (napis „Udostępnij” w podpowiedzi i dla czytników ekranu).
        $base = 'inline-flex size-8 shrink-0 items-center justify-center gap-1 rounded-full border border-current/30 text-xs transition hover:bg-current/10';
    @endphp

    @if ($premium)
        @php
            $labels = [
                'error' => __('Could not create the image. Try again.'),
                'download' => __('Download'),
                'share' => __('Share'),
                'close' => __('Close'),
                'copyImage' => __('Copy image'),
                'copyText' => __('Copy text'),
                'imageCopied' => __('Image copied: paste it (Ctrl+V) into a post on X or Facebook or a WhatsApp message.'),
                'textCopied' => __('Text copied: paste it next to the image.'),
                'copyFailed' => __('The browser does not allow copying images, so the image was downloaded: attach it to the post.'),
                'copyFailedText' => __('The text is selected: copy it with Ctrl+C.'),
                'x' => __('Post on X'),
                'xPaste' => __('Image copied and a new post on X opened: paste the image (Ctrl+V) and publish.'),
                'hashtag' => config('club.hashtag'),
                // Podpis każdego udostępnienia: hashtag gry i adres strony (z invite: link zapraszający gracza).
                'text' => trim((config('club.hashtag') ? '#'.config('club.hashtag').' ' : '').($invite ? \App\Support\Referrals::link(auth()->user()) : $brand)),
                'post' => filled($post) ? (string) $post : null,
                'steps' => __('Copy the image and paste it wherever you like: a post on X or Facebook, a WhatsApp message (Ctrl+V; on a phone hold and choose Paste). Then copy the text below.'),
            ];
            // Oznaczenia graczy na X (2.4.132): limit z kolejki publikacji; loginy w grafice ma tylko Admin (App\Support\XAccounts).
            if (\App\Support\XAccounts::forViewer()) {
                $labels['maxMentions'] = \App\Support\XAccounts::maxMentions();
            }
            // Administrator z podłączoną stroną na Facebooku (App\Support\Facebook): przycisk „Opublikuj na Facebooku”.
            if (auth()->user()->hasRole('Admin') && \App\Support\Facebook::connected()) {
                $labels += [
                    'facebook' => __('Publish on Facebook'),
                    'facebookConfirm' => __('Publish this image with the text on the :page page?', ['page' => \App\Support\Facebook::account()?->name]),
                    'facebookUrl' => route('dashboard.facebook.publish'),
                    'facebookToken' => csrf_token(),
                    'facebookBusy' => __('Publishing…'),
                    'scheduleUrl' => route('dashboard.facebook.schedule'),
                    'schedule' => __('Schedule'),
                    'scheduleWhen' => __('Publish on Facebook at'),
                    'scheduleDefault' => now()->addDay()->setTime(18, 0)->format('Y-m-d\TH:i'),
                ];
            }
        @endphp
        <button type="button" data-share-hide data-share-title="{{ $title }}" data-share-brand="{{ $brand }}" x-data="shareImage(@js($title), @js($brand), @js($labels))"
            @mouseenter.once="prepare()" @touchstart.passive.once="prepare()" @click="make()" :disabled="busy" title="{{ __('Image for social media') }}" aria-label="{{ __('Image for social media') }}"
            {{ $attributes->class($base) }}>
            <x-ui.icon name="share" variant="micro" class="size-4" x-show="!busy" />
            <svg x-show="busy" x-cloak class="size-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                <circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="3" opacity=".25" />
                <path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round" />
            </svg>
        </button>
    @else
        <a href="{{ route('support') }}" wire:navigate data-share-hide title="{{ __('Image for social media – premium option') }}"
            aria-label="{{ __('Image for social media – premium option') }}" {{ $attributes->class($base.' relative opacity-80') }}>
            <x-ui.icon name="share" variant="micro" class="size-4" />
            <x-ui.icon name="lock-closed" variant="micro" class="absolute -bottom-1 -right-1 size-3.5 rounded-full bg-purple-600 p-0.5 text-white" />
        </a>
    @endif
@endauth
