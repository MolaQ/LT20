{{--
    Grafika zaproszenia w formacie relacji 9:16 (09.12.2026): „[zespół] zaprasza Cię do gry” z linkiem zapraszającym gracza
    (App\Support\Referrals, premium za zaproszonych) i trzema krokami gry. Dla każdego gracza (x-share-image free).
    Pod grafiką strony wsparcia, obok karty „Zaproś kibiców”.
--}}
@php
    $me = auth()->user();
@endphp

@if ($me && $me->roles->isNotEmpty())
    @php
        $link = \App\Support\Referrals::link($me);
        $short = preg_replace('#^https?://(www\.)?#', '', $link);
        $team = $me->team_name ?: $me->name;
    @endphp
    <x-ui.card class="space-y-3">
        <div class="text-center">
            <x-ui.heading size="lg">{{ __('Invitation image') }}</x-ui.heading>
            <x-ui.text class="text-sm">{{ __('Post it in a story or send it to friends: the link on the image is your invitation link.') }}</x-ui.text>
        </div>
        <div data-share-target data-share-size="1080" class="relative mx-auto flex aspect-[9/16] w-[300px] flex-col overflow-hidden rounded-3xl bg-linear-to-b from-lech-900 via-lech-800 to-lech-600 p-6 text-center text-white sm:w-[340px]">
            <div class="pointer-events-none absolute inset-0 bg-[repeating-linear-gradient(-60deg,rgb(255_255_255/0.045)_0_14px,transparent_14px_28px)]"></div>
            <div class="relative flex items-center justify-center gap-2">
                <x-app-logo-icon class="size-9 shrink-0 drop-shadow" />
                <span class="text-xl font-black tracking-tight">{{ config('club.brand.prefix') }}<span class=\"font-light text-blue-300\">{{ config('club.brand.suffix') }}</span></span>
            </div>

            <div class="relative mt-8">
                <div class="truncate text-sm font-bold uppercase tracking-[0.2em] text-amber-300">{{ $team }}</div>
                <div class="pg-poster mt-1 text-4xl leading-none">{{ __('invites you to the game') }}</div>
                <div class="mt-3 text-base font-semibold text-white/85">{{ __('Show who knows Lech better.') }}</div>
            </div>

            <ol class="relative my-auto space-y-2 text-left">
                @foreach ([__('Tip the score of Lech\'s match'), __('Answer yes/no questions and pick players'), __('Climb from the backyard to Ekstraklasa')] as $i => $step)
                    <li class="flex items-center gap-2.5 rounded-xl bg-white/12 px-3 py-2 text-sm font-bold ring-1 ring-white/15">
                        <span class="pg-poster grid size-7 shrink-0 place-items-center rounded-full bg-amber-400 text-lg text-lech-900">{{ $i + 1 }}</span>{{ $step }}
                    </li>
                @endforeach
            </ol>

            <div class="relative rounded-2xl bg-white px-4 py-3 text-lech-900">
                <div class="text-xs font-black uppercase tracking-wider">{{ __('Play for free') }}</div>
                <div class="truncate text-base font-extrabold">{{ $short }}</div>
            </div>

            <x-share-image free :title="__('Invitation')" class="absolute end-3 top-3 text-white" />
        </div>
    </x-ui.card>
@endif
