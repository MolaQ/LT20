{{--
    Pasy w barwach rywala Lecha (16.12.2026): zamiast herbów (prawa do logotypów) skośne pasy w barwach
    z panelu Rywale w prawym rogu kafelka, wygaszane w stronę środka; po najechaniu lekko przesuwają się i jaśnieją (rodzic z klasą group). Rodzic musi mieć relative i overflow-hidden,
    a treść kafelka relative, żeby leżała nad pasami. Krycie podaje rodzic klasą (np. opacity-20). Pod pasami szare tło (odcień tekstu motywu: jasnoszary w jasnym, ciemniejszy szary w ciemnym), żeby biały i granatowy były widoczne bez konturów; szarości w barwach praktycznie nie ma. Na kafelku w kolorze klubu (on-club) zamiast szarego biel półprzezroczysta.
    Użycie: <x-rival-bands :name="$matchday->opponent" class="opacity-20" />
--}}
@props(['name', 'onClub' => false])
@php($rbColors = \App\Models\Rival::colorsFor($name))
@if ($rbColors)
    <span {{ $attributes->class('pointer-events-none absolute flex justify-end transition duration-300 ease-out group-hover:translate-x-1.5 group-hover:brightness-125 motion-reduce:transition-none motion-reduce:group-hover:translate-x-0') }} aria-hidden="true"
        style="background: {{ $onClub ? 'rgb(255 255 255 / 0.3)' : 'color-mix(in srgb, var(--ui-ink) 22%, transparent)' }}; top: -20%; bottom: -20%; right: -0.75rem; width: 8rem; gap: 0.3rem; transform: skewX(-28deg);
            mask-image: linear-gradient(to left, #000 30%, transparent 95%); -webkit-mask-image: linear-gradient(to left, #000 30%, transparent 95%)">
        @foreach ($rbColors as $color)
            <span style="height: 100%; width: 0.9rem; background: {{ $color }}"></span>
        @endforeach
    </span>
@endif
