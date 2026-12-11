<?php

use App\Models\XQueueItem;
use App\Support\SocialGallery;
use App\Support\XQueue;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Publikacja na X (11.12.2026, App\Support\XQueue): ręczna kolejka grafik w dwóch osobnych zestawach,
 * „Po kolejce” i „Promocja”. Obrazki robi przeglądarka (resources/js/x-queue.js) ze stron galerii mediów.
 * „Opublikuj na X” kopiuje obrazek, otwiera nowy post na X w nowej karcie i zdejmuje grafikę z kolejki do jej powrotu.
 * Grafiki do zestawów dodaje się w galerii (Grafiki i wpisy) przyciskami „X: po kolejce” i „X: promocja”.
 */
new class extends Component
{
    public function mount(): void
    {
        XQueue::seed();
    }

    public function render(): View
    {
        return $this->view()->title(__('Publishing on X'));
    }

    /** @return array{due: list<XQueueItem>, waiting: list<array{item: XQueueItem, returns: \Illuminate\Support\Carbon|string}>} */
    #[Computed]
    public function summary(): array
    {
        return XQueue::set(XQueue::SUMMARY);
    }

    /** @return array{due: list<XQueueItem>, waiting: list<array{item: XQueueItem, returns: \Illuminate\Support\Carbon|string}>} */
    #[Computed]
    public function promo(): array
    {
        return XQueue::set(XQueue::PROMO);
    }

    /** @return array{summary: ?\App\Models\Matchday, next: ?\App\Models\Matchday, tips: int} */
    #[Computed]
    public function context(): array
    {
        return XQueue::context();
    }

    private function refresh(): void
    {
        unset($this->summary, $this->promo, $this->context);
    }

    public function published(int $id): void
    {
        XQueue::published(XQueueItem::findOrFail($id));
        $this->refresh();
    }

    public function restore(int $id): void
    {
        XQueue::restore(XQueueItem::findOrFail($id));
        $this->refresh();
    }

    public function remove(int $id): void
    {
        XQueueItem::whereKey($id)->delete();
        $this->refresh();
        $this->dispatch('ui-toast', text: __('Removed from the set.'));
    }

    public function setRepeat(int $id, string $repeat): void
    {
        abort_unless(in_array($repeat, XQueue::REPEATS, true), 422);
        XQueueItem::findOrFail($id)->forceFill(['repeat' => $repeat])->save();
        $this->refresh();
    }

    /** @param  list<int|string>  $keys */
    public function reorderSummary(array $keys): void
    {
        XQueue::reorder(XQueue::SUMMARY, array_values($keys));
        $this->refresh();
    }

    /** @param  list<int|string>  $keys */
    public function reorderPromo(array $keys): void
    {
        XQueue::reorder(XQueue::PROMO, array_values($keys));
        $this->refresh();
    }
}; ?>

@php
    $sources = array_map(fn (array $s) => ['key' => $s['key'], 'label' => $s['label'], 'url' => $s['url']], SocialGallery::sources());
    $labels = array_column($sources, 'label', 'key');
    $site = parse_url((string) config('app.url'), PHP_URL_HOST) ?: config('app.name');
    $signature = trim((config('club.hashtag') ? '#' . config('club.hashtag') . ' ' : '') . $site);
    $config = [
        'progress' => __('Loading graphics: :page (:current of :total)…'),
        'copied' => __('Image copied and a new post on X opened: paste the image (Ctrl+V) and publish.'),
        'downloaded' => __('The browser does not allow copying images, so the image was downloaded: attach it to the post on X.'),
    ];
    $repeats = XQueue::repeatLabels();
    $context = $this->context;
    $sets = [
        XQueue::SUMMARY => [__('After the matchday'), $context['summary'] ? __('Matchday :n', ['n' => $context['summary']->number]) : __('No matchday played yet'), $this->summary, 'reorderSummary'],
        XQueue::PROMO => [__('Game promotion'), __('Published graphics come back after :n days at the end of the queue.', ['n' => XQueue::ROTATE_DAYS]), $this->promo, 'reorderPromo'],
    ];
    $returnsLabel = function (\App\Models\XQueueItem $item, $returns): string {
        if ($returns instanceof \Illuminate\Support\Carbon) {
            return __('back :date', ['date' => $returns->translatedFormat('D j.m H:i')]);
        }

        return match ($item->repeat) {
            XQueue::TIPS => __('back after new tips'),
            XQueue::DAILY => __('back before the next match'),
            default => __('back after the next matchday'),
        };
    };
