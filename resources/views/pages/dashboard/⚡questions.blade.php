<?php

use App\Enums\Permission;
use App\Enums\SeasonStatus;
use App\Models\Matchday;
use App\Models\MatchdayQuestion;
use App\Models\QuestionTemplate;
use App\Models\Season;
use App\Support\Audit;
use App\Support\Questions;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Pytania kolejki (przebudowa 2.0): każdy typ rozgrywek ma osobny zestaw (zakładki); admin klika pytania z banku
 * (najwyżej 5 w zestawie, jedno pytanie z banku tylko w jednym zestawie kolejki), a po meczu
 * zaznacza prawidłową odpowiedź (tak / nie / unieważnione). Bank pytań: dopisywanie i wyłączanie szablonów.
 * Podgląd: season-list, zmiany: season-edit. Zmiana odpowiedzi po rozliczeniu wymaga przeliczenia kolejki w Wynikach.
 * Pytania można układać także w sezonie w przygotowaniu (szkic, zatwierdzony), zanim wystartuje,
 * a treść pytań z banku poprawiać (zmiana trafia też do pytań kolejek, na które nikt jeszcze nie odpowiedział):
 * ołówkiem przy pytaniu w zestawie, przy kafelku banku albo na liście „Popraw bank pytań”, zawsze w tym samym miejscu.
 * Bank jest pogrupowany w kategorie (Posiadanie piłki, Kartki …), a przycisk „Wylosuj” uzupełnia zestaw automatycznie:
 * z jednej kategorii najwyżej jedno pytanie (Questions::autoFill).
 * Każde pytanie z banku ma etap rozstrzygnięcia (przed meczem, w trakcie meczu, 1. połowa … koniec meczu, dogrywka, karne): w trakcie meczu lista
 * zestawu pokazuje tylko pytania, które da się już rozstrzygnąć, a resztę odsłania „Pokaż wszystkie”.
 * Lista „Popraw bank pytań” to edycja na żywo: wszystkie pytania jedno pod drugim, każda zmiana zapisuje się sama.
 */
