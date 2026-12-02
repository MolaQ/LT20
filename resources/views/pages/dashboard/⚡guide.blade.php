<?php

use App\Enums\Permission;
use App\Models\GuideItem;
use App\Support\Audit;
use App\Support\Guide;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Zasady gry i FAQ (14.11.2026): admin poprawia, dodaje, usuwa i przestawia pozycje akordeonów ze stron /rules i /faq.
 * Przy pierwszym wejściu teksty domyślne kopiują się do tabeli guide_items (Guide::ensureEditable), a „Przywróć domyślne”
 * wraca do nich. Treść jak w newsach: pusty wiersz = nowy akapit, można użyć prostego HTML (pogrubienie, link, lista).
 * Zakładka „Kawka” (14.11.2026): jedna pozycja, tekst karty „Postaw kawkę” na stronie wsparcia (bez dodawania,
 * usuwania i przestawiania). Uprawnienie: news-create (ta sama grupa „Treści”).
 */
new class extends Component {
    #[Url(as: 'rodzaj', except: 'rules')]
    public string $kind = 'rules';

    public ?int $editId = null;
    public string $title = '';
    public string $body = '';

    public function mount(): void
    {
        $this->authorizeEdit();
        $this->kind = in_array($this->kind, GuideItem::KINDS, true) ? $this->kind : 'rules';
        Guide::ensureEditable($this->kind);
    }

    public function render(): View
    {
        return $this->view()->title(__('Rules, FAQ and coffee'));
    }

    public function updatedKind(): void
    {
        $this->kind = in_array($this->kind, GuideItem::KINDS, true) ? $this->kind : 'rules';
        Guide::ensureEditable($this->kind);
        $this->cancel();
        unset($this->items);
    }

    #[Computed]
    public function items()
    {
        return GuideItem::where('kind', $this->kind)->orderBy('position')->orderBy('id')->get();
    }

    public function edit(int $id): void
    {
        $item = $this->find($id);
        $this->editId = $item->id;
        $this->title = $item->title;
        $this->body = $item->body;
    }

    /** Nowa pozycja na końcu listy (od razu w trybie edycji). */
    public function add(): void
    {
        $this->authorizeEdit();
        abort_if($this->kind === 'coffee', 403);
        $this->editId = 0;
        $this->title = '';
        $this->body = '';
    }

    public function save(): void
    {
        $this->authorizeEdit();
        $data = $this->validate([
            'title' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:10000'],
        ], [], ['title' => __('Title'), 'body' => __('Content')]);

        if ($this->editId) {
            $this->find($this->editId)->update($data);
        } else {
            GuideItem::create($data + ['kind' => $this->kind, 'position' => (int) GuideItem::where('kind', $this->kind)->max('position') + 1]);
        }

        Audit::log('guide.saved', null, [], ['kind' => $this->kind], $data['title']);
        $this->cancel();
        unset($this->items);
        $this->dispatch('ui-toast', text: __('Saved.'), variant: 'success');
    }

    public function cancel(): void
    {
        $this->reset('editId', 'title', 'body');
        $this->resetValidation();
    }

    public function delete(int $id): void
    {
        $this->authorizeEdit();
        abort_if($this->kind === 'coffee', 403);
        $item = $this->find($id);
        Audit::log('guide.deleted', null, ['kind' => $this->kind], [], $item->title);
        $item->delete();
        unset($this->items);
        $this->dispatch('ui-toast', text: __('Deleted.'), variant: 'success');
    }

    /** Przestawia pozycję o jedno miejsce w górę (-1) albo w dół (1). */
    public function move(int $id, int $direction): void
    {
        $this->authorizeEdit();
        $list = $this->items->values();
        $index = $list->search(fn (GuideItem $i) => $i->id === $id);
        $other = $index === false ? null : $list->get($index + ($direction < 0 ? -1 : 1));

        if (!$other) {
            return;
        }

        // Kolejność od nowa (1, 2, 3 …), żeby równe pozycje nie blokowały przestawiania.
        $ids = $list->pluck('id')->all();
        [$ids[$index], $ids[$index + ($direction < 0 ? -1 : 1)]] = [$other->id, $id];
        foreach ($ids as $i => $itemId) {
            GuideItem::whereKey($itemId)->update(['position' => $i + 1]);
        }

        unset($this->items);
    }

    /** Wraca do tekstów domyślnych (zmiany z panelu znikają). */
    public function restoreDefaults(): void
    {
        $this->authorizeEdit();
        GuideItem::where('kind', $this->kind)->delete();
        Guide::ensureEditable($this->kind);
        Audit::log('guide.restored', null, [], ['kind' => $this->kind], match ($this->kind) { 'faq' => __('FAQ'), 'coffee' => __('Coffee'), default => __('Rules of the game') });
        $this->dispatch('ui-sheet', name: 'restore-guide', open: false);
        $this->cancel();
        unset($this->items);
        $this->dispatch('ui-toast', text: __('Default texts restored.'), variant: 'success');
    }

    private function find(int $id): GuideItem
    {
        return GuideItem::where('kind', $this->kind)->findOrFail($id);
    }

    private function authorizeEdit(): void
    {
        abort_unless(auth()->user()?->can(Permission::NewsCreate->value), 403);
    }
}; ?>

