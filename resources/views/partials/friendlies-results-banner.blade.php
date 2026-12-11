{{--
    Baner zakładki „Sparingi” na stronie wyników (11.12.2026): jak baner rozgrywek, w barwach CompetitionColors 'friendlies'
    (do zmiany w panelu barw), z trofeum Król Sparingów i strzałkami: rozgrywki, kolejka, sezon.
    Zmienne: $round, $older, $newer, $archived (z pages::results).
--}}
@php
    $fColor = 'friendlies';
    $fIcons = \App\Support\HallOfFame::iconUrls();
    $fKeys = array_keys($this->options);
    $fIndex = array_search($this->key, $fKeys, true);
    $fArrow = 'flex size-8 items-center justify-center rounded-full bg-white/15 transition hover:bg-white/25 disabled:cursor-default disabled:opacity-30 disabled:hover:bg-white/15';
    $fNavs = [
        [__('Competition'), 'shiftCompetition', $fIndex !== false && $fIndex > 0, $fIndex !== false && $fIndex < count($fKeys) - 1],
        [__('Matchday'), 'shiftRound', $round > 1, $round < \App\Models\Matchday::PER_SEASON],
        [__('Season'), 'shiftSeason', (bool) $older, (bool) $newer],
    ];
@endphp
<section class="comp-banner relative rounded-2xl px-5 py-6 sm:px-8 xl:flex xl:min-h-[8.5rem] xl:items-center" style="{{ \App\Support\CompetitionColors::style($fColor) }}">
    <div class="ui-stripes pointer-events-none absolute inset-0 rounded-2xl"></div>
    <div class="relative z-10 flex w-full flex-col gap-5 md:flex-row md:items-center md:justify-between">
        <div class="flex min-w-0 items-center gap-4">
            <div class="comp-badge flex size-24 shrink-0 items-center justify-center rounded-full shadow-lg sm:size-32" title="{{ __('Trophy to win') }}">
                @if (isset($fIcons[\App\Support\HallOfFame::FRIENDLIES]))
                    <img src="{{ $fIcons[\App\Support\HallOfFame::FRIENDLIES] }}" alt="{{ __('Trophy') }}" title="{{ __('Trophy') }}" class="size-20 object-contain drop-shadow-lg sm:size-28">
                @else
                    <x-ui.icon name="trophy" class="size-9" />
                @endif
            </div>
            <div class="min-w-0 space-y-1">
                <p class="comp-accent text-xs font-bold uppercase tracking-wider">
                    {{ $this->season->title }} – {{ __('Matchday :number', ['number' => $round]) }}
                    @if ($archived) · {{ __('Season archive') }} @endif
                </p>
                <h1 class="text-3xl font-semibold uppercase tracking-tight sm:text-4xl">{{ __('Friendly matches') }}</h1>
            </div>
        </div>

        <div class="flex flex-wrap gap-2">
            @foreach ($fNavs as [$navLabel, $navMethod, $canBack, $canForward])
                <div class="flex items-center gap-1.5 rounded-full bg-black/15 px-1.5 py-1">
                    <button type="button" wire:click="{{ $navMethod }}(-1)" @disabled(!$canBack) class="{{ $fArrow }}"
                        aria-label="{{ $navLabel }}: {{ __('Previous') }}" title="{{ __('Previous') }}">
                        <x-ui.icon name="chevron-left" variant="mini" />
                    </button>
                    <span class="min-w-16 text-center text-[11px] font-bold uppercase tracking-wider">{{ $navLabel }}</span>
                    <button type="button" wire:click="{{ $navMethod }}(1)" @disabled(!$canForward) class="{{ $fArrow }}"
                        aria-label="{{ $navLabel }}: {{ __('Next') }}" title="{{ __('Next') }}">
                        <x-ui.icon name="chevron-right" variant="mini" />
                    </button>
                </div>
            @endforeach
        </div>
    </div>
</section>
