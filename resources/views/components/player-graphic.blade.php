{{--
    Grafika jednego zawodnika 4:5 w stylu kart (App\Support\PlayerGraphics, 03.12.2026): karta z numerem, nazwiskiem
    i drużyną, w której gra najlepiej, a obok „Gdzie gra najlepiej?” z kolejnymi drużynami według kryterium.
    Używają jej Panel → Grafiki zawodników i strona zawodnika (/stars/{zawodnik}). Slot: przycisk udostępniania.
    Props: star (LechPlayer), rows (\App\Support\PlayerGraphics::rows), owners (ile drużyn go ma), by (kryterium), scope (podpis zakresu),
    played (11.12.2026: jedna kolejka, więc „Gdzie zagrał najlepiej?” zamiast „Gdzie gra najlepiej?”).
--}}
@props(['star', 'rows', 'owners', 'by', 'scope', 'played' => false])

@php
    $fmt = fn ($v) => \App\Support\PlayerGraphics::format((float) $v);
    $units = \App\Support\PlayerGraphics::units();
    $best = $rows[0];
    $keys = array_slice(array_values(array_unique([$by, 'experience', 'contribution', in_array($star->position->value, ['goalkeeper', 'defender'], true) ? 'clean_sheets' : 'goals', 'fielded'])), 0, 4);
@endphp

<div {{ $attributes->class('pg') }} data-share-target data-share-size="1080">
    <div class="pg-head">
        <span class="pg-tag">{{ $scope }}</span>
        <x-app-logo-icon class="pg-logo" />
    </div>
    <div class="pg-star">
        <div class="pg-star-in">
            <div class="pg-poster pg-number">{{ $star->number ?? '–' }}</div>
            <div class="pg-pos">{{ $star->position->label() }}</div>
            <div class="pg-poster pg-name">{{ $star->name }}</div>
            <div class="pg-owner"><x-crest :user-id="$best['user_id'] ?? null" :size="26" class="me-[0.6cqw] align-middle [&>svg]:h-auto [&>svg]:w-[3cqw]" />{{ $best['club'] }}</div>
            <div class="pg-stats">
                @foreach ($keys as $key)
                    <div class="{{ $key === $by ? 'pg-hot' : '' }}"><b>{{ $fmt($best[$key]) }}</b>{{ $units[$key] }}</div>
                @endforeach
            </div>
        </div>
    </div>
    <div class="pg-side">
        <h3 class="pg-poster">{{ $played ? __('Where did he play') : __('Where does he play') }} <span class="pg-accent">{{ __('best?') }}</span></h3>
        <p>{{ trans_choice(':count team has him in the squad|:count teams have him in the squad', $owners, ['count' => $owners]) }} · {{ \App\Support\PlayerGraphics::criteria()[$by] }}</p>
        @foreach (array_slice($rows, 1, \App\Support\PlayerGraphics::OWNERS) as $k => $row)
            <div class="pg-row">
                <span class="pg-poster pg-rank">{{ $k + 2 }}</span>
                <x-crest :user-id="$row['user_id'] ?? null" :size="26" class="[&>svg]:h-auto [&>svg]:w-[4cqw]" />
                <span class="pg-row-text"><b>{{ $row['club'] }}</b></span>
                <span class="pg-poster pg-value">{{ $fmt($row['value']) }}</span>
            </div>
        @endforeach
    </div>
    <div class="pg-foot">
        <span>{{ config('club.hashtag') ? '#' . config('club.hashtag') : '' }}</span>
        <span class="pg-site">{{ parse_url((string) config('app.url'), PHP_URL_HOST) ?: config('app.name') }}</span>
    </div>
    {{ $slot }}
</div>