<div class="flex h-full w-full flex-1 flex-col gap-6" x-data="{ gq: '' }">
    {{-- Baner (2.12.2026): zakładki stron jako przyciski z liczbą pozycji, wyszukiwarka po tytułach i treści --}}
    @php
        $kindCounts = \App\Models\GuideItem::query()->selectRaw('kind, count(*) as total')->groupBy('kind')->pluck('total', 'kind');
    @endphp
    <x-admin-hero :title="__('Rules, FAQ and coffee')" icon="book-open"
        :subtitle="__('Texts of the Rules of the game, FAQ and coffee pages. An empty line starts a new paragraph; simple HTML (bold, links, lists) works too.')">
        <div class="grid grid-cols-3 gap-3">
            @foreach (['rules' => __('Rules of the game'), 'faq' => __('FAQ'), 'coffee' => __('Coffee')] as $key => $label)
                <button type="button" wire:click="$set('kind', '{{ $key }}')" class="text-start">
                    <x-admin-hero-stat :label="$label" :value="(int) ($kindCounts[$key] ?? 0)"
                        :class="'h-full transition hover:bg-white/[0.12]' . ($kind === $key ? ' ring-2! ring-(--club-accent)!' : '')" />
                </button>
            @endforeach
        </div>
        <div class="flex flex-wrap gap-2">
            @if ($kind !== 'coffee')
                <button type="button" wire:click="add"
                    class="inline-flex items-center gap-1.5 rounded-xl bg-(--club-accent) px-3 py-2 text-sm font-bold text-(--club-deep) transition hover:brightness-105">
                    <x-ui.icon name="plus" variant="mini" class="size-4" />{{ __('Add an item') }}
                </button>
            @endif
            <a href="{{ route(match ($kind) { 'faq' => 'faq', 'coffee' => 'support', default => 'rules' }) }}" target="_blank"
                class="inline-flex items-center gap-1.5 rounded-xl bg-white/10 px-3 py-2 text-sm font-semibold ring-1 ring-white/15 transition hover:bg-white/20">
                <x-ui.icon name="arrow-top-right-on-square" variant="mini" class="size-4" />{{ __('Open the page') }}
            </a>
        </div>
    </x-admin-hero>

    <div class="w-full sm:w-80" x-show="$wire.editId === null">
        <x-ui.input x-model="gq" icon="magnifying-glass" :placeholder="__('Search in titles and texts...')" :aria-label="__('Search')" />
    </div>

    <div class="space-y-2">
        @foreach ($this->items as $item)
            <div wire:key="guide-{{ $item->id }}" class="rounded-2xl border border-ui-line bg-ui-surface shadow-sm transition hover:border-club/40"
                x-show="gq.length < 2 || @js(mb_strtolower($item->title . ' ' . strip_tags($item->body))).includes(gq.toLowerCase())">
                @if ($editId === $item->id)
                    @include('partials.guide-edit-form')
                @else
                    <div class="flex items-start gap-3 p-4">
                        @if ($kind !== 'coffee')
                        <span class="mt-0.5 flex size-7 shrink-0 items-center justify-center rounded-full bg-ui-raised text-xs font-bold tabular-nums">{{ $loop->iteration }}</span>
                        @endif
                        <button type="button" wire:click="edit({{ $item->id }})" class="min-w-0 flex-1 text-start">
                            <span class="block font-semibold">{{ $item->title }}</span>
                            <span class="mt-0.5 line-clamp-2 block text-sm text-ui-muted">{{ \Illuminate\Support\Str::limit(strip_tags($item->body), 220) }}</span>
                        </button>
                        <div class="flex shrink-0 items-center gap-0.5">
                            @if ($kind !== 'coffee')
                            <x-ui.btn variant="ghost" size="sm" icon="chevron-up" :disabled="$loop->first" wire:click="move({{ $item->id }}, -1)" :aria-label="__('Move up')" />
                            <x-ui.btn variant="ghost" size="sm" icon="chevron-down" :disabled="$loop->last" wire:click="move({{ $item->id }}, 1)" :aria-label="__('Move down')" />
                            @endif
                            <x-ui.btn variant="ghost" size="sm" icon="pencil" wire:click="edit({{ $item->id }})" :aria-label="__('Edit')" />
                            @if ($kind !== 'coffee')
                            <x-ui.btn variant="ghost" size="sm" icon="trash" wire:click="delete({{ $item->id }})" wire:confirm="{{ __('Delete this item?') }}" :aria-label="__('Delete')" />
                            @endif
                        </div>
                    </div>
                @endif
            </div>
        @endforeach

        @if ($editId === 0)
            <div class="rounded-2xl border-2 border-dashed border-club/50 bg-ui-surface shadow-sm">
                @include('partials.guide-edit-form')
            </div>
        @endif
    </div>

    <div>
        <x-ui.btn variant="ghost" size="sm" icon="arrow-uturn-left" x-on:click="$dispatch('ui-sheet', { name: 'restore-guide' })">{{ __('Restore default texts') }}</x-ui.btn>
    </div>

    <x-ui.modal name="restore-guide" class="min-w-[22rem]">
        <div class="space-y-6">
            <div>
                <x-ui.heading size="lg">{{ __('Restore default texts?') }}</x-ui.heading>
                <x-ui.text class="mt-2">{{ __('Your changes on this tab will be replaced with the default texts.') }}</x-ui.text>
            </div>
            <div class="flex justify-end gap-2">
                <x-ui.modal.close>
                    <x-ui.btn variant="ghost">{{ __('Cancel') }}</x-ui.btn>
                </x-ui.modal.close>
                <x-ui.btn variant="danger" wire:click="restoreDefaults">{{ __('Restore') }}</x-ui.btn>
            </div>
        </div>
    </x-ui.modal>
</div>
