{{--
    Grafika Niebieskiego proporca do mediów społecznościowych (27.12.2026): przed meczem „Mecz o proporzec”, po meczu
    „Proporzec zmienia barwy!” albo „Proporzec obroniony!”. Herby z x-crest, więc przy publikacji na X oznaczają się
    gracze ze zweryfikowanym kontem (App\Support\XAccounts). $match z App\Support\Pennant::matchOf, $after: grafika po meczu,
    $top, $cta, $site, $hashtag ze strony grafik.
--}}
@php
    $played = $match['holder_goals'] !== null && $match['rival_goals'] !== null;
    $after = $after && $played && in_array($match['outcome'], [\App\Support\Pennant::DEFENDED, \App\Support\Pennant::CAPTURED], true);
    $captured = $after && $match['outcome'] === \App\Support\Pennant::CAPTURED;
    $holderName = (string) $match['holder']?->name;
    $rivalName = (string) $match['rival']?->name;
    $holderUser = $match['holder']?->user_id;
    $rivalUser = $match['rival']?->user_id;
    $rounds = $after && ! $captured && $holderUser && $match['holder']
        ? \App\Support\Pennant::roundsUntil((int) $match['holder']->season_id, (int) $match['number'], (int) $holderUser) : 0;
    $roundsText = trans_choice(':count matchday|:count matchdays', $rounds, ['count' => $rounds]);
    [$title, $headline, $text] = match (true) {
        $captured => [__('The pennant changes colours'), __('The pennant changes colours!'),
            __('The pennant changes colours! :new beat :old :score (:competition) and takes the Blue pennant. Who will take it next matchday? :site', ['new' => $rivalName, 'old' => $holderName, 'score' => $match['rival_goals'] . ':' . $match['holder_goals'], 'competition' => $match['competition'], 'site' => $site])],
        $after => [__('The pennant defended'), __('The pennant defended!'),
            __(':holder defended the Blue pennant against :rival :score (:competition). :count with the pennant this season. :site', ['holder' => $holderName, 'rival' => $rivalName, 'score' => $match['holder_goals'] . ':' . $match['rival_goals'], 'competition' => $match['competition'], 'count' => $roundsText, 'site' => $site])],
        default => [__('Match for the pennant'), __('Match for the pennant'),
            __('Match for the Blue pennant in matchday :n: :holder defends it against :rival (:competition). Who will hold it after the matchday? :site', ['n' => $match['number'], 'holder' => $holderName, 'rival' => $rivalName, 'competition' => $match['competition'], 'site' => $site])],
    };
    $verdict = match (true) {
        $captured => __(':team takes the Blue pennant', ['team' => $rivalName]),
        $after => __(':team: :count with the pennant', ['team' => $holderName, 'count' => $roundsText]),
        default => __(':team defends the pennant', ['team' => $holderName]),
    };
@endphp
<x-graphic-card :title="__('Blue pennant') . ': ' . $title" :when="$after ? __('After the match') : __('Before the match')" :text="$text . $hashtag"
    background="linear-gradient(135deg, #061331 0%, #0a2a66 55%, #0b4ea2 100%)">
    {{-- Krata w barwach fany, mocniejsza u góry --}}
    <div class="pointer-events-none absolute inset-0 opacity-[.14] [mask-image:radial-gradient(130%_100%_at_50%_0%,#000_20%,transparent_75%)]"
        style="background: conic-gradient(var(--pennant-1, #0b4ea2) 25%, var(--pennant-2, #fff) 0 50%, var(--pennant-1, #0b4ea2) 0 75%, var(--pennant-2, #fff) 0) 0 0 / 30px 30px"></div>
    <div class="relative flex h-full flex-col p-4">
        {!! $top !!}
        <div class="mt-3 flex items-center gap-3">
            <span class="w-14 shrink-0">{!! \App\Support\Pennant::flag(false) !!}</span>
            <div class="min-w-0">
                <div class="text-[10px] font-bold uppercase tracking-widest text-sky-200">{{ __('Blue pennant') }}</div>
                <div @class(['text-xl font-black uppercase leading-tight', 'text-amber-300' => $captured])>{{ $headline }}</div>
            </div>
        </div>
        <div class="my-auto grid grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] items-center gap-2">
            @foreach ([[$match['holder'], $holderName, $captured], [$match['rival'], $rivalName, false]] as $i => [$team, $name, $dim])
                @if ($i === 1)
                    <div class="text-center">
                        @if ($played && $after)
                            <span class="inline-block rounded-lg bg-white px-2.5 py-1 text-2xl font-black tabular-nums text-[#0b2f74] shadow">{{ $match['holder_goals'] }}:{{ $match['rival_goals'] }}</span>
                        @else
                            <span class="text-2xl font-black opacity-80">VS</span>
                        @endif
                    </div>
                @endif
                <div @class(['flex min-w-0 flex-col items-center gap-1.5 text-center', 'opacity-60' => $dim])>
                    <x-crest :team="$team" :size="64" class="drop-shadow-lg" />
                    <span class="line-clamp-2 w-full break-words text-sm font-bold leading-tight">{{ $name }}</span>
                </div>
            @endforeach
        </div>
        <div class="text-center text-[11px] uppercase tracking-widest text-sky-200">{{ $match['competition'] }} &middot; {{ __('Matchday :n', ['n' => $match['number']]) }}</div>
        <div class="mt-1 mb-2 text-center text-sm font-bold">{{ $verdict }}</div>
        {!! $cta !!}
    </div>
</x-graphic-card>
