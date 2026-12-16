{{--
    Pasy w barwach rywala Lecha (16.12.2026): zamiast herbów (prawa do logotypów) skośne pasy w barwach
    z panelu Rywale w prawym rogu kafelka, wygaszane w stronę środka; po najechaniu lekko przesuwają się i jaśnieją (rodzic z klasą group). Rodzic musi mieć relative i overflow-hidden,
    a treść kafelka relative, żeby leżała nad pasami. Krycie podaje rodzic klasą (np. opacity-20).
    Użycie: <x-rival-bands :name="$matchday->opponent" class="opacity-20" />
--}}
@props(['name'])
@php($rbColors = \App\Models\Rival::colorsFor($name))
@if ($rbColors)
    <span {{ $attributes->class('pointer-events-none absolute flex justify-end transition duration-300 ease-out group-hover:translate-x-1.5 group-hover:brightness-125 motion-reduce:transition-none motion-reduce:group-hover:translate-x-0') }} aria-hidden="true"
        style="top: -20%; bottom: -20%; right: -0.75rem; width: 8rem; gap: 0.3rem; transform: skewX(-28deg);
            mask-image: linear-gradient(to left, #000 30%, transparent 95%); -webkit-mask-image: linear-gradient(to left, #000 30%, transparent 95%)">
        @foreach ($rbColors as $color)
            {{-- Biały czy granatowy pas zlewa się z tłem kafelka, więc dostaje kontur w kontrze (16.12.2026) --}}
            <span style="height: 100%; width: 0.9rem; background: {{ $color }}; box-shadow: inset 0 0 0 2px {{ \App\Support\MatchdayGraphics::isLight($color) ? 'rgb(0 0 0 / 0.45)' : 'rgb(255 255 255 / 0.35)' }}"></span>
        @endforeach
    </span>
@endif
