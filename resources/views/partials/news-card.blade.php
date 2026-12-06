{{--
    Karta newsa: nagłówek z tytułem (link do pełnej wiadomości) i stopka w gradiencie sidebara.
    W stopce po lewej autor (link do profilu) i data, po prawej kciuki; liczby ocen widać po zagłosowaniu.
    Wymaga w komponencie Livewire metody vote(int $newsId, int $value).
    Zmienne: $news (z withVoteCounts i author), $mine (1, -1 albo 0), $full (pełna treść zamiast skrótu).
--}}
@php
    $full = $full ?? false;
    $base = 'inline-flex size-8 items-center justify-center rounded-full border transition';
    $white = 'border-white/70 bg-white text-ui-muted';
    $upClass = $mine === 1 ? 'border-green-500 bg-green-600 text-white' : $white;
    $downClass = $mine === -1 ? 'border-red-500 bg-red-600 text-white' : $white;
@endphp
{{--
    Na liście cała karta otwiera pełną wiadomość (link tytułu rozciągnięty na kartę przez ::after); przyciski
    (Udostępnij, autor, kciuki) leżą nad nim (relative z-10) i działają osobno. Dyskretne uniesienie i cień po najechaniu.
--}}
<article id="news-{{ $news->id }}" wire:key="news-card-{{ $news->id }}" data-share-target
    @class([
        'relative flex scroll-mt-20 flex-col overflow-hidden rounded-2xl border border-ui-line bg-ui-surface',
        'group transition duration-200 ease-out hover:border-club/40 focus-within:ring-2 focus-within:ring-club/40' => ! $full,
    ])>
    <header class="lech-bar flex items-start justify-between gap-3 px-5 py-3">
        @if ($full)
            <h1 class="text-xl font-bold leading-snug">{{ $news->title }}</h1>
        @else
            <h3 class="text-base font-bold leading-snug">
                <a href="{{ route('news.show', $news) }}" wire:navigate class="text-white outline-none after:absolute after:inset-0 after:content-['']">{{ $news->title }}</a>
            </h3>
        @endif
        <x-share-image :title="$news->title" class="relative z-10 text-white" />
    </header>

    {{-- Podsumowanie kolejki: wynik i liczby typów jako grafika nad tekstem (partials/recap-stats); tekst na liście krócej. --}}
    @php
        $recapStats = $news->kind === \App\Models\News::RECAP && $news->matchday_id
            ? (($recapMatchday = \App\Models\Matchday::find($news->matchday_id)) ? \App\Support\MatchRecap::stats($recapMatchday) : null)
            : null;
    @endphp
    @if ($recapStats)
        @include('partials.recap-stats', ['stats' => $recapStats, 'full' => $full])
    @endif

    {{-- Pełny widok: treść z edytora po białej liście (NewsHtml). Na liście sam tekst w kilku liniach: nagłówki, listy
         i obrazki z treści przycięte przez line-clamp nachodziły na siebie. --}}
    @if ($full)
        <div class="news-content flex-1 px-5 py-4 text-sm text-ui-ink">{!! \App\Support\NewsHtml::render($news->body) !!}</div>
    @else
        <p @class(['flex-1 break-words px-5 py-4 text-sm text-ui-ink', 'line-clamp-3' => $recapStats, 'line-clamp-5' => ! $recapStats])>{{ \Illuminate\Support\Str::limit(preg_replace('/\s+/u', ' ', \App\Support\NewsHtml::plain($news->body)) ?? '', 600) }}</p>
    @endif

    @if (!$full)
        <div class="px-5 pb-3" data-share-hide aria-hidden="true">
            <span class="inline-flex items-center gap-1 text-xs font-semibold text-club">
                {{ __('Read more') }}
                <x-ui.icon name="arrow-long-right" variant="micro" class="size-3.5 transition-transform duration-200 motion-safe:group-hover:translate-x-1" />
            </span>
        </div>
    @endif

    <footer class="lech-bar flex flex-wrap items-center justify-between gap-3 px-5 py-2.5 text-xs">
        <div class="flex min-w-0 items-center gap-1.5 text-lech-100">
            @if ($news->author)
                <a href="{{ route('team.show', $news->author) }}" wire:navigate class="relative z-10 truncate font-semibold text-white hover:text-lech-200 hover:underline">{{ $news->author->name }}</a>
                <span aria-hidden="true">·</span>
            @endif
            <time datetime="{{ $news->published_at->toIso8601String() }}">{{ $news->published_at->format('d.m.Y H:i') }}</time>
        </div>

        <div class="relative z-10 flex items-center gap-2" data-share-hide>
            @if ($mine !== 0)
                <span class="tabular-nums text-lech-100">
                    <span class="font-semibold text-green-400">{{ $news->up_count }}</span> {{ __('up') }},
                    <span class="font-semibold text-red-400">{{ $news->down_count }}</span> {{ __('down') }}
                </span>
            @endif
            @auth
                <button type="button" wire:click="vote({{ $news->id }}, 1)" class="{{ $base }} {{ $upClass }} cursor-pointer hover:scale-110"
                    aria-label="{{ __('Thumbs up') }}" aria-pressed="{{ $mine === 1 ? 'true' : 'false' }}">
                    <x-ui.icon name="hand-thumb-up" :variant="$mine === 1 ? 'solid' : 'outline'" class="size-4" />
                </button>
                <button type="button" wire:click="vote({{ $news->id }}, -1)" class="{{ $base }} {{ $downClass }} cursor-pointer hover:scale-110"
                    aria-label="{{ __('Thumbs down') }}" aria-pressed="{{ $mine === -1 ? 'true' : 'false' }}">
                    <x-ui.icon name="hand-thumb-down" :variant="$mine === -1 ? 'solid' : 'outline'" class="size-4" />
                </button>
            @else
                <a href="{{ route('login') }}" class="{{ $base }} {{ $white }}" title="{{ __('Log in to rate') }}" aria-label="{{ __('Log in to rate') }}">
                    <x-ui.icon name="hand-thumb-up" class="size-4" />
                </a>
                <a href="{{ route('login') }}" class="{{ $base }} {{ $white }}" title="{{ __('Log in to rate') }}" aria-label="{{ __('Log in to rate') }}">
                    <x-ui.icon name="hand-thumb-down" class="size-4" />
                </a>
            @endauth
        </div>
    </footer>
</article>
