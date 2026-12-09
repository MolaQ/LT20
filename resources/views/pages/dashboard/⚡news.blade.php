<?php

use App\Enums\Permission;
use App\Models\News;
use App\Support\Audit;
use App\Support\NewsCover;
use App\Support\NewsHtml;
use App\Support\NewsImage;
use App\Support\SystemFeed;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * Newsy na stronę główną: lista z wyszukiwarką, filtrem i sortowaniem, dodawanie, edycja, publikacja
 * i usuwanie (uprawnienie news-create). Niepublikowany news to szkic. Pierwsza publikacja trafia też do
 * informacji systemowych. Treść pisze się w edytorze (x-news-editor), zapisuje jako HTML po białej liście (NewsHtml).
 * Nowy wygląd (2.12.2026): baner z liczbami (opublikowane, szkice, oceny, odsetek kciuków w górę), karty z miniaturą
 * pierwszego obrazka, paskiem ocen i odnośnikiem do newsa na stronie.
 */
new class extends Component {
    use WithFileUploads;
    use WithPagination;

    /** Sortowanie listy: klucz => etykieta. */
    public const SORTS = ['newest', 'oldest', 'title', 'popular', 'unpopular'];

    #[Url(except: '')]
    public string $search = '';

    #[Url(as: 'status', except: '')]
    public string $statusFilter = '';

    #[Url(except: 'newest')]
    public string $sort = 'newest';

    public ?int $editId = null;
    public string $title = '';
    /** Lead (09.12.2026): pusty przy zapisie podpowiada się z pierwszego akapitu treści. */
    public string $lead = '';
    public string $body = '';
    /** Okładka: ścieżka zapisanej (NewsCover) i nowo wgrywany plik. */
    public ?string $coverPath = null;
    public $cover = null;
    public bool $publish = true;

    /** Obrazek wgrywany z edytora (od razu zapisywany przez storeImage). */
    public $image = null;

    public ?int $deleteId = null;

    public function render(): View
    {
        return $this->view()->title(__('News'));
    }

    public function updated(string $name): void
    {
        if (in_array($name, ['search', 'statusFilter', 'sort'], true)) {
            $this->resetPage();
        }
    }

    public function resetFilters(): void
    {
        $this->reset('search', 'statusFilter', 'sort');
        $this->resetPage();
    }

    #[Computed]
    public function counts(): array
    {
        return [
            '' => News::count(),
            'published' => News::whereNotNull('published_at')->count(),
            'draft' => News::whereNull('published_at')->count(),
        ];
    }

    /**
     * Liczby do banera: oceny wszystkich newsów i ostatnia publikacja.
     *
     * @return array{up: int, down: int, last: ?\Carbon\CarbonInterface}
     */
    #[Computed]
    public function stats(): array
    {
        $votes = \Illuminate\Support\Facades\DB::table('news_votes')->selectRaw('sum(case when value = 1 then 1 else 0 end) as up, sum(case when value = -1 then 1 else 0 end) as down')->first();
        $last = News::whereNotNull('published_at')->max('published_at');

        return [
            'up' => (int) ($votes->up ?? 0),
            'down' => (int) ($votes->down ?? 0),
            'last' => $last ? \Illuminate\Support\Carbon::parse($last) : null,
        ];
    }

    #[Computed]
    public function items()
    {
        $search = trim($this->search);

        $query = News::with('author')
            ->withVoteCounts()
            ->when($this->statusFilter === 'published', fn ($q) => $q->whereNotNull('published_at'))
            ->when($this->statusFilter === 'draft', fn ($q) => $q->whereNull('published_at'))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(fn ($w) => $w->where('title', 'like', $like)->orWhere('body', 'like', $like));
            });

        match (in_array($this->sort, self::SORTS, true) ? $this->sort : 'newest') {
            'oldest' => $query->orderByRaw('coalesce(published_at, created_at) asc')->oldest('id'),
            'title' => $query->orderBy('title'),
            'popular' => $query->orderByDesc('up_count')->orderBy('down_count'),
            'unpopular' => $query->orderByDesc('down_count')->orderBy('up_count'),
            // Najnowsze: najpierw szkice, potem według daty publikacji.
            default => $query->orderByRaw('published_at is not null')->latest('published_at')->latest('id'),
        };

        return $query->paginate(20);
    }

    public function openForm(?int $id = null): void
    {
        $this->authorize(Permission::NewsCreate->value);
        $this->reset('editId', 'title', 'lead', 'body', 'publish', 'image', 'cover', 'coverPath');
        $this->resetValidation();

        if ($id) {
            $news = News::findOrFail($id);
            $this->editId = $news->id;
            $this->title = $news->title;
            $this->lead = (string) $news->lead;
            $this->coverPath = $news->cover;
            // Stary news (zwykły tekst) otwiera się w edytorze jako akapity.
            $this->body = NewsHtml::render($news->body);
            $this->publish = $news->published_at !== null;
        }

        $this->dispatch('news-editor-load', html: $this->body);
        $this->dispatch('ui-sheet', name: 'news-form');
    }

    /** Zapisuje obrazek wgrany w edytorze i zwraca jego adres (edytor wstawia go w miejscu kursora). */
    public function storeImage(): ?string
    {
        $this->authorize(Permission::NewsCreate->value);
        $this->validate(['image' => ['required', 'image', 'mimes:png,jpg,jpeg,webp,gif', 'max:5120']], [], ['image' => __('Image')]);

        $url = NewsImage::store($this->image);
        $this->reset('image');

        return $url;
    }

    /** Lead z pierwszego akapitu treści (krótki akapit przechodzi z treści do leadu). */
    public function suggestLead(): void
    {
        $split = NewsHtml::splitLead(NewsHtml::clean($this->body));
        $this->lead = $split['lead'];
        if ($split['body'] !== NewsHtml::clean($this->body)) {
            $this->body = $split['body'];
            $this->dispatch('news-editor-load', html: $this->body);
        }
    }

    public function removeCover(): void
    {
        $this->reset('cover');
        $this->coverPath = null;
    }

    public function save(): void
    {
        $this->authorize(Permission::NewsCreate->value);

        $this->body = NewsHtml::clean($this->body);
        // Bez leadu: podpowiedź z pierwszego akapitu (lead jest zawsze, bo pokazuje go karta i udostępnienie).
        if (trim($this->lead) === '') {
            $split = NewsHtml::splitLead($this->body);
            $this->lead = $split['lead'];
            $this->body = $split['body'];
        }
        $this->lead = trim((string) preg_replace('/\s+/u', ' ', $this->lead));

        $this->validate([
            'title' => ['required', 'string', 'max:150'],
            'lead' => ['required', 'string', 'max:'.NewsHtml::LEAD_MAX],
            'body' => ['nullable', 'string', 'max:30000'],
            'cover' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:8192'],
        ], [], ['title' => __('Title'), 'lead' => __('Lead'), 'body' => __('Content'), 'cover' => __('Cover')]);

        $news = $this->editId ? News::findOrFail($this->editId) : new News(['user_id' => auth()->id()]);
        $old = $news->only(['title', 'published_at']);
        $firstPublish = $this->publish && $news->published_at === null;

        $oldCover = $news->cover;
        $cover = $this->cover ? NewsCover::store($this->cover) : $this->coverPath;
        if ($oldCover && $oldCover !== $cover) {
            NewsCover::delete($oldCover);
        }

        $news->fill([
            'title' => trim($this->title),
            'lead' => $this->lead,
            'cover' => $cover,
            'body' => $this->body,
            // Data publikacji zostaje przy edycji opublikowanego newsa.
            'published_at' => $this->publish ? ($news->published_at ?? now()) : null,
        ])->save();

        Audit::log($this->editId ? 'news.updated' : 'news.created', null, $old, $news->only(['title', 'published_at']), $news->title);

        if ($firstPublish) {
            SystemFeed::record('news', 'News: :title', ['title' => $news->title], 'news.show', ['news' => $news->id], auth()->id());
        }

        $this->dispatch('ui-sheet', name: 'news-form', open: false);
        $this->reset('editId', 'title', 'lead', 'body', 'publish', 'cover', 'coverPath');
        unset($this->items, $this->counts, $this->stats);
        $this->dispatch('ui-toast', variant: 'success', text: __('News saved.'));
    }

    public function confirmDelete(int $id): void
    {
        $this->authorize(Permission::NewsCreate->value);
        $this->deleteId = News::findOrFail($id)->id;

        $this->dispatch('ui-sheet', name: 'delete-news');
    }

    public function delete(): void
    {
        $this->authorize(Permission::NewsCreate->value);
        $news = News::findOrFail((int) $this->deleteId);
        $news->delete(); // oceny usuwa klucz obcy (cascade)

        Audit::log('news.deleted', null, ['title' => $news->title], [], $news->title);

        $this->dispatch('ui-sheet', name: 'delete-news', open: false);
        $this->reset('deleteId');
        unset($this->items, $this->counts, $this->stats);
    }
}; ?>

