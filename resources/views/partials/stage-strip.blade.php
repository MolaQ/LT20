{{--
    Pasek etapów rozgrywek dla oglądających bez własnego zespołu w rozgrywkach i dla gości (14.12.2026): ten sam wygląd
    co etykiety w „Twoich meczach” (partials/my-matches-path), etap = przycisk z ikoną listy, wybrany wypełniony.
    Parametry: $title, $rounds, $stageLabel (fn(int): string), $stageUrl (fn(int): string), $current,
    opcjonalnie $stageTitle (fn(int): string, dymek), $colorKey (ikona pucharu w nagłówku), $status (tekst po prawej).
--}}
<section class="lech-bar-shadow overflow-hidden rounded-2xl border border-lech-950/20 bg-ui-surface dark:border-lech-900">
    <header class="lech-bar flex flex-wrap items-center justify-between gap-2 px-5 py-3">
        <h3 class="flex items-center gap-2 font-bold">
            @if ($stripIcon = \App\Support\HallOfFame::iconUrls()[$colorKey ?? ''] ?? null)
                <img src="{{ $stripIcon }}" alt="{{ __('Trophy') }}" class="size-9 shrink-0 object-contain drop-shadow">
            @else
                <x-ui.icon name="trophy" class="size-5 text-lech-200" />
            @endif
            {{ $title }}
        </h3>
        @if (filled($status ?? null))
            <span class="text-sm font-semibold text-lech-200">{{ $status }}</span>
        @endif
    </header>
    <x-ui.scroller class="relative p-4" wire:key="stage-strip-{{ $current ?? 0 }}"
        x-init="const c = $el.querySelector('[data-current]'); if (c && $el.scrollWidth > $el.clientWidth) $el.scrollLeft = c.offsetLeft - ($el.clientWidth - c.clientWidth) / 2">
        <ol class="grid gap-2" style="grid-template-columns: repeat({{ $rounds }}, minmax(6.5rem, 1fr));">
            @foreach (range(1, $rounds) as $stage)
                @php
                    $on = $stage === ($current ?? null);
                    $stripClass = ($on ? 'border-lech-600 bg-lech-600 text-white shadow-sm dark:border-lech-500' : ($stage < ($current ?? 0) ? 'border-ui-line bg-ui-raised text-club hover:border-lech-400' : 'border-ui-line bg-ui-raised text-ui-muted hover:border-lech-400 hover:text-club'))
                        . ' flex min-h-11 items-center justify-center gap-1 rounded-lg border px-1.5 py-1.5 text-center text-[11px] font-semibold uppercase leading-tight tracking-wide transition';
                @endphp
                <li wire:key="stage-{{ $stage }}" @if ($on) data-current @endif>
                    <a href="{{ $stageUrl($stage) }}" wire:navigate class="{{ $stripClass }}" title="{{ isset($stageTitle) ? $stageTitle($stage) : __('All matches of :stage', ['stage' => $stageLabel($stage)]) }}" @if ($on) aria-current="page" @endif>
                        <x-ui.icon name="list-bullet" variant="micro" class="size-3.5 shrink-0 opacity-70" />
                        <span class="line-clamp-2">{{ $stageLabel($stage) }}</span>
                    </a>
                </li>
            @endforeach
        </ol>
    </x-ui.scroller>
</section>
