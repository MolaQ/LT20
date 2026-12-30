{{--
    Gablota w trzech częściach (2.4.179): Trofea (puchary za rozgrywki), Nagrody i wyróżnienia (MVP, Złota Piłka, Złoty But,
    Złote Rękawice, królowie strzelców...) oraz Pamiątki (Niebieski proporzec, trofea pór roku, najskuteczniejszy typer roku).
    Podział: HallOfFame::cabinetSection; puste części się nie pokazują. Każda część to zwykła x-trophy-cabinet,
    parametry jak w niej ($items, $icons, $scales), a klasa (np. liczba kolumn w podglądzie panelu) idzie do każdej siatki.
--}}
@props(['items' => [], 'icons' => [], 'scales' => []])

<div class="space-y-5">
    @foreach (\App\Support\HallOfFame::cabinetGroups($items) as $section => $group)
        <section class="space-y-2.5" wire:key="cab-section-{{ $section }}">
            <div class="flex items-center gap-2">
                <x-ui.icon :name="['trophies' => 'trophy', 'awards' => 'star', 'keepsakes' => 'archive-box'][$section] ?? 'trophy'" class="size-4 text-amber-500" />
                <h3 class="text-xs font-bold uppercase tracking-wider text-ui-muted">{{ $group['label'] }}</h3>
                <span class="text-xs font-semibold tabular-nums text-ui-muted/70">{{ collect($group['items'])->sum(fn ($i) => $i['count'] ?? 1) }}</span>
                <span class="h-px flex-1 bg-ui-line" aria-hidden="true"></span>
            </div>
            <x-trophy-cabinet :items="$group['items']" :icons="$icons" :scales="$scales" :class="$attributes->get('class')" />
        </section>
    @endforeach
</div>