<div class="flex h-full w-full flex-1 flex-col gap-6">
    @php
        $stats = $this->stats;
        $rated = $stats['up'] + $stats['down'];
    @endphp

    <x-admin-hero :title="__('News')" icon="newspaper" :subtitle="__('Announcements on the home page. Logged-in players can rate them.')">
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <x-admin-hero-stat :label="__('Published')" :value="$this->counts['published']" />
            <x-admin-hero-stat :label="__('Drafts')" :value="$this->counts['draft']" :tone="$this->counts['draft'] > 0 ? 'warn' : null" />
            <x-admin-hero-stat :label="__('Thumbs up share')" :value="$rated ? round($stats['up'] * 100 / $rated) . '%' : '—'"
                :percent="$rated ? $stats['up'] * 100 / $rated : null" />
            <x-admin-hero-stat :label="__('Last published')" :value="$stats['last']?->diffForHumans(short: true) ?? '—'" class="[&_b]:text-xl sm:[&_b]:text-2xl" />
        </div>
    </x-admin-hero>

    {{-- Wyszukiwarka, filtr statusu (z licznikami) i sortowanie; nowy news po prawej --}}
    <div class="flex flex-col gap-3 rounded-2xl border border-ui-line bg-ui-surface p-3 sm:p-4">
        <div class="flex flex-wrap items-center gap-2">
            <div class="min-w-0 flex-1 sm:max-w-96">
                <x-ui.input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Search in title and content...')" />
            </div>
            <x-ui.btn variant="primary" icon="plus" wire:click="openForm" class="ms-auto">{{ __('New news') }}</x-ui.btn>
        </div>
        <x-ui.filter-pills model="statusFilter" :value="$statusFilter" :label="__('Status')" :counts="$this->counts"
            :options="['' => __('All'), 'published' => __('Published'), 'draft' => __('Drafts')]" />
        <div class="flex flex-wrap items-center gap-2">
            <x-ui.filter-pills model="sort" :value="$sort" :label="__('Sort')" :options="[
                'newest' => __('Newest first'),
                'oldest' => __('Oldest first'),
                'title' => __('Title A–Z'),
                'popular' => __('Most thumbs up'),
                'unpopular' => __('Most thumbs down'),
            ]" />
            @if ($search !== '' || $statusFilter !== '' || $sort !== 'newest')
                <x-ui.btn size="sm" variant="ghost" icon="x-mark" wire:click="resetFilters">{{ __('Clear filters') }}</x-ui.btn>
            @endif
        </div>
    </div>

    <div class="grid gap-3 lg:grid-cols-2">
        @forelse ($this->items as $news)
            @php
                preg_match('/<img[^>]+src="([^"]+)"/i', (string) $news->body, $img);
                $thumb = $news->thumbUrl() ?? ($img[1] ?? null);
                $votes = $news->up_count + $news->down_count;
                $words = count(preg_split('/\s+/u', trim(\App\Support\NewsHtml::plain($news->body)), -1, PREG_SPLIT_NO_EMPTY) ?: []);
            @endphp
            <article wire:key="news-{{ $news->id }}"
                class="{{ $news->published_at ? 'border-ui-line' : 'border-dashed border-amber-400/70' }} group flex gap-3 overflow-hidden rounded-2xl border bg-ui-surface p-3 transition hover:border-club/40 hover:shadow-md sm:p-4">
                {{-- Miniatura: pierwszy obrazek newsa albo znak w barwach klubu --}}
                <div class="relative hidden size-24 shrink-0 overflow-hidden rounded-xl bg-(--club-deep) sm:block">
                    @if ($thumb)
                        <img src="{{ $thumb }}" alt="" loading="lazy" class="size-full object-cover transition duration-300 group-hover:scale-105">
                    @else
                        <span class="ui-stripes absolute inset-0"></span>
                        <x-ui.icon name="newspaper" class="absolute inset-0 m-auto size-9 text-(--club-accent)" />
                    @endif
                </div>
                <div class="flex min-w-0 flex-1 flex-col gap-1.5">
                    <div class="flex items-start gap-2">
                        <div class="min-w-0 flex-1">
                            <div class="mb-0.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-ui-muted">
                                @if ($news->published_at)
                                    <span class="inline-flex items-center gap-1 font-semibold text-green-700 dark:text-green-400"><span class="size-1.5 rounded-full bg-green-500"></span>{{ __('Published') }}</span>
                                @else
                                    <span class="inline-flex items-center gap-1 font-semibold text-amber-700 dark:text-amber-400"><span class="size-1.5 rounded-full bg-amber-500"></span>{{ __('Draft') }}</span>
                                @endif
                                <span title="{{ ($news->published_at ?? $news->created_at)?->format('d.m.Y H:i') }}">{{ ($news->published_at ?? $news->created_at)?->diffForHumans() }}</span>
                                <span>· {{ $news->author?->name ?? '–' }}</span>
                                <span>· {{ trans_choice(':count word|:count words', $words) }}</span>
                            </div>
                            <h3 class="line-clamp-2 font-display text-base font-bold leading-snug">{{ $news->title }}</h3>
                        </div>
                        <div class="flex shrink-0 gap-0.5">
                            @if ($news->published_at)
                                <x-ui.btn size="xs" variant="ghost" icon="arrow-top-right-on-square" :href="route('news.show', $news)" target="_blank" :aria-label="__('Open on the site')" />
                            @endif
                            <x-ui.btn size="xs" variant="ghost" icon="pencil" wire:click="openForm({{ $news->id }})" :aria-label="__('Edit')" />
                            <x-ui.btn size="xs" variant="ghost" icon="trash" wire:click="confirmDelete({{ $news->id }})" :aria-label="__('Delete')" />
                        </div>
                    </div>
                    <p class="line-clamp-2 text-sm text-ui-muted">{{ \App\Support\NewsHtml::plain($news->body) }}</p>
                    {{-- Oceny: kciuki i pasek proporcji --}}
                    <div class="mt-auto flex items-center gap-3 pt-1 text-xs font-semibold tabular-nums">
                        <span class="inline-flex items-center gap-1 text-green-700 dark:text-green-400"><x-ui.icon name="hand-thumb-up" variant="micro" />{{ $news->up_count }}</span>
                        <span class="inline-flex items-center gap-1 text-red-700 dark:text-red-400"><x-ui.icon name="hand-thumb-down" variant="micro" />{{ $news->down_count }}</span>
                        <span class="flex h-1.5 flex-1 overflow-hidden rounded-full bg-ui-line" aria-hidden="true">
                            @if ($votes > 0)
                                <i class="bg-green-500" style="width: {{ $news->up_count * 100 / $votes }}%"></i>
                                <i class="bg-red-500" style="width: {{ $news->down_count * 100 / $votes }}%"></i>
                            @endif
                        </span>
                        <span class="text-ui-muted">{{ $votes ? round($news->up_count * 100 / $votes) . '%' : __('No ratings') }}</span>
                    </div>
                </div>
            </article>
        @empty
            <x-ui.card class="lg:col-span-2 py-10 text-center">
                <x-ui.icon name="newspaper" class="mx-auto mb-2 size-8 text-ui-muted" />
                <x-ui.text>{{ $search !== '' || $statusFilter !== '' ? __('No news match the filters.') : __('No news yet.') }}</x-ui.text>
            </x-ui.card>
        @endforelse
    </div>
    {{ $this->items->links() }}

    <x-ui.modal name="news-form" class="w-full max-w-3xl">
        <form wire:submit="save" class="space-y-5">
            <x-ui.heading size="lg">{{ $editId ? __('Edit news') : __('New news') }}</x-ui.heading>
            <x-ui.input wire:model="title" :label="__('Title')" maxlength="150" required />

            {{-- Lead (09.12.2026): 1–2 zdania z licznikiem; pusty podpowiada się z pierwszego akapitu treści. --}}
            <div x-data="{ n: $wire.entangle('lead').live }">
                <div class="mb-1 flex items-end justify-between gap-2">
                    <span class="text-sm font-semibold">{{ __('Lead') }}</span>
                    <span class="text-xs tabular-nums" :class="(n || '').length > {{ NewsHtml::LEAD_MAX }} ? 'font-bold text-bad' : 'text-ui-muted'" x-text="`${(n || '').length} / {{ NewsHtml::LEAD_MAX }}`"></span>
                </div>
                <x-ui.textarea wire:model="lead" rows="2" maxlength="{{ NewsHtml::LEAD_MAX }}" :placeholder="__('1–2 sentences shown on the card, at the top of the article and when sharing. Leave it empty to take the first paragraph.')" />
                <button type="button" wire:click="suggestLead" class="mt-1 text-xs font-semibold text-club hover:underline">{{ __('Take it from the first paragraph') }}</button>
            </div>

            {{-- Okładka: przycinana do 1200×630 (artykuł, podgląd linku) z miniaturą na kartę --}}
            <div class="space-y-2">
                <span class="text-sm font-semibold">{{ __('Cover') }}</span>
                @php $coverPreview = $cover ? $cover->temporaryUrl() : NewsCover::url($coverPath); @endphp
                @if ($coverPreview)
                    <div class="relative overflow-hidden rounded-xl border border-ui-line">
                        <img src="{{ $coverPreview }}" alt="" class="aspect-[1200/630] w-full object-cover">
                        <button type="button" wire:click="removeCover" class="absolute right-2 top-2 rounded-full bg-black/60 px-2.5 py-1 text-xs font-semibold text-white hover:bg-black/80">{{ __('Remove') }}</button>
                    </div>
                @endif
                <label class="flex cursor-pointer items-center gap-2 rounded-xl border border-dashed border-ui-line px-3 py-2.5 text-sm text-ui-muted hover:border-club/50">
                    <x-ui.icon name="photo" class="size-5" />
                    <span>{{ $coverPreview ? __('Change the cover') : __('Add a cover') }}</span>
                    <span class="ml-auto text-xs">{{ __('crop to 1200 × 630, max 8 MB') }}</span>
                    <input type="file" wire:model="cover" accept="image/png,image/jpeg,image/webp" class="sr-only">
                </label>
                <div wire:loading wire:target="cover" class="text-xs text-ui-muted">{{ __('Uploading...') }}</div>
                <x-ui.error name="cover" />
            </div>

            <div>
                <x-news-editor :label="__('Content (continuation)')" />
                <x-ui.error name="body" class="mt-1" />
                <x-ui.error name="image" class="mt-1" />
            </div>
            <x-ui.switch wire:model="publish" :label="__('Publish on the home page')" />
            <div class="flex justify-end gap-2">
                <x-ui.modal.close>
                    <x-ui.btn variant="ghost">{{ __('Cancel') }}</x-ui.btn>
                </x-ui.modal.close>
                <x-ui.btn type="submit" variant="primary">{{ __('Save') }}</x-ui.btn>
            </div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="delete-news" class="w-full max-w-md">
        <div class="space-y-5">
            <x-ui.heading size="lg">{{ __('Delete this news?') }}</x-ui.heading>
            <x-ui.text>{{ __('Its ratings will be deleted too.') }}</x-ui.text>
            <div class="flex justify-end gap-2">
                <x-ui.modal.close>
                    <x-ui.btn variant="ghost">{{ __('Cancel') }}</x-ui.btn>
                </x-ui.modal.close>
                <x-ui.btn variant="danger" wire:click="delete">{{ __('Delete') }}</x-ui.btn>
            </div>
        </div>
    </x-ui.modal>
</div>
