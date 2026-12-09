{{--
    Sezon w liczbach (PremiumStats::wrap, 09.12.2026): kafelki z punktami, miejscem w lidze, najlepszą kolejką, celnością,
    dokładnymi wynikami, ulubionym typem i najwyższym zwycięstwem, z przyciskiem udostępnienia grafiki.
    Parametry: wrap (wynik PremiumStats::wrap), team (User do herbu), seasonTitle, title (nagłówek).
    Używane w „Moje statystyki” (Twój sezon w liczbach) i na profilu drużyny (Sezon w liczbach, dla każdego).
--}}
@php
    $wrapTiles = array_values(array_filter([
        [__('points in the season'), $wrap['points'], __(':tip for tips, :bonus bonus', ['tip' => $wrap['tip_points'], 'bonus' => $wrap['bonus']])],
        $wrap['league'] ? [__('place in the league'), $wrap['league']['place'] . '.', $wrap['league']['name'] . ' · ' . __('of :count teams', ['count' => $wrap['league']['of']])] : null,
        $wrap['best'] ? [__('best matchday'), $wrap['best']['points'], __('Matchday :number', ['number' => $wrap['best']['number']])] : null,
        [__('correct outcomes'), $wrap['outcome'] . '%', trans_choice(':count matchday played|:count matchdays played', $wrap['played'], ['count' => $wrap['played']])],
        [__('exact scores'), $wrap['exact'], __('bullseyes in the season')],
        $wrap['favourite'] ? [__('favourite tip'), config('club.short_name') . ' ' . $wrap['favourite'][0] . ':' . $wrap['favourite'][1], trans_choice(':count time|:count times', $wrap['favourite'][2], ['count' => $wrap['favourite'][2]])] : null,
        $wrap['win'] ? [__('biggest win'), $wrap['win']['score'], $wrap['win']['rival'] . ' · ' . $wrap['win']['competition']] : null,
    ]));
@endphp
<section data-share-target class="overflow-hidden rounded-2xl border border-ui-line bg-ui-surface">
    <div class="comp-banner flex items-center justify-between gap-3 !rounded-none !border-x-0 !border-t-0 px-5 py-4 !shadow-none" style="{{ \App\Support\CompetitionColors::style('league_1') }}">
        <div class="relative flex min-w-0 items-center gap-3">
            <x-crest :team="$team" :size="36" class="drop-shadow" />
            <div class="min-w-0">
                <p class="text-[11px] font-bold uppercase tracking-widest opacity-80">{{ $seasonTitle }}</p>
                <h2 class="truncate font-display text-xl font-bold">{{ $title }}</h2>
            </div>
        </div>
        <div class="relative"><x-share-image free :title="$title" /></div>
    </div>
    <div class="grid grid-cols-2 gap-2 p-3 sm:grid-cols-3 lg:grid-cols-4">
        @foreach ($wrapTiles as [$label, $value, $note])
            <div class="{{ $loop->first ? 'bg-club text-club-ink' : 'bg-ui-raised' }} flex min-w-0 flex-col rounded-xl px-3 py-2.5">
                <span class="truncate text-[11px] font-semibold uppercase tracking-wide {{ $loop->first ? 'opacity-80' : 'text-ui-muted' }}">{{ $label }}</span>
                <b class="ui-num truncate font-display text-2xl leading-tight">{{ $value }}</b>
                <span class="truncate text-[11px] {{ $loop->first ? 'opacity-80' : 'text-ui-muted' }}">{{ $note }}</span>
            </div>
        @endforeach
    </div>
</section>