new class extends Component {
    /** Sezon: trwający albo w przygotowaniu (pytania można ułożyć przed startem). */
    #[Url(as: 'sezon', except: 0)]
    public int $seasonNumber = 0;

    #[Url(as: 'kolejka', except: 0)]
    public int $number = 0;

    /** Zestaw pytań: typ rozgrywek (liga, puchar, puchary europejskie, Liga Legend). */
    #[Url(as: 'zestaw', except: 'league')]
    public string $set = 'league';

    /** Pytanie z banku w trakcie poprawiania i jego nowa treść. */
    public ?int $editingId = null;

    /** Gdzie trwa poprawka: 'set' (zestaw kolejki), 'bank' (kafelki banku) albo 'list' (lista „Popraw bank pytań”). */
    public string $editingWhere = 'list';

    public string $editText = '';

    public string $editCategory = '';

    public string $editStage = Questions::DEFAULT_STAGE;

    /** W trakcie meczu: pokaż także pytania, których etap rozstrzygnięcia jeszcze nie nadszedł. */
    public bool $showAll = false;

    /** Nowe pytanie do banku i jego kategoria. */
    public string $newText = '';

    public string $newCategory = '';

    public string $newStage = Questions::DEFAULT_STAGE;

    /** Automatyczny dobór pytań po dodaniu meczu do kolejki (Questions::suggestFill). */
    public bool $autoQuestions = true;

    public function mount(): void
    {
        $this->autoQuestions = Questions::autoEnabled();

        if (!$this->seasons->firstWhere('number', $this->seasonNumber)) {
            $this->seasonNumber = Season::current()?->number ?? $this->seasons->first()?->number ?? 0;
        }

        if (!in_array($this->set, Questions::sets(), true)) {
            $this->set = Questions::sets()[0];
        }

        $this->pickMatchday();
    }

    public function updatedSet(): void
    {
        if (!in_array($this->set, Questions::sets(), true)) {
            $this->set = Questions::sets()[0];
        }
        unset($this->questions, $this->visibleQuestions);
    }

    public function updatedSeasonNumber(): void
    {
        unset($this->season, $this->matchdays, $this->matchday, $this->allQuestions, $this->questions, $this->visibleQuestions);
        $this->number = 0;
        $this->pickMatchday();
    }

    /** Wybrana kolejka albo pierwsza otwarta do typowania, albo pierwsza w sezonie. */
    private function pickMatchday(): void
    {
        if (!$this->matchdays->firstWhere('number', $this->number)) {
            $this->number = $this->matchdays->first(fn ($m) => $m->isUpcoming())?->number
                ?? $this->matchdays->first()?->number ?? 0;
        }
    }

    public function render(): View
    {
        return $this->view()->title(__('Questions'));
    }

    /** Sezony do wyboru: trwający i w przygotowaniu. */
    #[Computed]
    public function seasons()
    {
        return Season::whereIn('status', [SeasonStatus::Active->value, SeasonStatus::Approved->value, SeasonStatus::Draft->value])
            ->orderBy('number')->get();
    }

    #[Computed]
    public function season(): ?Season
    {
        return $this->seasons->firstWhere('number', $this->seasonNumber);
    }

    #[Computed]
    public function matchdays()
    {
        return $this->season ? Matchday::where('season_id', $this->season->id)->orderBy('number')->get() : collect();
    }

    #[Computed]
    public function matchday(): ?Matchday
    {
        return $this->matchdays->firstWhere('number', $this->number);
    }

    /** Wszystkie pytania kolejki (wszystkie zestawy) z liczbą graczy, którzy odpowiedzieli. */
    #[Computed]
    public function allQuestions()
    {
        return $this->matchday ? Questions::for($this->matchday)->loadCount(['answers' => fn ($q) => $q->select(\Illuminate\Support\Facades\DB::raw('count(distinct user_id)'))]) : collect();
    }

    /** Pytania wybranego zestawu. */
    #[Computed]
    public function questions()
    {
        return $this->allQuestions->where('score_set', $this->set)->values();
    }

    /** Etap meczu na żywo, do którego pytania da się już rozstrzygnąć (null: mecz nie trwa, widać wszystkie). */
    #[Computed]
    public function stageNow(): ?string
    {
        return $this->matchday ? Questions::stageNow($this->matchday) : null;
    }

    /** Etap rozstrzygnięcia pytania kolejki (z banku; pytanie spoza banku: koniec meczu). */
    public function stageOf(MatchdayQuestion $question): string
    {
        return (string) ($this->templates->firstWhere('id', $question->question_template_id)?->settles_at ?? Questions::DEFAULT_STAGE);
    }

    /**
     * Pytania zestawu do pokazania: w trakcie meczu tylko te, których etap już nadszedł (chyba że „Pokaż wszystkie”).
     *
     * @return \Illuminate\Support\Collection<int, MatchdayQuestion>
     */
    #[Computed]
    public function visibleQuestions()
    {
        if ($this->showAll || $this->stageNow === null) {
            return $this->questions;
        }
        $now = Questions::stageIndex($this->stageNow);

        return $this->questions->filter(fn ($q) => Questions::stageIndex($this->stageOf($q)) <= $now)->values();
    }

    #[Computed]
    public function templates()
    {
        return QuestionTemplate::orderByDesc('is_active')->orderBy('times_used')->orderBy('id')->get();
    }

    /** Kategorie do podpowiedzi: używane w banku i domyślne, alfabetycznie. */
    #[Computed]
    public function categories(): array
    {
        return collect(QuestionTemplate::CATEGORIES)
            ->merge($this->templates->pluck('category')->filter())
            ->unique(fn ($c) => mb_strtolower($c))
            ->sort(fn ($a, $b) => strcoll($a, $b))
            ->values()->all();
    }

    /**
     * Aktywny bank pogrupowany w kategorie (alfabetycznie, „Bez kategorii” na końcu).
     *
     * @return \Illuminate\Support\Collection<string, \Illuminate\Support\Collection<int, QuestionTemplate>>
     */
    #[Computed]
    public function bankGroups()
    {
        return $this->templates->where('is_active', true)
            ->groupBy(fn ($t) => (string) $t->category)
            ->sortKeysUsing(fn ($a, $b) => $a === '' ? 1 : ($b === '' ? -1 : strcoll($a, $b)));
    }

    /**
     * Cały bank (także wyłączone pytania) w kategoriach, do edycji w rozwijanych grupach.
     *
     * @return \Illuminate\Support\Collection<string, \Illuminate\Support\Collection<int, QuestionTemplate>>
     */
    #[Computed]
    public function editorGroups()
    {
        return $this->templates->sortBy('id')
            ->groupBy(fn ($t) => (string) $t->category)
            ->sortKeysUsing(fn ($a, $b) => $a === '' ? 1 : ($b === '' ? -1 : strcoll($a, $b)));
    }

    /** Jeden etap rozstrzygnięcia dla wszystkich pytań kategorii naraz (z nagłówka grupy w edycji banku). */
    public function updateGroupStage(string $category, string $stage): void
    {
        $this->authorizeEdit();
        if (!in_array($stage, Questions::STAGES, true)) {
            return;
        }

        $count = QuestionTemplate::query()
            ->when($category === '', fn ($q) => $q->where(fn ($w) => $w->whereNull('category')->orWhere('category', '')), fn ($q) => $q->where('category', $category))
            ->update(['settles_at' => $stage]);

        unset($this->templates, $this->allQuestions, $this->questions, $this->visibleQuestions, $this->bankGroups, $this->editorGroups);
        $this->dispatch('ui-toast', variant: 'success', text: trans_choice(':count question changed|:count questions changed', $count, ['count' => $count]));
    }

    /** Automat: uzupełnia wybrany zestaw do 5 pytań, po jednym z kategorii. */
    public function autoFill(): void
    {
        $this->authorizeEdit();

        if (!$this->matchday) {
            return;
        }

        $added = Questions::autoFill($this->matchday, $this->set);
        $this->afterAutoFill($added, [$this->set]);
    }

    /** Automat dla wszystkich zestawów kolejki naraz. */
    public function autoFillAll(): void
    {
        $this->authorizeEdit();

        if (!$this->matchday) {
            return;
        }

        $added = 0;
        foreach (Questions::sets() as $set) {
            $added += Questions::autoFill($this->matchday, $set);
        }
        $this->afterAutoFill($added, Questions::sets());
    }

    public function updatedAutoQuestions(): void
    {
        $this->authorizeEdit();
        Questions::setAutoEnabled($this->autoQuestions);
        Audit::log('questions.auto', null, [], ['enabled' => $this->autoQuestions], __('Questions'));
        $this->dispatch('ui-toast', variant: 'success', text: $this->autoQuestions ? __('New matches get questions automatically.') : __('New matches get no questions automatically.'));
    }

    /** Ostatni wcześniejszy mecz tego samego typu (liga, Puchar Polski, sparing, puchary europejskie) z pytaniami. */
    #[Computed]
    public function copySource(): ?Matchday
    {
        return $this->matchday ? Questions::copySource($this->matchday) : null;
    }

    /** Kopiuje pytania wszystkich zestawów z ostatniego meczu tego samego typu (zestawy z odpowiedziami zostają). */
    public function copyPrevious(): void
    {
        $this->authorizeEdit();

        if (!$this->matchday || !($source = $this->copySource)) {
            return;
        }

        $result = Questions::copyFrom($this->matchday, $source);
        unset($this->allQuestions, $this->questions, $this->visibleQuestions, $this->templates, $this->bankGroups);

        $locked = implode(', ', array_map(fn ($s) => Questions::setLabel($s), $result['locked']));
        if ($result['copied'] === []) {
            $this->dispatch('ui-toast', variant: 'warning', text: $locked !== ''
                ? __('Nothing copied: players already answered in: :sets.', ['sets' => $locked])
                : __('Nothing to copy.'));

            return;
        }

        Audit::log('questions.set', null, [], ['matchday' => $this->matchday->number, 'sets' => $result['copied'], 'copied_from' => $source->id], __('Matchday :number', ['number' => $this->matchday->number]));
        $text = __('Questions copied from matchday :number (:fixture).', ['number' => $source->number, 'fixture' => $source->fixture]);
        if ($locked !== '') {
            $text .= ' '.__('Left unchanged (players already answered): :sets.', ['sets' => $locked]);
        }
        $this->dispatch('ui-toast', variant: 'success', text: $text);
    }

    /** @param list<string> $sets */
    private function afterAutoFill(int $added, array $sets): void
    {
        unset($this->allQuestions, $this->questions, $this->visibleQuestions, $this->templates, $this->bankGroups);

        if ($added === 0) {
            $this->dispatch('ui-toast', variant: 'warning', text: __('Nothing to add: the set is full or the bank has no questions from new categories.'));

            return;
        }

        Audit::log('questions.set', null, [], ['matchday' => $this->matchday->number, 'sets' => $sets, 'auto' => $added], __('Matchday :number', ['number' => $this->matchday->number]));
        $this->dispatch('ui-toast', variant: 'success', text: trans_choice('Added :count question|Added :count questions', $added, ['count' => $added]));
    }

    private function cleanCategory(string $category): ?string
    {
        $category = trim(preg_replace('/\s+/', ' ', $category) ?? '');
        if ($category === '') {
            return null;
        }

        // Ta sama kategoria inną wielkością liter: bierzemy istniejącą pisownię.
        return collect($this->categories)->first(fn ($c) => mb_strtolower($c) === mb_strtolower($category)) ?? mb_substr($category, 0, 40);
    }

    private function authorizeEdit(): void
    {
        abort_unless(auth()->user()?->can(Permission::SeasonEdit->value), 403);
    }

    /** Klik w pytanie z banku: dodaje je do zestawu albo zdejmuje (najwyżej 5, bez powtórek między zestawami). */
    public function toggleTemplate(int $templateId): void
    {
        $this->authorizeEdit();

        if (!$this->matchday) {
            return;
        }

        $ids = $this->questions->pluck('question_template_id')->filter()->map(fn ($id) => (int) $id)->values()->all();
        $removing = in_array($templateId, $ids, true);

        if (!$removing && $this->allQuestions->where('score_set', '!=', $this->set)->contains('question_template_id', $templateId)) {
            $this->dispatch('ui-toast', variant: 'warning', text: __('This question is already in another set of this matchday.'));

            return;
        }

        $ids = $removing ? array_values(array_diff($ids, [$templateId])) : [...$ids, $templateId];

        if (count($ids) > Questions::PER_SET) {
            $this->dispatch('ui-toast', variant: 'warning', text: __('A set has at most :count questions.', ['count' => Questions::PER_SET]));

            return;
        }

        Questions::setForMatchday($this->matchday, $this->set, $ids);
        Audit::log('questions.set', null, [], ['matchday' => $this->matchday->number, 'set' => $this->set, 'templates' => $ids], __('Matchday :number', ['number' => $this->matchday->number]));
        unset($this->allQuestions, $this->questions, $this->visibleQuestions, $this->templates, $this->bankGroups);
    }

    /** Prawidłowa odpowiedź po meczu: 'yes', 'no', 'void' albo '' (jeszcze nie wiadomo). */
    public function settle(int $questionId, string $value): void
    {
        $this->authorizeEdit();

        $question = MatchdayQuestion::where('matchday_id', $this->matchday?->id)->findOrFail($questionId);
        Questions::settle($question, $value);
        unset($this->allQuestions, $this->questions, $this->visibleQuestions);
    }

    public function addTemplate(): void
    {
        $this->authorizeEdit();

        $data = $this->validate([
            'newText' => ['required', 'string', 'min:8', 'max:160'],
            'newCategory' => ['nullable', 'string', 'max:40'],
            'newStage' => ['required', \Illuminate\Validation\Rule::in(Questions::STAGES)],
        ]);
        QuestionTemplate::create(['text' => trim($data['newText']), 'category' => $this->cleanCategory((string) $data['newCategory']), 'settles_at' => $data['newStage']]);
        // Kategoria i etap zostają w polach: kolejne pytanie zwykle jest z tej samej grupy.
        $this->newText = '';
        unset($this->templates, $this->categories, $this->bankGroups, $this->editorGroups);
    }

    public function editTemplate(int $templateId, string $where = 'list'): void
    {
        $this->authorizeEdit();

        $this->editingId = $templateId;
        $this->editingWhere = in_array($where, ['set', 'bank', 'list'], true) ? $where : 'list';
        $template = QuestionTemplate::findOrFail($templateId);
        $this->editText = (string) $template->text;
        $this->editCategory = (string) $template->category;
        $this->editStage = in_array($template->settles_at, Questions::STAGES, true) ? $template->settles_at : Questions::DEFAULT_STAGE;
        $this->resetValidation();
    }

    public function cancelEdit(): void
    {
        $this->editingId = null;
        $this->editText = '';
        $this->editCategory = '';
        $this->editStage = Questions::DEFAULT_STAGE;
    }

    /** Nowa treść pytania z banku; trafia też do pytań kolejek bez odpowiedzi graczy i bez rozstrzygnięcia. */
    public function saveTemplate(): void
    {
        $this->authorizeEdit();

        $data = $this->validate([
            'editText' => ['required', 'string', 'min:8', 'max:160'],
            'editCategory' => ['nullable', 'string', 'max:40'],
            'editStage' => ['required', \Illuminate\Validation\Rule::in(Questions::STAGES)],
        ]);
        $template = QuestionTemplate::findOrFail($this->editingId);
        $template->update(['category' => $this->cleanCategory((string) $data['editCategory']), 'settles_at' => $data['editStage']]);
        $this->changeText($template, trim($data['editText']));

        $this->cancelEdit();
        unset($this->templates, $this->allQuestions, $this->questions, $this->visibleQuestions, $this->categories, $this->bankGroups, $this->editorGroups);
    }

    /** Nowa treść pytania z banku, także w pytaniach kolejek bez odpowiedzi graczy i bez rozstrzygnięcia. */
    private function changeText(QuestionTemplate $template, string $text): void
    {
        $old = $template->text;
        if ($old === $text) {
            return;
        }
        $template->update(['text' => $text]);

        MatchdayQuestion::where('question_template_id', $template->id)
            ->whereNull('correct')->where('voided', false)
            ->whereDoesntHave('answers')
            ->update(['text' => $text]);

        Audit::log('questions.template_edited', null, ['text' => $old], ['text' => $text], $text);
    }

    /**
     * Edycja na żywo w liście banku: jedno pole pytania zapisuje się samo po zmianie
     * ('text', 'category' albo 'stage'). Zwraca false, gdy wartość jest nieprawidłowa (pole wraca do zapisanej).
     */
    public function updateTemplate(int $templateId, string $field, string $value): bool
    {
        $this->authorizeEdit();

        $template = QuestionTemplate::findOrFail($templateId);
        $value = trim($value);

        if ($field === 'text') {
            $length = mb_strlen($value);
            if ($length < 8 || $length > 160) {
                $this->dispatch('ui-toast', variant: 'warning', text: __('A question needs 8 to 160 characters.'));
                unset($this->templates);

                return false;
            }
            $this->changeText($template, $value);
        } elseif ($field === 'category') {
            $template->update(['category' => $this->cleanCategory(mb_substr($value, 0, 40))]);
            $this->dispatch('ui-toast', variant: 'success', text: __('Moved to: :category', ['category' => $template->category ?? __('No category')]));
        } elseif ($field === 'stage' && in_array($value, Questions::STAGES, true)) {
            $template->update(['settles_at' => $value]);
        } else {
            return false;
        }

        unset($this->templates, $this->allQuestions, $this->questions, $this->visibleQuestions, $this->categories, $this->bankGroups, $this->editorGroups);

        return true;
    }

    public function toggleActive(int $templateId): void
    {
        $this->authorizeEdit();

        $template = QuestionTemplate::findOrFail($templateId);
        $template->update(['is_active' => !$template->is_active]);
        unset($this->templates, $this->bankGroups, $this->editorGroups);
    }
}; ?>

