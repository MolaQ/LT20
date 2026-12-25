{{--
    Widżet do ramki na stronach kibiców (App\Http\Controllers\WidgetController, 25.12.2026): najbliższy mecz z typami
    kibiców i przycisk do gry albo ostatni wynik. Samodzielna strona z własnym CSS, żeby ramka ładowała się w ułamku sekundy.
--}}
@php
    $club = (string) config('club.short_name', 'Lech');
    $utm = fn (string $url) => $url . (str_contains($url, '?') ? '&' : '?') . 'utm_source=widzet';
    $rivalUrl = $match ? $utm(route('rivals', ['slug' => \App\Support\RivalPages::slug($match->opponent)])) : null;
    $colors = $match ? \App\Models\Rival::colorsFor($match->opponent) : [];
    $rivalColor = $colors[0] ?? '#64748b';
    if (in_array(strtolower($rivalColor), ['#ffffff', '#fff'], true)) {
        $rivalColor = $colors[1] ?? '#64748b';
    }
    $parts = $crowd && $crowd['lech'] !== null
        ? [[$club, $crowd['lech'], '#1d4ed8'], [__('Drawn result'), $crowd['draw'], '#94a3b8'], [(string) $match->opponent, $crowd['opponent'], $rivalColor]]
        : [];
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ \App\Support\ClubText::game() }}</title>
    <style>
        *{box-sizing:border-box;margin:0;padding:0}
        body{font:14px/1.4 system-ui,-apple-system,'Segoe UI',Roboto,sans-serif;color:{{ $dark ? '#e2e8f0' : '#0f172a' }};background:{{ $dark ? '#0b1220' : '#ffffff' }}}
        a{color:inherit;text-decoration:none}
        .w{display:flex;flex-direction:column;gap:10px;padding:14px;border:1px solid {{ $dark ? '#1e293b' : '#e2e8f0' }};border-radius:16px;min-height:100vh}
        .top{display:flex;align-items:center;justify-content:space-between;gap:8px;font-size:12px}
        .brand{display:flex;align-items:center;gap:6px;font-weight:700}
        .brand img{width:22px;height:22px}
        .muted{color:{{ $dark ? '#94a3b8' : '#64748b' }}}
        .fx{font-size:18px;font-weight:700;line-height:1.25}
        .score{font-variant-numeric:tabular-nums}
        .bar{display:flex;height:10px;border-radius:99px;overflow:hidden;background:{{ $dark ? '#1e293b' : '#f1f5f9' }}}
        .leg{display:grid;grid-template-columns:repeat(3,1fr);gap:6px;font-size:12px;margin-top:5px}
        .leg span{display:flex;align-items:center;gap:4px;min-width:0;white-space:nowrap}
        .leg em{font-style:normal;min-width:0;overflow:hidden;text-overflow:ellipsis}.leg b{flex:none}
        .leg span:nth-child(2){justify-content:center}.leg span:nth-child(3){justify-content:flex-end}
        .dot{display:inline-block;width:8px;height:8px;border-radius:50%;flex:none}
        .row{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin-top:auto}
        .btn{display:inline-flex;align-items:center;border-radius:99px;padding:8px 14px;font-weight:600;background:#1d4ed8;color:#fff}
        .lnk{font-weight:600;color:{{ $dark ? '#93c5fd' : '#1d4ed8' }}}
    </style>
</head>
<body>
    <div class="w">
        <div class="top">
            <a class="brand" href="{{ $utm(route('home')) }}" target="_blank" rel="noopener">
                <img src="{{ asset(config('club.logo')) }}" alt="" width="22" height="22">
                {{ \App\Support\ClubText::game() }}
            </a>
            @if ($match)
                <span class="muted">{{ $upcoming ? __('Next match') : __('Last match') }}</span>
            @endif
        </div>

        @if ($match)
            <div>
                <p class="fx">{{ $match->fixture }} @unless ($upcoming)<span class="score">{{ $match->scoreLine() }}</span>@endunless</p>
                <p class="muted">
                    @if ($match->competitionLabel()){{ $match->competitionLabel() }} · @endif
                    {{ $upcoming ? $match->kickoff_at?->translatedFormat('l j F, H:i') : $match->kickoff_at?->translatedFormat('j F Y') }}
                </p>
            </div>
            <div>
                <p style="font-weight:600;margin-bottom:5px">{{ __('How the fans tip') }}</p>
                @if ($parts === [])
                    <p class="muted">{{ $crowd['count'] > 0 ? __('Too few tips to show the split yet.') : __('No tips yet. Be the first!') }}</p>
                @else
                    <div class="bar">
                        @foreach ($parts as [, $percent, $color])
                            @if ($percent > 0)<span style="width:{{ $percent }}%;background:{{ $color }}"></span>@endif
                        @endforeach
                    </div>
                    <div class="leg">
                        @foreach ($parts as [$label, $percent, $color])
                            <span><i class="dot" style="background:{{ $color }}"></i><em>{{ $label }}</em> <b>{{ $percent }}%</b></span>
                        @endforeach
                    </div>
                @endif
                <p class="muted" style="font-size:12px;margin-top:4px">{{ trans_choice(':count tip|:count tips', $crowd['count'], ['count' => $crowd['count']]) }}</p>
            </div>
            <div class="row">
                <a class="btn" href="{{ $utm(route($upcoming ? 'register' : 'home')) }}" target="_blank" rel="noopener">{{ $upcoming ? __('Tip for free') : __('Play for free') }}</a>
                <a class="lnk" href="{{ $rivalUrl }}" target="_blank" rel="noopener">{{ __('Fan tips and match history') }} →</a>
            </div>
        @else
            <p class="fx">{{ __('Lech Poznań predictor') }}</p>
            <p class="muted">{{ __('Tip the score of every Lech match for free.') }}</p>
            <div class="row"><a class="btn" href="{{ $utm(route('home')) }}" target="_blank" rel="noopener">{{ __('Play for free') }}</a></div>
        @endif
    </div>
</body>
</html>
