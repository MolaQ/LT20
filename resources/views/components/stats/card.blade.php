{{--
    Karta statystyk (przebudowa „Moje statystyki”, 16.12.2026): nagłówek z ikoną w barwie klubu, tytułem i opcjonalnym
    opisem albo elementem po prawej (slot action). Kolory z tokenów motywu (ui-*), więc działa w jasnym i ciemnym.
    Użycie: <x-stats.card icon="chart-bar" :title="…" :hint="…"> treść </x-stats.card>
--}}
@props(['icon' => null, 'title', 'hint' => null])

<section {{ $attributes->class('flex min-w-0 flex-col gap-4 rounded-2xl border border-ui-line bg-ui-surface p-4 shadow-sm sm:p-5') }}>
    <header class="flex items-start gap-3">
        @if ($icon)
            <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-club/10 text-club ring-1 ring-club/20">
                <x-ui.icon :name="$icon" class="size-5" />
            </span>
        @endif
        <div class="min-w-0 flex-1">
            <h2 class="font-display text-lg font-bold leading-tight">{{ $title }}</h2>
            @if ($hint)
                <p class="mt-0.5 text-sm text-ui-muted">{{ $hint }}</p>
            @endif
        </div>
        @isset($action)
            <div class="shrink-0">{{ $action }}</div>
        @endisset
    </header>
    {{ $slot }}
</section>
