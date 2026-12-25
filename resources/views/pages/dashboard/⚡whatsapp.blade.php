<?php

use App\Models\Matchday;
use App\Support\WhatsAppQueue;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Publikacja na kanale WhatsApp (25.12.2026, App\Support\WhatsAppQueue): wpisy kolejki (dzień przed, ostatnie
 * przypomnienie przed końcem typowania, po kolejce) z grafiką i gotowym tekstem. WhatsApp nie ma API do kanałów,
 * więc „Udostępnij” otwiera okno udostępniania telefonu (resources/js/wa-queue.js), a wpis schodzi z kolejki.
 */
new class extends Component
{
    public function render(): View
    {
        return $this->view()->title(__('Publishing on WhatsApp'));
    }

    /** @return list<array{kind: string, matchday: Matchday, title: string, source: string, url: string, graphic: string, text: string}> */
    #[Computed]
    public function due(): array
    {
        return WhatsAppQueue::due();
    }

    /** @return list<array{kind: string, matchday: Matchday, at: string, title: string}> */
    #[Computed]
    public function recent(): array
    {
        return WhatsAppQueue::recent();
    }

    /** Udostępniony albo pominięty wpis znika z kolejki. */
    public function mark(string $kind, int $matchday): void
    {
        WhatsAppQueue::mark(Matchday::findOrFail($matchday), $kind);
        unset($this->due, $this->recent);
    }

    public function restore(string $kind, int $matchday): void
    {
        WhatsAppQueue::restore(Matchday::findOrFail($matchday), $kind);
        unset($this->due, $this->recent);
    }
}; ?>

@php
    $channel = WhatsAppQueue::channelUrl();
    $config = [
        'channel' => $channel,
        'fileName' => str(\App\Support\ClubText::game())->slug() . '-whatsapp.png',
        'textCopied' => __('Text copied.'),
        'copyFailed' => __('The browser did not allow copying. Select the text and copy it yourself.'),
        'shared' => __('Shared. The post left the queue.'),
        'desktopCopied' => __('Image copied and the channel opened: paste the image (Ctrl+V), then copy the text with the button and paste it too.'),
        'desktopDownloaded' => __('The image was downloaded and the channel opened: attach the image, then copy the text with the button.'),
    ];
    $icons = [WhatsAppQueue::EVE => 'calendar-days', WhatsAppQueue::REMINDER => 'clock', WhatsAppQueue::RESULTS => 'trophy'];
@endphp

