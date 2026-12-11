{{--
    Plakietka punktów za kartkę w protokole (MatchReport::cardPoints, 11.12.2026): żółta 1, druga żółta 3, czerwona 7.
    Pierwsza żółta zawodnika, który dostał drugą żółtą, jest przekreślona (liczy się tylko 3 pkt).
    Zmienne: $info (['points' => int, 'void' => bool] albo null).
--}}
@if ($info)
    <span @class([
        'shrink-0 whitespace-nowrap rounded-full px-1.5 py-0.5 text-[10px] font-extrabold tabular-nums',
        'bg-ui-raised text-ui-muted line-through' => $info['void'],
        'bg-yellow-100 text-yellow-800 dark:bg-yellow-500/20 dark:text-yellow-200' => ! $info['void'] && $info['points'] === \App\Support\AwardRace::YELLOW_POINTS,
        'bg-red-100 text-red-800 dark:bg-red-500/20 dark:text-red-200' => ! $info['void'] && $info['points'] !== \App\Support\AwardRace::YELLOW_POINTS,
    ]) title="{{ $info['void'] ? __('Included in the two yellow cards') : __('Card points') }}">{{ __(':count pts', ['count' => $info['points']]) }}</span>
@endif
