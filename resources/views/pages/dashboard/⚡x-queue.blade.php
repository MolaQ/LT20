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
    /** Liczba oznaczeń w poście (23.12.2026, App\Support\XAccounts::maxMentions). */
    public int $maxMentions = 0;

    public function mount(): void
    {
        XQueue::seed();
        $this->maxMentions = \App\Support\XAccounts::maxMentions();
    }

    public function saveMaxMentions(): void
    {
        abort_unless(\App\Support\XAccounts::canVerify(auth()->user()), 403);
        $this->validate(['maxMentions' => ['required', 'integer', 'min:1', 'max:'.\App\Support\XAccounts::MAX_MENTIONS]], [], ['maxMentions' => __('Tags in a post')]);
        \App\Support\XAccounts::setMaxMentions($this->maxMentions);
        $this->dispatch('x-max-mentions', value: $this->maxMentions);
        $this->dispatch('ui-toast', variant: 'success', text: __('Saved.'));
    }

    public function render(): View
    {
        return $this->view()->title(__('Publishing on X'));
    }

    /** @return array{due: list<XQueueItem>, waiting: list<array{item: XQueueItem, returns: \Carbon\CarbonInterface|string}>} */
    #[Computed]
    public function summary(): array
    {
        return XQueue::set(XQueue::SUMMARY);
    }

    /** @return array{due: list<XQueueItem>, waiting: list<array{item: XQueueItem, returns: \Carbon\CarbonInterface|string}>} */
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

    /** Strona galerii, z której doda się całą stronę (wszystkie jej grafiki) do zestawu. */
    public string $pageSource = 'players-matchday';

    public function addPage(string $set): void
    {
        abort_unless(in_array($set, XQueue::SETS, true), 422);
        abort_unless(in_array($this->pageSource, array_column(SocialGallery::sources(), 'key'), true), 422);
        XQueue::add($set, $this->pageSource, XQueue::ALL);
        $this->refresh();
        $this->dispatch('ui-toast', variant: 'success', text: __('The whole page was added to the set.'));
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
        'signature' => $signature,
        'maxMentions' => \App\Support\XAccounts::maxMentions(),
        'downloaded' => __('The browser does not allow copying images, so the image was downloaded: attach it to the post on X.'),
    ];
    $repeats = XQueue::repeatLabels();
    $context = $this->context;
    $sets = [
        XQueue::SUMMARY => [__('After the matchday'), $context['summary'] ? __('Matchday :n', ['n' => $context['summary']->number]) : __('No matchday played yet'), $this->summary, 'reorderSummary'],
        XQueue::PROMO => [__('Game promotion'), __('Published graphics come back after :n days at the end of the queue.', ['n' => XQueue::ROTATE_DAYS]), $this->promo, 'reorderPromo'],
    ];
    $returnsLabel = function (\App\Models\XQueueItem $item, $returns): string {
        if ($returns instanceof \Carbon\CarbonInterface) {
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
    <x-admin-graphics-tabs />
    <x-admin-hero :title="__('Publishing on X')" icon="paper-airplane"
        :subtitle="__('Post on X copies the image and opens a new post in a new tab: paste the image (Ctrl+V) and publish. The graphic then leaves the queue until it is due again.')">
        <div class="flex flex-wrap items-center gap-2 text-sm">
            <x-ui.btn size="sm" icon="arrow-path" x-on:click="load(true)" x-bind:disabled="loading">{{ __('Refresh graphics') }}</x-ui.btn>
            <a href="{{ route('dashboard.social') }}" wire:navigate class="rounded-lg bg-white/10 px-3 py-1.5 font-semibold text-white hover:bg-white/20">{{ __('Add graphics in the gallery') }}</a>
        </div>
    </x-admin-hero>
    {{-- Oznaczenia graczy (14.12.2026, App\Support\XAccounts) --}}
    <x-ui.callout icon="link">
        {{ __('Posts tag players from the graphic who have a verified X account and did not turn tagging off: in random order, up to the number set here. The post may be longer than 280 characters: remove the extra tags on X before publishing.') }}
        @if (\App\Support\XAccounts::canVerify(auth()->user()))
            <a href="{{ auth()->user()->hasRole('Admin') ? route('dashboard.users', ['roleFilter' => '__x']) : route('dashboard.x-accounts') }}" wire:navigate class="font-semibold text-club hover:underline">{{ __('X accounts') }} →</a>
            <span class="mt-2 flex flex-wrap items-center gap-2">
                <label for="x-max-mentions" class="font-semibold">{{ __('Tags in a post') }}</label>
                <input id="x-max-mentions" type="number" min="1" max="{{ \App\Support\XAccounts::MAX_MENTIONS }}" wire:model="maxMentions" wire:keydown.enter="saveMaxMentions" class="h-8 w-20 rounded-lg border border-ui-line bg-ui-surface px-2 text-sm text-ui-ink" />
                <x-ui.btn size="sm" icon="check" wire:click="saveMaxMentions">{{ __('Save') }}</x-ui.btn>
                @error('maxMentions') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
            </span>
        @endif
    </x-ui.callout>

    {{-- Cała strona na stałe (np. gwiazdy kolejki: raz jedna grafika, raz kilka) --}}
    <x-ui.card class="flex flex-col gap-2 sm:flex-row sm:items-end">
        <label class="min-w-0 flex-1 space-y-1 text-sm">
            <span class="font-semibold">{{ __('Add a whole page') }}</span>
            <span class="block text-xs text-ui-muted">{{ __('All graphics of the page, however many there are (e.g. stars of the matchday). Single graphics are added in the gallery.') }}</span>
            <select wire:model="pageSource" class="h-9 w-full rounded-lg border border-ui-line bg-ui-surface px-2 text-sm text-ui-ink">
                @foreach ($sources as $source)
                    <option value="{{ $source['key'] }}">{{ $source['label'] }}</option>
                @endforeach
            </select>
        </label>
        <div class="flex gap-1.5">
            <x-ui.btn size="sm" icon="plus" wire:click="addPage('summary')">{{ __('X: after matchday') }}</x-ui.btn>
            <x-ui.btn size="sm" icon="plus" wire:click="addPage('promo')">{{ __('X: promotion') }}</x-ui.btn>
        </div>
    </x-ui.card>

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
                            $all = $item->title === XQueue::ALL;
                            $fallback = $item->title . "\n\n" . $signature;
                            $shown = $all ? __('All graphics of the page') : $item->title;
                        @endphp
                        {{-- Dane wpisu w x-data (Js::from w {{ }}), bo @js nie działa w atrybutach komponentów (x-ui.btn) --}}
                        <li wire:key="x-{{ $item->id }}" data-sort-key="{{ $item->id }}" data-x-source="{{ $item->source }}" data-x-title="{{ $item->title }}" draggable="true"
                            x-on:dragstart="start('{{ $item->id }}')" x-on:dragenter.prevent="enter('{{ $item->id }}')" x-on:dragover.prevent x-on:drop.prevent="drop('{{ $item->id }}')"
                            x-bind:class="over === '{{ $item->id }}' ? 'ring-2 ring-club' : ''"
                            x-data="{ typed: null, k: {{ \Illuminate\Support\Js::from($key) }}, fb: {{ \Illuminate\Support\Js::from($fallback) }}, id: {{ $item->id }} }"
                            @class(['flex cursor-grab flex-col overflow-hidden rounded-xl border border-ui-line bg-ui-surface active:cursor-grabbing', 'sm:col-span-2 xl:col-span-3' => $all])>
                            <div class="flex items-center gap-2 border-b border-ui-line px-2.5 py-1.5">
                                <span class="w-6 shrink-0 text-right text-xs font-bold tabular-nums text-ui-muted">{{ $i + 1 }}.</span>
                                <div class="min-w-0 flex-1">
                                    <p class="truncate text-sm font-semibold" title="{{ $shown }}">{{ $shown }}</p>
                                    <p class="truncate text-[11px] text-ui-muted">{{ $labels[$item->source] ?? $item->source }}</p>
                                </div>
                                <span class="flex shrink-0 flex-col">
                                    <button type="button" x-on:click="move('{{ $item->id }}', -1)" class="text-ui-muted hover:text-club disabled:opacity-30" @disabled($loop->first) aria-label="{{ __('Move up') }}"><x-ui.icon name="chevron-up" variant="micro" class="size-3.5" /></button>
                                    <button type="button" x-on:click="move('{{ $item->id }}', 1)" class="text-ui-muted hover:text-club disabled:opacity-30" @disabled($loop->last) aria-label="{{ __('Move down') }}"><x-ui.icon name="chevron-down" variant="micro" class="size-3.5" /></button>
                                </span>
                                <button type="button" wire:click="remove({{ $item->id }})" wire:confirm="{{ __('Remove this graphic from the set?') }}" class="shrink-0 text-ui-muted hover:text-bad" title="{{ __('Remove from the set') }}" aria-label="{{ __('Remove from the set') }}"><x-ui.icon name="x-mark" variant="micro" class="size-4" /></button>
                            </div>
                            @if ($all)
                                {{-- Cała strona: każda grafika z własnym „Opublikuj na X”; wpis schodzi po ostatniej --}}
                                <div class="p-2.5">
                                    <p x-show="!shot(k)" class="py-6 text-center text-xs text-ui-muted">{{ __('Creating the image…') }}</p>
                                    <p x-show="shot(k)?.missing" x-cloak class="py-6 text-center text-xs text-ui-muted">{{ __('This page has no graphics right now (no data yet). Skip it or try again later.') }}</p>
                                    <div class="grid grid-cols-2 gap-2.5 sm:grid-cols-3 xl:grid-cols-4">
                                        <template x-for="(g, n) in many(k)" :key="g.url">
                                            <div class="flex flex-col overflow-hidden rounded-lg border border-ui-line" x-bind:class="g.done && 'opacity-40'">
                                                <a x-bind:href="g.url" target="_blank" rel="noopener" class="grid aspect-[4/5] place-items-center overflow-hidden bg-ui-raised"><img x-bind:src="g.url" alt="" class="size-full object-contain" /></a>
                                                <p class="truncate px-2 pt-1 text-[11px] font-semibold" x-text="g.title" x-bind:title="g.title"></p>
                                                {{-- Oznaczeni gracze (2.4.165) --}}
                                                <p class="truncate px-2 text-[10px] text-club" x-show="tags(g)" x-text="tags(g)" x-bind:title="tags(g)"></p>
                                                <div class="mt-1 grid grid-cols-2 border-t border-ui-line text-[11px] font-semibold">
                                                    <button type="button" x-on:click="postOne(k, id, n)" x-bind:disabled="g.done" class="py-1.5 text-club hover:bg-ui-raised disabled:opacity-40">{{ __('Post on X') }}</button>
                                                    <button type="button" x-on:click="postOne(k, id, n, false)" x-bind:disabled="g.done" class="border-s border-ui-line py-1.5 hover:bg-ui-raised disabled:opacity-40">{{ __('Skip') }}</button>
                                                </div>
                                            </div>
                                        </template>
                                    </div>
                                    <div class="mt-2 flex flex-wrap items-center gap-1.5">
                                        <x-ui.btn size="xs" variant="ghost" wire:click="published({{ $item->id }})">{{ __('Skip all') }}</x-ui.btn>
                                        <select wire:change="setRepeat({{ $item->id }}, $event.target.value)" class="ms-auto h-7 rounded-lg border border-ui-line bg-ui-surface px-1.5 text-[11px] text-ui-ink" title="{{ __('When it comes back') }}">
                                            @foreach ($repeats as $value => $label)
                                                <option value="{{ $value }}" @selected($item->repeat === $value)>{{ $label }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                </div>
                            @else
                                <a x-bind:href="shot(k)?.url || '#'" target="_blank" rel="noopener" class="grid aspect-[4/5] place-items-center overflow-hidden bg-ui-raised">
                                    <img x-show="shot(k)?.url" x-bind:src="shot(k)?.url" alt="" class="size-full object-contain" />
                                    <span x-show="!shot(k)" class="px-2 text-center text-xs text-ui-muted">{{ __('Creating the image…') }}</span>
                                    <span x-show="shot(k)?.missing" x-cloak class="px-3 text-center text-xs text-ui-muted">{{ __('This graphic is not on its page right now (no data yet). Skip it or try again later.') }}</span>
                                </a>
                                <div class="space-y-2 p-2.5">
                                    {{-- Bez maxlength (2.4.165): tekst z oznaczeniami bywa dłuższy niż 280 znaków, nadmiar admin usuwa w X --}}
                                    <textarea rows="3" x-bind:value="text(k, typed, fb)" x-on:input="typed = $event.target.value"
                                        class="w-full resize-y rounded-lg border border-ui-line bg-ui-surface px-2 py-1 text-xs text-ui-ink focus:border-club focus:outline-none"></textarea>
                                    {{-- Kogo grafika oznacza (2.4.165): pusto, gdy nikt z grafiki nie ma zweryfikowanego konta X ze zgodą --}}
                                    <p x-show="shot(k)?.url" x-cloak class="text-[11px]" x-bind:class="tags(shot(k)) ? 'text-club' : 'text-ui-muted'"
                                        x-text="tags(shot(k)) ? @js(__('Tagged on X:')) + ' ' + tags(shot(k)) : @js(__('Nobody to tag: no player on this graphic has a verified X account with tagging on.'))"></p>
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <x-ui.btn size="xs" variant="primary" icon="paper-airplane" x-on:click="post(k, id, text(k, typed, fb))">{{ __('Post on X') }}</x-ui.btn>
                                        <x-ui.btn size="xs" variant="ghost" wire:click="published({{ $item->id }})">{{ __('Skip') }}</x-ui.btn>
                                        <select wire:change="setRepeat({{ $item->id }}, $event.target.value)" class="ms-auto h-7 rounded-lg border border-ui-line bg-ui-surface px-1.5 text-[11px] text-ui-ink" title="{{ __('When it comes back') }}">
                                            @foreach ($repeats as $value => $label)
                                                <option value="{{ $value }}" @selected($item->repeat === $value)>{{ $label }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                </div>
                            @endif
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
                                <span class="min-w-0 flex-1 truncate font-semibold" title="{{ $item->title }}">{{ $item->title === XQueue::ALL ? __('All graphics of the page') . ': ' . ($labels[$item->source] ?? $item->source) : $item->title }}</span>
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