<div class="flex w-full flex-col gap-6" x-data="waQueue({{ \Illuminate\Support\Js::from($config) }})">
    <x-admin-graphics-tabs />
    <x-admin-hero :title="__('Publishing on WhatsApp')" icon="share"
        :subtitle="__('WhatsApp has no way to post on a channel automatically, so the game prepares each post and sends you a push. On your phone tap Share, pick WhatsApp and your channel.')">
        <div class="flex flex-wrap items-center gap-2 text-sm">
            <x-ui.btn size="sm" icon="arrow-path" x-on:click="load(true)" x-bind:disabled="loading">{{ __('Refresh graphics') }}</x-ui.btn>
            @if ($channel)
                <a href="{{ $channel }}" target="_blank" rel="noopener" class="rounded-lg bg-white/10 px-3 py-1.5 font-semibold text-white hover:bg-white/20">{{ __('Open the channel') }}</a>
            @endif
        </div>
    </x-admin-hero>

    @if (! WhatsAppQueue::on())
        <x-ui.callout variant="warning" icon="exclamation-triangle">
            {{ __('The WhatsApp channel module is turned off. Turn it on in Modules.') }}
            <a href="{{ route('dashboard.modules') }}" wire:navigate class="font-semibold text-club hover:underline">{{ __('Modules') }} →</a>
        </x-ui.callout>
    @elseif (! $channel)
        <x-ui.callout variant="warning" icon="exclamation-triangle">
            {{ __('Enter the channel address (https://whatsapp.com/channel/…) in Club and brand, Social profiles. Until then players do not see the channel and you get no pushes.') }}
            <a href="{{ route('dashboard.club-settings') }}" wire:navigate class="font-semibold text-club hover:underline">{{ __('Club and brand') }} →</a>
        </x-ui.callout>
    @endif

    <section class="space-y-3">
        <x-ui.heading size="lg" level="2">{{ __('To share now') }} <span class="tabular-nums text-ui-muted">({{ count($this->due) }})</span></x-ui.heading>

        @if ($this->due === [])
            <x-ui.card class="text-sm text-ui-muted">
                {{ __('Nothing to share now. Posts come by themselves: the day before the match, :minutes minutes before kick-off and after the matchday is settled.', ['minutes' => \App\Support\Push::REMINDER_MINUTES]) }}
            </x-ui.card>
        @else
            <ol class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
                @foreach ($this->due as $i => $item)
                    @php
                        $key = $item['kind'] . '-' . $item['matchday']->id;
                    @endphp
                    <li wire:key="wa-{{ $key }}" data-wa-key="{{ $key }}" data-wa-url="{{ $item['url'] }}" data-wa-graphic="{{ $item['graphic'] }}"
                        x-data="{ typed: {{ \Illuminate\Support\Js::from($item['text']) }}, k: {{ \Illuminate\Support\Js::from($key) }} }"
                        class="flex animate-[ui-rise_.35s_ease-out_both] flex-col overflow-hidden rounded-2xl border border-ui-line bg-ui-surface" style="animation-delay: {{ $i * 60 }}ms">
                        <div class="flex items-center gap-2.5 border-b border-ui-line px-3 py-2">
                            <span class="grid size-8 shrink-0 place-items-center rounded-lg bg-[#25d366]/15 text-[#128c4a]"><x-ui.icon :name="$icons[$item['kind']]" variant="mini" class="size-4" /></span>
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-sm font-semibold">{{ $item['title'] }}</p>
                                <p class="truncate text-[11px] text-ui-muted">{{ $item['matchday']->fixture }}@if ($item['kind'] !== WhatsAppQueue::RESULTS && $item['matchday']->kickoff_at) · {{ __('until :time', ['time' => $item['matchday']->kickoff_at->format('H:i')]) }}@endif</p>
                            </div>
                            <span class="shrink-0 rounded-md bg-amber-100 px-1.5 py-0.5 text-[11px] font-bold text-amber-800 dark:bg-amber-950 dark:text-amber-300">{{ __('now') }}</span>
                        </div>
                        <a x-bind:href="shot(k)?.url || '#'" target="_blank" rel="noopener" class="grid aspect-[4/5] place-items-center overflow-hidden bg-ui-raised">
                            <img x-show="shot(k)?.url" x-bind:src="shot(k)?.url" alt="" class="size-full object-contain" x-transition.opacity.duration.300ms />
                            <span x-show="!shot(k)" class="flex items-center gap-2 px-2 text-center text-xs text-ui-muted">
                                <svg class="size-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="3" opacity=".25" /><path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round" /></svg>
                                {{ __('Creating the image…') }}
                            </span>
                            <span x-show="shot(k)?.missing" x-cloak class="px-3 text-center text-xs text-ui-muted">{{ __('No graphic right now. You can share the text alone.') }}</span>
                        </a>
                        <div class="space-y-2 p-3">
                            <textarea rows="5" x-model="typed" class="w-full resize-y rounded-xl border border-ui-line bg-ui-surface px-2.5 py-1.5 text-sm text-ui-ink focus:border-club focus:outline-none" aria-label="{{ __('Post text') }}"></textarea>
                            <div class="grid grid-cols-[1fr_auto_auto] gap-1.5">
                                <button type="button" x-on:click="publish(k, '{{ $item['kind'] }}', {{ $item['matchday']->id }}, typed)" x-bind:disabled="busy === k"
                                    class="wa-pulse inline-flex h-11 items-center justify-center gap-2 rounded-xl bg-[#25d366] px-3 text-sm font-bold text-[#05361b] transition active:scale-[.97] disabled:opacity-60">
                                    @include('partials.whatsapp-icon', ['class' => 'size-5'])
                                    {{ __('Share') }}
                                </button>
                                <button type="button" x-on:click="copy(typed)" class="grid size-11 place-items-center rounded-xl border border-ui-line text-ui-muted transition hover:text-ui-ink active:scale-95" title="{{ __('Copy text') }}" aria-label="{{ __('Copy text') }}">
                                    <x-ui.icon name="clipboard-document-check" variant="mini" />
                                </button>
                                <button type="button" wire:click="mark('{{ $item['kind'] }}', {{ $item['matchday']->id }})" class="h-11 rounded-xl px-3 text-sm font-semibold text-ui-muted transition hover:bg-ui-raised hover:text-ui-ink">{{ __('Skip') }}</button>
                            </div>
                        </div>
                    </li>
                @endforeach
            </ol>
        @endif
    </section>

    @if ($this->recent !== [])
        <details class="rounded-xl border border-ui-line bg-ui-surface">
            <summary class="cursor-pointer px-3 py-2 text-sm font-semibold">{{ __('Recently shared or skipped') }}</summary>
            <ul class="divide-y divide-ui-line border-t border-ui-line">
                @foreach ($this->recent as $row)
                    <li wire:key="war-{{ $row['kind'] }}-{{ $row['matchday']->id }}" class="flex items-center gap-2 px-3 py-2 text-xs">
                        <span class="min-w-0 flex-1 truncate font-semibold">{{ $row['title'] }}</span>
                        <span class="shrink-0 text-ui-muted">{{ \Illuminate\Support\Carbon::parse($row['at'])->timezone(config('app.timezone'))->translatedFormat('D j.m H:i') }}</span>
                        <button type="button" wire:click="restore('{{ $row['kind'] }}', {{ $row['matchday']->id }})" class="shrink-0 font-semibold text-club hover:underline">{{ __('Back to the queue') }}</button>
                    </li>
                @endforeach
            </ul>
        </details>
    @endif
</div>