@endphp

<div class="flex w-full flex-col gap-6" x-data="xQueue({{ \Illuminate\Support\Js::from($sources) }}, {{ \Illuminate\Support\Js::from($config) }})">
    <x-admin-hero :title="__('Publishing on X')" icon="paper-airplane"
        :subtitle="__('Post on X copies the image and opens a new post in a new tab: paste the image (Ctrl+V) and publish. The graphic then leaves the queue until it is due again.')">
        <div class="flex flex-wrap items-center gap-2 text-sm">
            <x-ui.btn size="sm" icon="arrow-path" x-on:click="load(true)" x-bind:disabled="loading">{{ __('Refresh graphics') }}</x-ui.btn>
            <a href="{{ route('dashboard.social') }}" wire:navigate class="rounded-lg bg-white/10 px-3 py-1.5 font-semibold text-white hover:bg-white/20">{{ __('Add graphics in the gallery') }}</a>
        </div>
    </x-admin-hero>

    <p x-show="loading" x-cloak class="flex items-center gap-2 text-sm text-ui-muted">
        <svg class="size-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true">
            <circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="3" opacity=".25" />
            <path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round" />
        </svg>
        <span x-text="progress"></span>
    </p>

    @foreach ($sets as $set => [$heading, $subtitle, $list, $reorder])
        <section class="space-y-3" wire:key="set-{{ $set }}">
            <div>
                <x-ui.heading size="lg" level="2">{{ $heading }} <span class="tabular-nums text-ui-muted">({{ count($list['due']) }})</span></x-ui.heading>
                <x-ui.text class="text-xs">{{ $subtitle }}</x-ui.text>
            </div>

            @if ($list['due'] === [])
                <x-ui.card class="text-sm text-ui-muted">{{ __('Nothing to publish now.') }}</x-ui.card>
            @else
                <ol class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3" x-data="queueSort('{{ $reorder }}')">
                    @foreach ($list['due'] as $i => $item)
                        @php
                            $key = $item->source . '|' . $item->title;
                            $fallback = $item->title . "\n\n" . $signature;
                        @endphp
                        <li wire:key="x-{{ $item->id }}" data-sort-key="{{ $item->id }}" data-x-source="{{ $item->source }}" data-x-title="{{ $item->title }}" draggable="true"
                            x-on:dragstart="start('{{ $item->id }}')" x-on:dragenter.prevent="enter('{{ $item->id }}')" x-on:dragover.prevent x-on:drop.prevent="drop('{{ $item->id }}')"
                            x-bind:class="over === '{{ $item->id }}' ? 'ring-2 ring-club' : ''"
                            x-data="{ typed: null }"
                            class="flex cursor-grab flex-col overflow-hidden rounded-xl border border-ui-line bg-ui-surface active:cursor-grabbing">
                            <div class="flex items-center gap-2 border-b border-ui-line px-2.5 py-1.5">
                                <span class="w-6 shrink-0 text-right text-xs font-bold tabular-nums text-ui-muted">{{ $i + 1 }}.</span>
                                <div class="min-w-0 flex-1">
                                    <p class="truncate text-sm font-semibold" title="{{ $item->title }}">{{ $item->title }}</p>
                                    <p class="truncate text-[11px] text-ui-muted">{{ $labels[$item->source] ?? $item->source }}</p>
                                </div>
                                <span class="flex shrink-0 flex-col">
                                    <button type="button" x-on:click="move('{{ $item->id }}', -1)" class="text-ui-muted hover:text-club disabled:opacity-30" @disabled($loop->first) aria-label="{{ __('Move up') }}"><x-ui.icon name="chevron-up" variant="micro" class="size-3.5" /></button>
                                    <button type="button" x-on:click="move('{{ $item->id }}', 1)" class="text-ui-muted hover:text-club disabled:opacity-30" @disabled($loop->last) aria-label="{{ __('Move down') }}"><x-ui.icon name="chevron-down" variant="micro" class="size-3.5" /></button>
                                </span>
                                <button type="button" wire:click="remove({{ $item->id }})" wire:confirm="{{ __('Remove this graphic from the set?') }}" class="shrink-0 text-ui-muted hover:text-bad" title="{{ __('Remove from the set') }}" aria-label="{{ __('Remove from the set') }}"><x-ui.icon name="x-mark" variant="micro" class="size-4" /></button>
                            </div>
                            <a x-bind:href="shot(@js($key))?.url || '#'" target="_blank" rel="noopener" class="grid aspect-[4/5] place-items-center overflow-hidden bg-ui-raised">
                                <img x-show="shot(@js($key))?.url" x-bind:src="shot(@js($key))?.url" alt="" class="size-full object-contain" />
                                <span x-show="!shot(@js($key))" class="px-2 text-center text-xs text-ui-muted">{{ __('Creating the image…') }}</span>
                                <span x-show="shot(@js($key))?.missing" x-cloak class="px-3 text-center text-xs text-ui-muted">{{ __('This graphic is not on its page right now (no data yet). Skip it or try again later.') }}</span>
                            </a>
                            <div class="space-y-2 p-2.5">
                                <textarea rows="3" maxlength="280" x-bind:value="text(@js($key), typed, @js($fallback))" x-on:input="typed = $event.target.value"
                                    class="w-full resize-y rounded-lg border border-ui-line bg-ui-surface px-2 py-1 text-xs text-ui-ink focus:border-club focus:outline-none"></textarea>
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <x-ui.btn size="xs" variant="primary" icon="paper-airplane" x-on:click="post(@js($key), {{ $item->id }}, text(@js($key), typed, @js($fallback)))">{{ __('Post on X') }}</x-ui.btn>
                                    <x-ui.btn size="xs" variant="ghost" wire:click="published({{ $item->id }})">{{ __('Skip') }}</x-ui.btn>
                                    <select wire:change="setRepeat({{ $item->id }}, $event.target.value)" class="ms-auto h-7 rounded-lg border border-ui-line bg-ui-surface px-1.5 text-[11px] text-ui-ink" title="{{ __('When it comes back') }}">
                                        @foreach ($repeats as $value => $label)
                                            <option value="{{ $value }}" @selected($item->repeat === $value)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                        </li>
                    @endforeach
                </ol>
            @endif

            @if ($list['waiting'] !== [])
                <details class="rounded-xl border border-ui-line bg-ui-surface">
                    <summary class="cursor-pointer px-3 py-2 text-sm font-semibold">{{ __('Waiting to come back') }} <span class="tabular-nums text-ui-muted">({{ count($list['waiting']) }})</span></summary>
                    <ul class="divide-y divide-ui-line border-t border-ui-line">
                        @foreach ($list['waiting'] as ['item' => $item, 'returns' => $returns])
                            <li wire:key="xw-{{ $item->id }}" class="flex items-center gap-2 px-3 py-1.5 text-xs">
                                <span class="min-w-0 flex-1 truncate font-semibold" title="{{ $item->title }}">{{ $item->title }}</span>
                                <span class="shrink-0 text-ui-muted">{{ $returnsLabel($item, $returns) }}</span>
                                <button type="button" wire:click="restore({{ $item->id }})" class="shrink-0 font-semibold text-club hover:underline">{{ __('Back to the queue') }}</button>
                                <button type="button" wire:click="remove({{ $item->id }})" wire:confirm="{{ __('Remove this graphic from the set?') }}" class="shrink-0 text-ui-muted hover:text-bad" aria-label="{{ __('Remove from the set') }}"><x-ui.icon name="x-mark" variant="micro" class="size-3.5" /></button>
                            </li>
                        @endforeach
                    </ul>
                </details>
            @endif
        </section>
    @endforeach
</div>