<div class="mx-auto flex w-full max-w-5xl flex-col gap-6">
    @php($accuracy = \App\Support\Questions::templateAccuracy())
    @php($heroSets = \App\Support\Questions::sets())
    @php($heroMax = count($heroSets) * \App\Support\Questions::PER_SET)
    @php($heroFull = collect($heroSets)->filter(fn ($s) => $this->allQuestions->where('score_set', $s)->count() >= \App\Support\Questions::PER_SET)->count())
    @php($heroSettled = $this->allQuestions->filter(fn ($q) => $q->voided || $q->correct !== null)->count())
    <x-admin-hero :title="__('Questions')" icon="question-mark-circle"
        :subtitle="__('Every competition has its own set of up to :count yes/no questions. A bank question can be used in only one set of a matchday. After the match, mark the right answer.', ['count' => \App\Support\Questions::PER_SET])"
        :eyebrow="$this->matchday ? __('Matchday :number', ['number' => $this->matchday->number]).' · '.$this->matchday->fixture : null">
        @if ($this->matchday)
            <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                <x-admin-hero-stat :value="$this->allQuestions->count().'/'.$heroMax" :label="__('Questions')" :percent="$heroMax ? round($this->allQuestions->count() / $heroMax * 100) : 0" />
                <x-admin-hero-stat :value="$heroFull.'/'.count($heroSets)" :label="__('Full sets')" :tone="$heroFull === count($heroSets) ? 'good' : 'warn'" />
                <x-admin-hero-stat :value="$heroSettled.'/'.$this->allQuestions->count()" :label="__('Settled questions')" :tone="$this->allQuestions->isNotEmpty() && $heroSettled === $this->allQuestions->count() ? 'good' : null" />
                <x-admin-hero-stat :value="$this->stageNow ? \App\Support\Questions::stageLabel($this->stageNow) : '–'" :label="__('Match stage')" />
            </div>
        @endif
    </x-admin-hero>

    {{-- Sezon trwający albo w przygotowaniu: pytania można ułożyć przed startem sezonu --}}
    @if ($this->seasons->count() > 1)
        <div class="flex flex-wrap gap-2">
            @foreach ($this->seasons as $seasonOption)
                <button type="button" wire:click="$set('seasonNumber', {{ $seasonOption->number }})" wire:key="qs-{{ $seasonOption->id }}"
                    class="{{ $seasonOption->number === $seasonNumber ? 'bg-club text-club-ink' : 'bg-ui-raised' }} rounded-xl px-3 py-2 text-sm font-semibold">
                    {{ $seasonOption->title }}
                    @if ($seasonOption->status !== \App\Enums\SeasonStatus::Active)
                        <span class="ms-1 text-xs font-normal opacity-80">· {{ __('in preparation') }}</span>
                    @endif
                </button>
            @endforeach
        </div>
    @endif

    @if ($this->matchdays->isEmpty())
        <x-ui.callout icon="information-circle">{{ __('No matchdays yet.') }}</x-ui.callout>
    @else
        <div class="flex gap-2 overflow-x-auto pb-1">
            @foreach ($this->matchdays as $option)
                <button type="button" wire:click="$set('number', {{ $option->number }})" wire:key="qmd-{{ $option->id }}"
                    class="{{ $option->number === $number ? 'bg-club text-club-ink' : 'bg-ui-raised' }} shrink-0 rounded-xl px-3 py-2 text-sm font-semibold">
                    {{ __('Matchday :number', ['number' => $option->number]) }}
                    @if ($option->isUpcoming())<span class="ms-1 inline-block size-2 rounded-full bg-green-500"></span>@endif
                </button>
            @endforeach
        </div>

        @can(\App\Enums\Permission::SeasonEdit->value)
            @php($canEdit = true)
        @else
            @php($canEdit = false)
        @endcan

        {{-- Zestawy pytań: jeden na każdy typ rozgrywek, w zakładce stan zestawu --}}
        <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
            @foreach (\App\Support\Questions::sets() as $setOption)
                @php($setCount = $this->allQuestions->where('score_set', $setOption)->count())
                <button type="button" wire:click="$set('set', '{{ $setOption }}')" wire:key="qset-{{ $setOption }}"
                    class="{{ $setOption === $set ? 'bg-club text-club-ink shadow-sm' : 'bg-ui-raised hover:bg-ui-raised/70' }} flex items-center justify-between gap-2 rounded-xl px-3 py-2 text-start text-sm font-semibold">
                    <span class="truncate">{{ \App\Support\Questions::setLabel($setOption) }}</span>
                    <span class="{{ $setCount === \App\Support\Questions::PER_SET ? '' : 'opacity-70' }} shrink-0 text-xs tabular-nums">{{ $setCount }}/{{ \App\Support\Questions::PER_SET }}</span>
                </button>
            @endforeach
        </div>

        {{-- Podpowiedzi kategorii dla pól „Kategoria” (nowe pytanie i poprawka) --}}
        <datalist id="question-categories">
            @foreach ($this->categories as $categoryOption)
                <option value="{{ $categoryOption }}"></option>
            @endforeach
        </datalist>

        <x-ui.card class="space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <x-ui.heading>{{ __('Matchday :number', ['number' => $number]) }} · {{ \App\Support\Questions::setLabel($set) }} ({{ $this->questions->count() }}/{{ \App\Support\Questions::PER_SET }})</x-ui.heading>
                @if ($canEdit)
                    {{-- Automat: po jednym pytaniu z kategorii, najpierw najrzadziej używane --}}
                    <div class="flex flex-wrap gap-2">
                        <x-ui.btn size="sm" variant="primary" icon="sparkles" wire:click="autoFill" :disabled="$this->questions->count() >= \App\Support\Questions::PER_SET">{{ __('Draw the rest') }}</x-ui.btn>
                        <x-ui.btn size="sm" icon="squares-2x2" wire:click="autoFillAll">{{ __('Fill all sets') }}</x-ui.btn>
                        {{-- Kopia z ostatniego meczu tego samego typu (28.12.2026): wszystkie zestawy naraz --}}
                        @if ($copyFrom = $this->copySource)
                            @php($copyLabel = __('Matchday :number', ['number' => $copyFrom->number]).($copyFrom->season_id !== $this->matchday->season_id ? ' ('.$copyFrom->season?->title.')' : '').' · '.$copyFrom->fixture)
                            <x-ui.btn size="sm" icon="clipboard-document-list" wire:click="copyPrevious"
                                wire:confirm="{{ __('Copy the questions of all sets from :match? The current questions of this matchday will be replaced (sets with players\' answers stay unchanged).', ['match' => $copyLabel]) }}"
                                title="{{ $copyLabel }}">{{ __('Copy from the last similar match') }}</x-ui.btn>
                        @endif
                    </div>
                @endif
            </div>
            {{-- W trakcie meczu: tylko pytania, które da się już rozstrzygnąć; reszta pod „Pokaż wszystkie” --}}
            @php($hidden = $this->questions->count() - $this->visibleQuestions->count())
            @if ($this->stageNow !== null)
                <div class="flex flex-wrap items-center gap-2 rounded-xl bg-ui-raised px-3 py-2 text-sm">
                    <x-ui.icon name="clock" variant="micro" class="text-ui-muted" />
                    <span class="min-w-0 flex-1">{{ __('Match stage: :stage', ['stage' => \App\Support\Questions::stageLabel($this->stageNow)]) }}@if ($hidden > 0) · {{ trans_choice(':count question settles later|:count questions settle later', $hidden, ['count' => $hidden]) }}@endif</span>
                    @if ($hidden > 0 || $showAll)
                        <x-ui.btn size="sm" wire:click="$toggle('showAll')">{{ $showAll ? __('Only the ones to settle now') : __('Show all') }}</x-ui.btn>
                    @endif
                </div>
            @endif
            @forelse ($this->visibleQuestions as $question)
                @php($state = $question->voided ? 'void' : ($question->correct === null ? '' : ($question->correct ? 'yes' : 'no')))
                @php($template = $this->templates->firstWhere('id', $question->question_template_id))
                @if ($editingId !== null && $editingWhere === 'set' && $editingId === $question->question_template_id)
                    {{-- Poprawka zajmuje cały wiersz: pełna treść, kategoria i etap, bez przycisków odpowiedzi obok --}}
                    <div class="flex gap-2" wire:key="mq-{{ $question->id }}">
                        <span class="w-6 shrink-0 pt-3 font-bold text-zinc-400">{{ $question->position }}.</span>
                        <div class="min-w-0 flex-1">@include('partials.question-edit-form')</div>
                    </div>
                @else
                    <div class="flex flex-col gap-2 rounded-xl border border-ui-line p-3 sm:flex-row sm:items-center" wire:key="mq-{{ $question->id }}">
                        <div class="flex min-w-0 flex-1 items-start gap-2">
                            <span class="w-6 shrink-0 font-bold text-zinc-400">{{ $question->position }}.</span>
                            <div class="min-w-0 flex-1">
                                <p class="font-medium">{{ $question->text }}</p>
                                <div class="mt-1 flex flex-wrap items-center gap-1.5 text-[11px] font-semibold text-ui-muted">
                                    <span class="inline-flex items-center gap-1 rounded-full bg-club/10 px-2 py-0.5 text-club"><x-ui.icon name="clock" variant="micro" class="size-3" />{{ \App\Support\Questions::stageLabel($this->stageOf($question)) }}</span>
                                    @if ($template?->category)
                                        <span class="rounded-full bg-ui-raised px-2 py-0.5">{{ $template->category }}</span>
                                    @endif
                                    <span class="font-normal">{{ trans_choice(':count answer|:count answers', $question->answers_count, ['count' => $question->answers_count]) }}</span>
                                    @if (($hist = $accuracy[$question->question_template_id] ?? null) && $hist['right'] !== null)
                                        <span class="rounded-full bg-ui-raised px-2 py-0.5" title="{{ __(':percent% right answers in :used earlier questions (:answers answers)', ['percent' => $hist['right'], 'used' => $hist['used'], 'answers' => $hist['answers']]) }}">{{ __('earlier: :percent% right', ['percent' => $hist['right']]) }}</span>
                                    @endif
                                </div>
                            </div>
                            @if ($canEdit && $question->question_template_id)
                                <button type="button" wire:click="editTemplate({{ $question->question_template_id }}, 'set')" title="{{ __('Edit the question') }}" aria-label="{{ __('Edit the question') }}"
                                    class="grid size-9 shrink-0 place-items-center rounded-lg text-ui-muted transition hover:bg-ui-raised hover:text-ui-ink"><x-ui.icon name="pencil-square" variant="micro" /></button>
                            @endif
                        </div>
                        <div class="grid grid-cols-2 gap-1 sm:flex">
                            @foreach (['yes' => __('Yes'), 'no' => __('No'), 'void' => __('Voided'), '' => __('Not yet')] as $value => $label)
                                <button type="button" wire:click="settle({{ $question->id }}, '{{ $value }}')" @disabled(!$canEdit)
                                    class="{{ $state === $value ? 'bg-club text-club-ink' : 'bg-ui-raised' }} min-h-10 rounded-lg px-1 py-1 text-xs font-bold leading-tight sm:min-h-9 sm:px-2.5">{{ $label }}</button>
                            @endforeach
                        </div>
                    </div>
                @endif
            @empty
                @if ($hidden > 0)
                    <x-ui.text>{{ __('No question can be settled yet at this stage of the match.') }}</x-ui.text>
                @else
                    <x-ui.text>{{ __('No questions in this set. Click questions from the bank below.') }}</x-ui.text>
                @endif
            @endforelse
            @if ($canEdit)
                {{-- Dobór pytań dla nowego meczu w kolejce (28.12.2026) --}}
                <x-ui.switch wire:model.live="autoQuestions" class="rounded-xl bg-ui-raised px-3 py-2"
                    :label="__('Pick questions for a new match automatically')"
                    :description="__('The questions used most often in matches of the same type (Legends League: the hardest ones). Too little history leaves empty places.')" />
            @endif
            @if ($this->matchday?->status === \App\Enums\MatchdayStatus::Played)
                <x-ui.callout icon="arrow-path" variant="warning">{{ __('The matchday is already settled: after changing answers recalculate it in Results.') }}</x-ui.callout>
            @endif
        </x-ui.card>

        {{-- Bank (24.12.2026): szukajka i kategorie zwijane na telefonie (88 pytań to było ~8 ekranów przewijania).
             Stan szukania i otwarcia trzyma Alpine, więc klik w pytanie (przerysowanie Livewire) go nie gubi. --}}
        <x-ui.card>
          <div class="space-y-3" x-data="{ q: '', all: window.matchMedia('(min-width: 768px)').matches, hit(t) { const n = this.q.trim().toLowerCase(); return ! n || t.includes(n) } }">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <x-ui.heading>{{ __('Question bank') }}</x-ui.heading>
                <label class="relative block w-full sm:w-64">
                    <span class="sr-only">{{ __('Search questions') }}</span>
                    <x-ui.icon name="magnifying-glass" variant="mini" class="pointer-events-none absolute start-2.5 top-1/2 size-4 -translate-y-1/2 text-ui-muted" />
                    <input type="search" x-model="q" placeholder="{{ __('Search questions') }}" autocomplete="off"
                        class="w-full rounded-xl border border-ui-line bg-ui-surface py-2 ps-8 pe-3 text-sm focus:border-club focus:outline-none">
                </label>
            </div>
            @php($chosen = $this->questions->pluck('question_template_id')->all())
            @php($elsewhere = $this->allQuestions->where('score_set', '!=', $set)->pluck('score_set', 'question_template_id'))
            {{-- Kategorie zajęte w tym zestawie: w ich grupie kolejne pytanie da się dodać, ale grupa jest przygaszona --}}
            @php($setCategories = $this->templates->whereIn('id', $chosen)->pluck('category')->filter()->map(fn ($c) => mb_strtolower($c))->all())
            <div class="grid gap-3 md:grid-cols-2">
                @foreach ($this->bankGroups as $categoryName => $group)
                    @php($covered = $categoryName !== '' && in_array(mb_strtolower($categoryName), $setCategories, true))
                    @php($groupTexts = $group->map(fn ($t) => mb_strtolower($t->text.' '.$categoryName))->values()->all())
                    <section class="{{ $covered ? 'opacity-70' : '' }} rounded-xl border border-ui-line p-3 transition" wire:key="qcat-{{ md5($categoryName) }}"
                        x-data="{ open: all }" x-show="@js($groupTexts).some((t) => hit(t))">
                        <button type="button" class="flex w-full items-center justify-between gap-2 text-start" x-on:click="open = ! open" x-bind:aria-expanded="open || q !== ''">
                            <span class="text-xs font-bold uppercase tracking-wide text-ui-muted">{{ $categoryName !== '' ? $categoryName : __('No category') }}</span>
                            <span class="flex items-center gap-2 text-[11px] text-ui-muted">
                                @if ($covered)
                                    <span class="rounded-full bg-club/15 px-2 py-0.5 font-semibold text-club">{{ __('In this set') }}</span>
                                @endif
                                <span class="tabular-nums">{{ $group->count() }}</span>
                                <x-ui.icon name="chevron-down" variant="micro" class="size-4 transition" x-bind:class="(open || q !== '') && 'rotate-180'" />
                            </span>
                        </button>
                        <div class="mt-2 flex flex-wrap gap-2" x-show="open || q !== ''">
                            @foreach ($group as $template)
                            @php($otherSet = $elsewhere->get($template->id))
                            @php($picked = in_array($template->id, $chosen))
                            @if ($editingId === $template->id && $editingWhere === 'bank')
                                <div class="basis-full" wire:key="qt-edit-{{ $template->id }}">@include('partials.question-edit-form')</div>
                            @else
                                {{-- Kafelek: klik dodaje do zestawu albo zdejmuje, ołówek obok poprawia treść w miejscu --}}
                                <span class="group inline-flex" wire:key="qt-{{ $template->id }}" x-show="hit(@js(mb_strtolower($template->text.' '.$categoryName)))">
                                    <button type="button" wire:click="toggleTemplate({{ $template->id }})" @disabled(!$canEdit || $otherSet)
                                        class="{{ $picked ? 'border-lech-700 bg-club text-club-ink' : ($otherSet ? 'cursor-not-allowed border-dashed border-ui-line opacity-50' : 'border-zinc-300 hover:border-lech-500 dark:border-zinc-600') }} {{ $canEdit ? 'rounded-s-xl border-e-0' : 'rounded-xl' }} border py-2 ps-3 pe-2 text-start text-sm transition">
                                        {{ $template->text }}
                                        @if ($template->settles_at !== \App\Support\Questions::DEFAULT_STAGE)
                                            <span class="ms-1 text-xs opacity-70">· {{ \App\Support\Questions::stageLabel($template->settles_at) }}</span>
                                        @endif
                                        @if ($otherSet)
                                            <span class="ms-1 text-xs">· {{ \App\Support\Questions::setLabel($otherSet) }}</span>
                                        @else
                                            <span class="ms-1 text-xs opacity-60">×{{ $template->times_used }}</span>
                                        @endif
                                        @if (($hist = $accuracy[$template->id] ?? null) && $hist['right'] !== null)
                                            <span class="ms-1 text-xs font-semibold {{ $picked ? '' : ($hist['right'] >= 70 ? 'text-good' : ($hist['right'] <= 35 ? 'text-bad' : 'text-ui-muted')) }}"
                                                title="{{ __(':percent% right answers in :used earlier questions (:answers answers)', ['percent' => $hist['right'], 'used' => $hist['used'], 'answers' => $hist['answers']]) }}">· {{ $hist['right'] }}% ✓</span>
                                        @endif
                                    </button>
                                    @if ($canEdit)
                                        <button type="button" wire:click="editTemplate({{ $template->id }}, 'bank')" title="{{ __('Edit the question') }}" aria-label="{{ __('Edit the question') }}"
                                            class="{{ $picked ? 'border-lech-700 bg-club text-club-ink' : ($otherSet ? 'border-dashed border-ui-line' : 'border-zinc-300 dark:border-zinc-600') }} grid place-items-center rounded-e-xl border border-s-0 px-2 opacity-60 transition hover:opacity-100">
                                            <x-ui.icon name="pencil-square" variant="micro" />
                                        </button>
                                    @endif
                                </span>
                            @endif
                            @endforeach
                        </div>
                    </section>
                @endforeach
                <p x-show="q !== '' && ! @js($this->bankGroups->flatMap(fn ($g, $c) => $g->map(fn ($t) => mb_strtolower($t->text.' '.$c)))->values()->all()).some((t) => hit(t))" x-cloak class="text-sm text-ui-muted md:col-span-2">{{ __('No question matches the search.') }}</p>
            </div>

            @if ($canEdit)
                <form wire:submit="addTemplate" class="flex flex-wrap gap-2">
                    <x-ui.input wire:model="newText" :placeholder="__('New yes/no question, e.g. Will Lech score first?')" class="min-w-60 flex-1" />
                    <x-ui.input wire:model="newCategory" list="question-categories" :placeholder="__('Category')" class="w-44 max-sm:w-full" />
                    <x-ui.select wire:model="newStage" class="w-48 max-sm:flex-1" :aria-label="__('Settled at')">
                        @foreach (\App\Support\Questions::STAGES as $stageOption)
                            <x-ui.select.option value="{{ $stageOption }}">{{ __('Settled at') }}: {{ \App\Support\Questions::stageLabel($stageOption) }}</x-ui.select.option>
                        @endforeach
                    </x-ui.select>
                    <x-ui.btn type="submit" variant="primary">{{ __('Add') }}</x-ui.btn>
                </form>

                {{--
                    Edycja banku: kategorie jako rozwijane grupy (stan otwarcia trzyma Alpine, więc nie zamyka się po zapisie),
                    w grupie zwarte wiersze: treść, kategoria i etap w selectach, włącznik. Każda zmiana zapisuje się od razu.
                    W nagłówku grupy jeden etap dla całej kategorii; wyszukiwarka otwiera grupy z pasującymi pytaniami.
                --}}
                <div x-data="{ editor: false, q: '' }" class="rounded-2xl border border-ui-line">
                    <button type="button" x-on:click="editor = !editor" :aria-expanded="editor"
                        class="flex w-full items-center justify-between gap-3 px-4 py-3 text-start">
                        <span class="flex items-center gap-2 font-semibold">
                            <x-ui.icon name="pencil-square" variant="mini" class="size-5 text-club" />{{ __('Edit the question bank') }}
                            <span class="rounded-full bg-ui-raised px-2 py-0.5 text-xs tabular-nums text-ui-muted">{{ $this->templates->count() }}</span>
                        </span>
                        <x-ui.icon name="chevron-down" variant="mini" class="size-5 text-ui-muted transition-transform" ::class="editor && 'rotate-180'" />
                    </button>

                    <div x-show="editor" x-cloak class="space-y-3 border-t border-ui-line p-3 sm:p-4">
                        <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                            <input type="search" x-model.debounce.150ms="q" placeholder="{{ __('Find a question...') }}" aria-label="{{ __('Find a question...') }}"
                                class="min-h-10 w-full rounded-xl border border-ui-line bg-ui-surface px-3 text-sm focus:border-club focus:outline-none sm:max-w-xs">
                            <x-ui.text class="text-xs">{{ __('Changes save on their own. A changed question also changes in matchdays where nobody has answered it yet.') }}</x-ui.text>
                        </div>

                        @foreach ($this->editorGroups as $groupName => $group)
                            <section wire:key="qeg-{{ md5($groupName) }}" x-data="{ open: false }"
                                x-show="!q || $el.querySelector('[data-text*=' + JSON.stringify(q.toLowerCase()) + ']')"
                                class="overflow-hidden rounded-xl border border-ui-line">
                                <div class="flex flex-wrap items-center gap-2 bg-ui-raised/60 px-3 py-2">
                                    <button type="button" x-on:click="open = !open" :aria-expanded="open || !!q" class="flex min-h-10 min-w-0 flex-1 items-center gap-2 text-start">
                                        <x-ui.icon name="chevron-right" variant="micro" class="size-4 shrink-0 text-ui-muted transition-transform" ::class="(open || q) && 'rotate-90'" />
                                        <span class="truncate text-sm font-bold">{{ $groupName !== '' ? $groupName : __('No category') }}</span>
                                        <span class="shrink-0 text-xs tabular-nums text-ui-muted">{{ $group->where('is_active', true)->count() }}/{{ $group->count() }}</span>
                                    </button>
                                    <select aria-label="{{ __('Settled at for the whole category') }}" title="{{ __('Settled at for the whole category') }}"
                                        x-on:change="if ($el.value) { $wire.updateGroupStage(@js($groupName), $el.value); $el.value = '' }"
                                        class="min-h-9 w-full rounded-lg border border-ui-line bg-ui-surface px-2 text-xs sm:w-auto">
                                        <option value="">{{ __('Whole category: settled at...') }}</option>
                                        @foreach (\App\Support\Questions::STAGES as $stageOption)
                                            <option value="{{ $stageOption }}">{{ \App\Support\Questions::stageLabel($stageOption) }}</option>
                                        @endforeach
                                    </select>
                                </div>

                                <ul x-show="open || q" x-cloak class="divide-y divide-ui-line">
                                    @foreach ($group as $template)
                                        <li wire:key="qta-{{ $template->id }}" data-text="{{ mb_strtolower($template->text) }}"
                                            x-show="!q || $el.dataset.text.includes(q.toLowerCase())"
                                            x-data="{ saved: false, timer: null, save(field, el) {
                                                $wire.updateTemplate({{ $template->id }}, field, el.value).then((ok) => {
                                                    if (!ok) return;
                                                    this.saved = true; clearTimeout(this.timer); this.timer = setTimeout(() => this.saved = false, 1800);
                                                });
                                            } }"
                                            class="{{ $template->is_active ? '' : 'bg-ui-raised/40' }} grid grid-cols-2 items-center gap-2 px-3 py-2.5 lg:grid-cols-[minmax(0,1fr)_10rem_11rem_auto]">
                                            <textarea rows="1" maxlength="160" aria-label="{{ __('Question') }}"
                                                x-init="$el.style.height = $el.scrollHeight + 'px'" x-on:input="$el.style.height = 'auto'; $el.style.height = $el.scrollHeight + 'px'"
                                                x-on:change="save('text', $el)" x-on:keydown.enter.prevent="$el.blur()"
                                                class="{{ $template->is_active ? '' : 'text-ui-muted line-through' }} col-span-2 w-full resize-none overflow-hidden rounded-lg border border-transparent bg-transparent px-2 py-1.5 text-sm leading-snug hover:border-ui-line focus:border-club focus:outline-none lg:col-span-1">{{ $template->text }}</textarea>
                                            <select aria-label="{{ __('Category') }}" x-on:change="save('category', $el)"
                                                class="min-h-10 min-w-0 rounded-lg border border-ui-line bg-ui-surface px-2 text-sm focus:border-club focus:outline-none">
                                                <option value="" @selected(blank($template->category))>{{ __('No category') }}</option>
                                                @foreach ($this->categories as $categoryOption)
                                                    <option value="{{ $categoryOption }}" @selected(mb_strtolower((string) $template->category) === mb_strtolower($categoryOption))>{{ $categoryOption }}</option>
                                                @endforeach
                                            </select>
                                            <select aria-label="{{ __('Settled at') }}" x-on:change="save('stage', $el)"
                                                class="min-h-10 min-w-0 rounded-lg border border-ui-line bg-ui-surface px-2 text-sm focus:border-club focus:outline-none">
                                                @foreach (\App\Support\Questions::STAGES as $stageOption)
                                                    <option value="{{ $stageOption }}" @selected($template->settles_at === $stageOption)>{{ \App\Support\Questions::stageLabel($stageOption) }}</option>
                                                @endforeach
                                            </select>
                                            <div class="col-span-2 flex items-center justify-end gap-3 lg:col-span-1">
                                                <span x-show="saved" x-cloak x-transition.opacity class="inline-flex items-center gap-1 text-xs font-semibold text-good">
                                                    <x-ui.icon name="check" variant="micro" />{{ __('Saved') }}
                                                </span>
                                                <button type="button" role="switch" aria-checked="{{ $template->is_active ? 'true' : 'false' }}"
                                                    wire:click="toggleActive({{ $template->id }})" title="{{ __('Active in the bank') }}" aria-label="{{ __('Active in the bank') }}"
                                                    class="{{ $template->is_active ? 'bg-good' : 'bg-ui-line' }} relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition">
                                                    <span class="{{ $template->is_active ? 'translate-x-6' : 'translate-x-1' }} inline-block size-4 rounded-full bg-white shadow transition"></span>
                                                </button>
                                            </div>
                                        </li>
                                    @endforeach
                                </ul>
                            </section>
                        @endforeach
                    </div>
                </div>
            @endif
          </div>
        </x-ui.card>
    @endif
</div>
