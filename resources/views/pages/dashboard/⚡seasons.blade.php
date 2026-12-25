<?php

use App\Enums\Permission;
use App\Actions\Seasons\FinishSeason;
use App\Actions\Seasons\ApproveSeason;
use App\Actions\Seasons\RevertApproval;
use App\Enums\MatchdayStatus;
use App\Enums\SeasonStatus;
use App\Models\Matchday;
use App\Models\Season;
use App\Support\Audit;
use App\Support\Roman;
use Illuminate\Contracts\View\View;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

new class extends Component {
    use WithPagination, WithFileUploads;

    // --- lista: wyszukiwanie, filtr, sortowanie (zapamiętane w adresie) ---
    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: 'number')]
    public string $sortBy = 'number';

    #[Url(except: 'desc')]
    public string $sortDirection = 'desc';

    // --- formularz sezonu ---
    public ?int $seasonId = null;
    public string $number = '';
    public string $slogan = '';
    public string $rotatedBots = '3'; // ile botów z każdej ligi ostatniego poziomu rotuje z kolejką oczekujących
    public string $sponsorName = '';
    public string $sponsorLabel = ''; // napis przy logo, puste = „powered by”
    public string $sponsorUrl = '';
    public $logo = null; // nowo wgrany plik (tymczasowy)
    public ?string $currentLogoPath = null; // logo zapisane w bazie
    public bool $removeLogo = false;
    public $banner = null; // nowo wgrany baner sponsora (tymczasowy)
    public ?string $currentBannerPath = null; // baner zapisany w bazie
    public bool $removeBanner = false;

    // --- usuwanie ---
    public ?int $deleteId = null;
    public string $deleteTitle = '';

    // Potwierdzenie aktywacji / zakończenia sezonu (okno panelu zamiast okna przeglądarki)
    public ?int $statusId = null;
    public string $statusAction = ''; // 'approve', 'unapprove', 'activate' albo 'finish'
    public string $statusTitle = '';
    public string $statusMessage = '';

    public function render(): View
    {
        return $this->view()->title(__('Season setup'));
    }

    /* ==================================================================
     | DANE DO WIDOKU
     * ================================================================*/

    #[Computed]
    public function stats(): array
    {
        $counts = Season::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'all' => (int) $counts->sum(),
            'finished' => (int) ($counts[SeasonStatus::Finished->value] ?? 0),
        ];
    }

    #[Computed]
    public function activeSeason(): ?Season
    {
        return Season::current();
    }

    #[Computed]
    public function seasons()
    {
        $statuses = array_column(SeasonStatus::cases(), 'value');

        return Season::query()
            ->when(in_array($this->status, $statuses, true), fn($q) => $q->where('status', $this->status))
            ->when($this->search !== '', function ($q) {
                $term = '%' . $this->search . '%';

                $q->where(fn($q) => $q->where('slogan', 'like', $term)->orWhere('sponsor_name', 'like', $term)->orWhere('number', 'like', $term));
            })
            // Liczniki do kart (2.12.2026): zespoły na liście, rozgrywki i rozegrane kolejki.
            ->withCount(['teams', 'competitions', 'matchdays as played_count' => fn ($q) => $q->where('status', MatchdayStatus::Played->value)])
            ->orderBy($this->safeSortBy(), $this->safeDirection())
            ->paginate(10, pageName: 'seasonsPage');
    }

    /**
     * Ostrzeżenie w formularzu: pauzujących botów jest za mało, żeby z każdej ligi ostatniego poziomu spadło tyle samo.
     *
     * @return array{waiting: int, needed: int, leagues: int}|null
     */
    #[Computed]
    public function rotationShortage(): ?array
    {
        $perLeague = filter_var($this->rotatedBots, FILTER_VALIDATE_INT);

        return is_int($perLeague) && $perLeague > 0 ? \App\Actions\Seasons\BuildListFromPrevious::rotationShortage($perLeague) : null;
    }

    /** Podgląd zapisu rzymskiego obok pola numeru (null, gdy numer niepoprawny). */
    #[Computed]
    public function romanPreview(): ?string
    {
        $n = trim($this->number);

        if (!ctype_digit($n)) {
            return null;
        }

        $n = (int) $n;

        return $n >= Roman::MIN && $n <= Roman::MAX ? Roman::toRoman($n) : null;
    }

    /** Podgląd baneru sponsora w formularzu: świeżo wgrany plik albo baner z bazy. */
    #[Computed]
    public function bannerPreview(): ?string
    {
        if ($this->banner && $this->banner->isPreviewable()) {
            return $this->banner->temporaryUrl();
        }

        if ($this->currentBannerPath && !$this->removeBanner) {
            return asset('storage/' . $this->currentBannerPath);
        }

        return null;
    }

    /** Adres obrazka do podglądu w formularzu: świeżo wgrany plik albo logo z bazy. */
    #[Computed]
    public function logoPreview(): ?string
    {
        if ($this->logo && $this->logo->isPreviewable()) {
            return $this->logo->temporaryUrl();
        }

        if ($this->currentLogoPath && !$this->removeLogo) {
            return asset('storage/' . $this->currentLogoPath);
        }

        return null;
    }

    /* ==================================================================
     | SORTOWANIE I FILTRY
     * ================================================================*/

    private function sortableColumns(): array
    {
        return ['number', 'created_at'];
    }

    private function safeSortBy(): string
    {
        return in_array($this->sortBy, $this->sortableColumns(), true) ? $this->sortBy : 'number';
    }

    private function safeDirection(): string
    {
        return $this->sortDirection === 'asc' ? 'asc' : 'desc';
    }

    public function sort(string $column): void
    {
        if (!in_array($column, $this->sortableColumns(), true)) {
            return;
        }

        if ($this->sortBy === $column) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortBy = $column;
            $this->sortDirection = 'asc';
        }

        $this->resetPage('seasonsPage');
    }

    public function updatedSearch(): void
    {
        $this->resetPage('seasonsPage');
    }

    public function updatedStatus(): void
    {
        $this->resetPage('seasonsPage');
    }

    /* ==================================================================
     | WALIDACJA
     * ================================================================*/

    protected function rules(): array
    {
        return [
            // Liczba 1-3999 (zakres zapisu rzymskiego), unikalna wśród sezonów.
            'number' => ['required', 'integer', 'min:' . Roman::MIN, 'max:' . Roman::MAX, Rule::unique('seasons', 'number')->ignore($this->seasonId)],
            'slogan' => ['nullable', 'string', 'max:120'],
            'rotatedBots' => ['required', 'integer', 'min:0', 'max:' . \App\Actions\Seasons\BuildListFromPrevious::ROTATED_MAX],
            'sponsorName' => ['nullable', 'string', 'max:80'],
            'sponsorLabel' => ['nullable', 'string', 'max:40'],
            // Tylko http/https: wyklucza adresy typu javascript:...
            'sponsorUrl' => ['nullable', 'url:http,https', 'max:255'],
            // Obraz (SVG odrzuca reguła "image"), kwadrat, 200-2000 px, do 2 MB.
            'logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048', 'dimensions:ratio=1/1,min_width=200,min_height=200,max_width=2000,max_height=2000'],
            // Baner: szeroki obraz (tło paska sezonu), 1200-4000 px szerokości, do 4 MB.
            'banner' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:4096', 'dimensions:min_width=1200,min_height=200,max_width=4000,max_height=2000'],
        ];
    }

    protected function messages(): array
    {
        return [
            'number.unique' => __('This season number is already used.'),
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'number' => __('Season number'),
            'slogan' => __('Slogan'),
            'rotatedBots' => __('Bots rotating from each league of the last level'),
            'sponsorName' => __('Sponsor name'),
            'sponsorLabel' => __('Label next to the logo'),
            'sponsorUrl' => __('Sponsor website'),
            'logo' => __('Sponsor logo'),
            'banner' => __('Sponsor banner'),
        ];
    }

    /** Walidacja na żywo: numer, slogan, sponsor i logo sprawdzają się od razu po zmianie. */
    public function updated(string $property): void
    {
        if (!in_array($property, ['number', 'slogan', 'rotatedBots', 'sponsorName', 'sponsorLabel', 'sponsorUrl', 'logo', 'banner'], true)) {
            return;
        }

        try {
            $this->validateOnly($property);
        } catch (ValidationException $e) {
            // Niepoprawny plik odrzucamy od razu, żeby nie trafił do zapisu.
            if (in_array($property, ['logo', 'banner'], true)) {
                $this->reset($property);
            }

            throw $e;
        }
    }

    /* ==================================================================
     | FORMULARZ: tworzenie i edycja
     * ================================================================*/

    public function createSeason(): void
    {
        $this->authorizeAbility(Permission::SeasonCreate);
        $this->resetForm();

        // Podpowiadamy kolejny numer po najwyższym istniejącym.
        $this->number = (string) (((int) Season::max('number')) + 1);

        $this->dispatch('ui-sheet', name: 'season-form');
    }

    public function edit(int $id): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        $season = Season::findOrFail($id);

        $this->resetForm();
        $this->seasonId = $season->id;
        $this->number = (string) $season->number;
        $this->slogan = (string) $season->slogan;
        $this->rotatedBots = (string) $season->rotated_bots;
        $this->sponsorName = (string) $season->sponsor_name;
        $this->sponsorLabel = (string) $season->sponsor_label;
        $this->sponsorUrl = (string) $season->sponsor_url;
        $this->currentLogoPath = $season->sponsor_logo_path;
        $this->currentBannerPath = $season->sponsor_banner_path;

        $this->dispatch('ui-sheet', name: 'season-form');
    }

    /** Zapis sezonu (nowego albo edytowanego) razem z logo i wpisem w dzienniku zmian. */
    public function save(): void
    {
        $isNew = $this->seasonId === null;

        $this->authorizeAbility($isNew ? Permission::SeasonCreate : Permission::SeasonEdit);

        $this->normalize();
        $this->validate();

        $season = $isNew ? new Season() : Season::findOrFail($this->seasonId);
        $before = $isNew ? [] : $this->snapshot($season);

        $oldLogoPath = $season->sponsor_logo_path;
        $logoPath = $oldLogoPath;

        if ($this->logo) {
            // store() nadaje losową nazwę pliku, więc nazwa od użytkownika nie trafia na dysk.
            $logoPath = $this->logo->store('sponsors', 'public');
        } elseif ($this->removeLogo) {
            $logoPath = null;
        }

        $oldBannerPath = $season->sponsor_banner_path;
        $bannerPath = $oldBannerPath;

        if ($this->banner) {
            $bannerPath = $this->banner->store('sponsors', 'public');
        } elseif ($this->removeBanner) {
            $bannerPath = null;
        }

        try {
            $season
                ->fill([
                    'number' => (int) $this->number,
                    'slogan' => $this->slogan !== '' ? $this->slogan : null,
                    'rotated_bots' => (int) $this->rotatedBots,
                    'sponsor_name' => $this->sponsorName !== '' ? $this->sponsorName : null,
                    'sponsor_label' => $this->sponsorLabel !== '' ? $this->sponsorLabel : null,
                    'sponsor_url' => $this->sponsorUrl !== '' ? $this->sponsorUrl : null,
                    'sponsor_logo_path' => $logoPath,
                    'sponsor_banner_path' => $bannerPath,
                ])
                ->save();
        } catch (UniqueConstraintViolationException) {
            // Ktoś zajął numer między walidacją a zapisem: sprzątamy świeżo wgrany plik.
            if ($logoPath && $logoPath !== $oldLogoPath) {
                Storage::disk('public')->delete($logoPath);
            }
            if ($bannerPath && $bannerPath !== $oldBannerPath) {
                Storage::disk('public')->delete($bannerPath);
            }

            $this->addError('number', __('This season number is already used.'));

            return;
        }

        // Stary plik kasujemy dopiero po udanym zapisie.
        if ($oldLogoPath && $oldLogoPath !== $logoPath) {
            Storage::disk('public')->delete($oldLogoPath);
        }
        if ($oldBannerPath && $oldBannerPath !== $bannerPath) {
            Storage::disk('public')->delete($oldBannerPath);
        }

        $after = $this->snapshot($season);

        if ($isNew) {
            Audit::log('season.created', null, [], $after, $season->title);

            // Nowy sezon dostaje od razu 9 kolejek z „meczami bez nazwy” w kalendarzu (rywala i termin uzupełnia admin).
            $matchdays = $season->createMissingMatchdays();
            $placeholders = $season->createPlaceholderMatches();
            Audit::log('matchday.created', null, [], ['matchdays' => $matchdays, 'placeholder_matches' => $placeholders], $season->title);
        } elseif ($before !== $after) {
            Audit::log('season.updated', null, $before, $after, $season->title);
        }

        $this->dispatch('ui-sheet', name: 'season-form', open: false);
        $this->resetForm();
        $this->clearCaches();

        if (!$isNew) {
            $this->dispatch('ui-toast', text: __('Season saved.'), variant: 'success');

            return;
        }

        // „Utwórz sezon” jednym kliknięciem: lista, zatwierdzenie ze wszystkimi rozgrywkami (SetUpSeason).
        // Rywali i terminy „meczów bez nazwy” admin uzupełnia potem w kolejkach. Przy błędzie sezon zostaje szkicem.
        try {
            $result = app(\App\Actions\Seasons\SetUpSeason::class)->handle($season);
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', text: __('The season was created as a draft. It could not be set up: :reason', ['reason' => $e->getMessage()]), variant: 'warning');

            return;
        }

        $this->clearCaches();
        $this->dispatch('ui-toast',
            text: __('Season created and approved: :players players, :leagues leagues, :fixtures fixtures. Fill in the unnamed Lech matches of the matchdays.', $result),
            variant: 'success',
        );
    }

    public function clearLogo(): void
    {
        $this->reset('logo');

        if ($this->currentLogoPath) {
            $this->removeLogo = true;
        }
    }

    public function clearBanner(): void
    {
        $this->reset('banner');

        if ($this->currentBannerPath) {
            $this->removeBanner = true;
        }
    }

    public function resetForm(): void
    {
        $this->reset('seasonId', 'number', 'slogan', 'rotatedBots', 'sponsorName', 'sponsorLabel', 'sponsorUrl', 'logo', 'currentLogoPath', 'removeLogo', 'banner', 'currentBannerPath', 'removeBanner');
        $this->resetValidation();
    }

    private function normalize(): void
    {
        $this->number = trim($this->number);
        $this->slogan = Str::squish($this->slogan);
        $this->rotatedBots = trim($this->rotatedBots);
        $this->sponsorName = Str::squish($this->sponsorName);
        $this->sponsorLabel = Str::squish($this->sponsorLabel);
        $this->sponsorUrl = trim($this->sponsorUrl);
    }

    /** Pola zapisywane w dzienniku (do porównania "było -> jest"). */
    private function snapshot(Season $season): array
    {
        return [
            'number' => $season->number,
            'slogan' => $season->slogan,
            'rotated_bots' => $season->rotated_bots,
            'sponsor_name' => $season->sponsor_name,
            'sponsor_label' => $season->sponsor_label,
            'sponsor_url' => $season->sponsor_url,
            'sponsor_logo' => $season->sponsor_logo_path ? basename($season->sponsor_logo_path) : null,
            'sponsor_banner' => $season->sponsor_banner_path ? basename($season->sponsor_banner_path) : null,
        ];
    }

    /* ==================================================================
     | STATUS: aktywacja i zakończenie (tylko jeden aktywny sezon)
     * ================================================================*/

    /**
     * Aktywuje wybrany sezon. Jeśli inny sezon był aktywny, zostaje zakończony.
     * Całość w transakcji, więc nigdy nie będzie dwóch aktywnych sezonów naraz.
     */
    public function activate(int $id): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        $activated = DB::transaction(function () use ($id): bool {
            $season = Season::query()->lockForUpdate()->findOrFail($id);

            if ($season->status === SeasonStatus::Active) {
                return false;
            }

            // Aktywacja to osobny krok po zatwierdzeniu (lista zamknięta, terminarz gotowy).
            if ($season->status !== SeasonStatus::Approved) {
                $this->dispatch('ui-toast', text: __('Approve the season before activating it.'), variant: 'warning');

                return false;
            }

            $others = Season::active()->where('id', '!=', $season->id)->get();

            // Poprzedni aktywny sezon kończy się normalnie: tabele końcowe i nieaktywni gracze.
            foreach ($others as $other) {
                app(FinishSeason::class)->handle($other, __('closed by activating another season'));
            }

            $old = $season->status->label();
            $season->update(['status' => SeasonStatus::Active]);

            Audit::log('season.activated', null, ['status' => $old], ['status' => SeasonStatus::Active->label()], $season->title);
            \App\Support\SystemFeed::record('seasons', 'Season :season started', ['season' => $season->title], 'results');

            return true;
        });

        $this->clearCaches();

        if ($activated) {
            $this->dispatch('ui-toast', text: __('Season activated.'), variant: 'success');
        }
    }

    public function finish(int $id): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        $season = Season::findOrFail($id);

        if ($season->status !== SeasonStatus::Active) {
            return;
        }

        try {
            $stats = app(FinishSeason::class)->handle($season);
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', text: $e->getMessage(), variant: 'danger');

            return;
        }

        $this->clearCaches();
        $this->dispatch('ui-toast',
            text: __('Season finished.') . ' ' . __('Inactive players: :count.', ['count' => $stats['inactive']]),
            variant: 'success',
        );
    }

    /**
     * Zatwierdza sezon: zamyka listę, dopełnia ją botami do 512 zespołów i generuje terminarz lig.
     * Cała logika jest w App\Actions\Seasons\ApproveSeason (jedna transakcja).
     */
    public function approve(int $id): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        try {
            $result = app(ApproveSeason::class)->handle(Season::findOrFail($id));
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', text: $e->getMessage(), variant: 'danger');

            return;
        }

        $this->clearCaches();

        $this->dispatch('ui-toast',
            text: __('Season approved. Generated :leagues and :fixtures.', [
                'leagues' => trans_choice('generated :count league|generated :count leagues', $result['leagues']),
                'fixtures' => trans_choice(':count match|:count matches', $result['fixtures']),
            ]),
            variant: 'success',
        );
    }

    /** Cofa zatwierdzenie (możliwe tylko przed aktywacją): usuwa ligi i terminarz. */
    public function unapprove(int $id): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        try {
            app(RevertApproval::class)->handle(Season::findOrFail($id));
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', text: $e->getMessage(), variant: 'danger');

            return;
        }

        $this->clearCaches();
        $this->dispatch('ui-toast', text: __('Approval reverted. The season is a draft again.'), variant: 'success');
    }

    /**
     * Krok 1: otwiera okno z pytaniem. Niczego jeszcze nie zmienia.
     * Treść pytania budujemy po stronie serwera, więc widok jest prosty.
     */
    public function confirmStatus(int $id, string $action): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);
        abort_unless(in_array($action, ['approve', 'unapprove', 'activate', 'finish'], true), 422);

        $season = Season::findOrFail($id);
        $current = Season::active()->first();

        $this->statusId = $season->id;
        $this->statusAction = $action;
        $this->statusTitle = match ($action) {
            'finish' => $this->playedMatchdays($season) < Matchday::PER_SEASON ? __('Finish an incomplete season?') : __('Finish this season?'),
            'approve' => __('Approve this season?'),
            'unapprove' => __('Revert to draft?'),
            default => __('Activate this season?'),
        };

        // Przy aktywacji ostrzegamy, że poprzedni aktywny sezon zostanie zamknięty.
        $this->statusMessage = match (true) {
            $action === 'finish' && $this->playedMatchdays($season) < Matchday::PER_SEASON => __('Only :played of :total matchdays have been played. Finishing now closes the season incomplete: the remaining matchdays and unfinished competitions will not be played. Continue?', [
                'played' => $this->playedMatchdays($season),
                'total' => Matchday::PER_SEASON,
            ]),
            $action === 'finish' => $season->title,
            $action === 'approve' => __('Approval closes the team list, fills it with bots up to 512 teams and generates the league fixtures. You can revert it until the season is activated.'),
            $action === 'unapprove' => __('The league fixtures will be deleted and the team list can be edited again.'),
            $current && $current->id !== $season->id => __('Activating this season will finish :title. Continue?', ['title' => $current->title]),
            default => $season->title,
        };

        $this->dispatch('ui-sheet', name: 'season-status');
    }

    /** Ile kolejek sezonu ma status "rozegrana" (do ostrzeżenia przy przedwczesnym kończeniu). */
    private function playedMatchdays(Season $season): int
    {
        return Matchday::where('season_id', $season->id)->where('status', MatchdayStatus::Played->value)->count();
    }

    /** Krok 2: użytkownik kliknął "Potwierdź" - wykonujemy właściwą akcję. */
    public function applyStatus(): void
    {
        abort_if($this->statusId === null, 422);

        match ($this->statusAction) {
            'finish' => $this->finish($this->statusId),
            'approve' => $this->approve($this->statusId),
            'unapprove' => $this->unapprove($this->statusId),
            'activate' => $this->activate($this->statusId),
            default => abort(422),
        };

        $this->dispatch('ui-sheet', name: 'season-status', open: false);
        $this->reset('statusId', 'statusAction', 'statusTitle', 'statusMessage');
    }

    /* ==================================================================
     | USUWANIE (tylko szkice)
     * ================================================================*/

    public function confirmDelete(int $id): void
    {
        $this->authorizeAbility(Permission::SeasonDelete);

        $season = Season::findOrFail($id);

        if ($season->status !== SeasonStatus::Draft) {
            $this->dispatch('ui-toast', text: __('Only draft seasons can be deleted.'), variant: 'warning');

            return;
        }

        $this->deleteId = $season->id;
        $this->deleteTitle = $season->title;

        $this->dispatch('ui-sheet', name: 'delete-season');
    }

    public function delete(): void
    {
        $this->authorizeAbility(Permission::SeasonDelete);

        $season = Season::findOrFail($this->deleteId);

        // Zabezpieczenie po stronie serwera, niezależnie od tego, co pokazuje przycisk.
        abort_if($season->status !== SeasonStatus::Draft, 403);

        $title = $season->title;
        $snapshot = $this->snapshot($season);

        if ($season->sponsor_logo_path) {
            Storage::disk('public')->delete($season->sponsor_logo_path);
        }
        if ($season->sponsor_banner_path) {
            Storage::disk('public')->delete($season->sponsor_banner_path);
        }

        $season->delete();

        Audit::log('season.deleted', null, $snapshot, [], $title);

        $this->dispatch('ui-sheet', name: 'delete-season', open: false);
        $this->reset('deleteId', 'deleteTitle');
        $this->clearCaches();

        $this->dispatch('ui-toast', text: __('Season deleted.'), variant: 'success');
    }

    /* ==================================================================
     | POMOCNICZE
     * ================================================================*/

    private function clearCaches(): void
    {
        unset($this->seasons, $this->stats, $this->activeSeason);
    }

    /** Akcje Livewire to osobne żądania, więc uprawnienie sprawdzamy w każdej z nich. */
    private function authorizeAbility(Permission $permission): void
    {
        abort_unless(auth()->user()?->can($permission->value), 403);
    }
};
?>

<div class="flex h-full w-full flex-1 flex-col gap-6">

    {{--
        Nagłówek w stylu panelu (2.12.2026): baner z liczbami sezonów i postępem bieżącego, pod nim wyszukiwarka,
        filtr statusu, sortowanie i sezony jako karty z drogą statusu (szkic → zatwierdzony → trwa → zakończony).
    --}}
    @php
        $active = $this->activeSeason;
        $activePlayed = $active ? $active->matchdays()->where('status', \App\Enums\MatchdayStatus::Played->value)->count() : 0;
        $flow = [\App\Enums\SeasonStatus::Draft, \App\Enums\SeasonStatus::Approved, \App\Enums\SeasonStatus::Active, \App\Enums\SeasonStatus::Finished];
    @endphp
    <x-admin-hero :title="__('Season setup')" icon="calendar-days" :subtitle="__('Create seasons, choose the active one and manage the sponsor.')">
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <x-admin-hero-stat :label="__('All seasons')" :value="$this->stats['all']" />
            <x-admin-hero-stat :label="__('Active season')" :value="$active?->title ?? '—'" tone="good" class="[&_b]:truncate" />
            <x-admin-hero-stat :label="__('Played matchdays')" :value="$active ? $activePlayed . ' / ' . \App\Models\Matchday::PER_SEASON : '—'"
                :percent="$active ? $activePlayed * 100 / \App\Models\Matchday::PER_SEASON : null" />
            <x-admin-hero-stat :label="__('Finished seasons')" :value="$this->stats['finished']" />
        </div>
        @can(\App\Enums\Permission::SeasonCreate->value)
            <div>
                <button type="button" wire:click="createSeason"
                    class="inline-flex items-center gap-1.5 rounded-xl bg-(--club-accent) px-3 py-2 text-sm font-bold text-(--club-deep) transition hover:brightness-105">
                    <x-ui.icon name="plus" variant="mini" class="size-4" />{{ __('New season') }}
                </button>
            </div>
        @endcan
    </x-admin-hero>

    {{-- Wyszukiwarka, filtr i sortowanie --}}
    <div class="flex flex-col gap-3 rounded-2xl border border-ui-line bg-ui-surface p-3 sm:p-4">
        <div class="flex flex-wrap items-center gap-2">
            <div class="min-w-0 basis-full sm:max-w-80 sm:flex-1 sm:basis-auto">
                <x-ui.input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Search by number, slogan or sponsor...')" clearable />
            </div>
            <div class="ms-auto flex gap-1 rounded-xl bg-ui-raised p-1 text-xs font-semibold">
                @foreach (['number' => __('Season'), 'created_at' => __('Created')] as $column => $label)
                    <button type="button" wire:click="sort('{{ $column }}')"
                        class="{{ $sortBy === $column ? 'bg-ui-surface shadow' : 'text-ui-muted' }} inline-flex items-center gap-1 rounded-lg px-2.5 py-1.5">
                        {{ $label }}
                        @if ($sortBy === $column)
                            <x-ui.icon :name="$sortDirection === 'asc' ? 'arrow-up' : 'arrow-down'" variant="micro" class="size-3" />
                        @endif
                    </button>
                @endforeach
            </div>
        </div>
        <x-ui.filter-pills model="status" :value="$status" :label="__('Status')"
            :options="['' => __('All statuses')] + collect(\App\Enums\SeasonStatus::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()])->all()" />
    </div>

    <div class="grid gap-4 lg:grid-cols-2">
        @forelse ($this->seasons as $season)
            @php($step = array_search($season->status, $flow, true))
            <article wire:key="season-{{ $season->id }}"
                @class(['overflow-hidden rounded-2xl border bg-ui-surface transition hover:shadow-md', 'border-club ring-1 ring-club/30' => $season->status === \App\Enums\SeasonStatus::Active, 'border-ui-line' => $season->status !== \App\Enums\SeasonStatus::Active])>
                <header class="relative flex items-center gap-3 overflow-hidden bg-(--club-deep) px-4 py-3 text-white">
                    <span class="ui-stripes pointer-events-none absolute inset-0"></span>
                    <span class="relative grid size-12 shrink-0 place-items-center rounded-xl bg-white/10 font-display text-lg font-bold ring-1 ring-white/15">{{ $season->roman_number }}</span>
                    <div class="relative min-w-0 flex-1">
                        <div class="truncate font-display text-lg font-bold">{{ $season->title }}</div>
                        <div class="truncate text-xs text-white/70">{{ $season->slogan ?: __('No slogan') }}</div>
                    </div>
                    <span @class(['relative shrink-0 rounded-full px-2.5 py-1 text-[11px] font-bold', 'bg-(--club-accent) text-(--club-deep)' => $season->status === \App\Enums\SeasonStatus::Active, 'bg-white/15 text-white' => $season->status !== \App\Enums\SeasonStatus::Active])>{{ $season->status->label() }}</span>
                    <div class="relative">
                        <x-ui.dropdown position="bottom" align="end">
                            <button type="button" class="grid size-9 place-items-center rounded-lg text-white/80 hover:bg-white/10 hover:text-white" aria-label="{{ __('Actions') }}">
                                <x-ui.icon name="ellipsis-horizontal" variant="mini" />
                            </button>
                            <x-ui.menu>
                                @can(\App\Enums\Permission::SeasonEdit->value)
                                    <x-ui.menu.item icon="pencil-square" wire:click="edit({{ $season->id }})">{{ __('Edit') }}</x-ui.menu.item>
                                    @if ($season->status === \App\Enums\SeasonStatus::Draft)
                                        <x-ui.menu.item icon="check-badge" wire:click="confirmStatus({{ $season->id }}, 'approve')">{{ __('Approve season') }}</x-ui.menu.item>
                                    @elseif ($season->status === \App\Enums\SeasonStatus::Approved)
                                        <x-ui.menu.item icon="bolt" wire:click="confirmStatus({{ $season->id }}, 'activate')">{{ __('Activate') }}</x-ui.menu.item>
                                        <x-ui.menu.item icon="arrow-uturn-left" wire:click="confirmStatus({{ $season->id }}, 'unapprove')">{{ __('Revert to draft') }}</x-ui.menu.item>
                                    @elseif ($season->status === \App\Enums\SeasonStatus::Active)
                                        <x-ui.menu.item icon="flag" wire:click="confirmStatus({{ $season->id }}, 'finish')">{{ __('Finish season') }}</x-ui.menu.item>
                                    @endif
                                @endcan
                                @can(\App\Enums\Permission::SeasonDelete->value)
                                    @if ($season->status === \App\Enums\SeasonStatus::Draft)
                                        <x-ui.menu.separator />
                                        <x-ui.menu.item icon="trash" variant="danger" wire:click="confirmDelete({{ $season->id }})">{{ __('Delete') }}</x-ui.menu.item>
                                    @endif
                                @endcan
                            </x-ui.menu>
                        </x-ui.dropdown>
                    </div>
                </header>
                <div class="space-y-3 p-4">
                    {{-- Droga statusu --}}
                    <ol class="grid grid-cols-4 gap-1.5" aria-label="{{ __('Status') }}">
                        @foreach ($flow as $index => $flowStatus)
                            <li class="space-y-1">
                                <span @class(['block h-1.5 rounded-full', 'bg-green-600' => $index < $step || $season->status === \App\Enums\SeasonStatus::Finished, 'bg-club' => $index === $step && $season->status !== \App\Enums\SeasonStatus::Finished, 'bg-ui-line' => $index > $step])></span>
                                <span @class(['block truncate text-[11px]', 'font-semibold' => $index === $step, 'text-ui-muted' => $index !== $step])>{{ $flowStatus->label() }}</span>
                            </li>
                        @endforeach
                    </ol>
                    <dl class="grid grid-cols-3 gap-2 text-center">
                        @foreach ([[__('Teams'), $season->teams_count], [__('Competitions'), $season->competitions_count], [__('Played matchdays'), $season->played_count . '/' . \App\Models\Matchday::PER_SEASON]] as [$label, $value])
                            <div class="rounded-xl bg-ui-raised/70 px-2 py-2">
                                <dd class="font-display text-xl font-bold tabular-nums">{{ $value }}</dd>
                                <dt class="truncate text-[11px] text-ui-muted">{{ $label }}</dt>
                            </div>
                        @endforeach
                    </dl>
                    <div class="flex items-center gap-3 text-sm">
                        @if ($season->sponsor_logo_url)
                            <img src="{{ $season->sponsor_logo_url }}" alt="{{ $season->sponsor_name }}" class="size-8 rounded-lg object-cover" loading="lazy">
                        @else
                            <span class="grid size-8 place-items-center rounded-lg bg-ui-raised text-ui-muted"><x-ui.icon name="megaphone" variant="micro" /></span>
                        @endif
                        <span class="min-w-0 flex-1 truncate">
                            @if ($season->sponsor_url)
                                <a href="{{ $season->sponsor_url }}" target="_blank" rel="noopener noreferrer" class="font-medium hover:underline">{{ $season->sponsor_name ?? $season->sponsor_url }}</a>
                            @else
                                <span class="{{ $season->sponsor_name ? 'font-medium' : 'text-ui-muted' }}">{{ $season->sponsor_name ?: __('No sponsor') }}</span>
                            @endif
                        </span>
                        <span class="shrink-0 text-xs text-ui-muted" title="{{ __('Created') }}">{{ $season->created_at?->format('d.m.Y') }}</span>
                    </div>
                </div>
            </article>
        @empty
            <x-ui.card class="py-10 text-center lg:col-span-2">
                <x-ui.text>{{ $search !== '' || $status !== '' ? __('No seasons match your filters.') : __('No seasons yet. Create the first one.') }}</x-ui.text>
            </x-ui.card>
        @endforelse
    </div>
    {{ $this->seasons->links() }}

    {{-- Modal: formularz sezonu --}}
    <x-ui.modal name="season-form" class="w-full md:w-[34rem]" @close="$wire.resetForm()">
        <form wire:submit="save" class="space-y-6">
            <div>
                <x-ui.heading size="lg">{{ $seasonId ? __('Edit season') : __('New season') }}</x-ui.heading>
            </div>

            {{-- Numer z podglądem zapisu rzymskiego --}}
            <div>
                <div class="flex items-end gap-4">
                    <div class="flex-1">
                        <x-ui.input wire:model.live.debounce.400ms="number" type="number" min="1" max="3999"
                            :label="__('Season number')" autofocus />
                    </div>
                    <div class="min-w-20 pb-2 text-center text-3xl font-semibold tabular-nums">
                        {{ $this->romanPreview ?? '—' }}
                    </div>
                </div>
                <x-ui.text class="mt-1 text-sm">{{ __('Number from 1 to 3999. It is shown in Roman numerals.') }}
                </x-ui.text>
            </div>

            <x-ui.input wire:model.live.blur="slogan" :label="__('Slogan')" maxlength="120"
                :placeholder="__('e.g. Rising from the ashes')" />

            {{-- Rotacja botów: najsłabsze boty z każdej ligi ostatniego poziomu Ligi podwórkowej schodzą do kolejki oczekujących --}}
            <div>
                <x-ui.input wire:model.live.debounce.400ms="rotatedBots" type="number" min="0" max="{{ \App\Actions\Seasons\BuildListFromPrevious::ROTATED_MAX }}"
                    :label="__('Bots rotating from each league of the last level')" />
                <x-ui.text class="mt-1 text-sm">{{ __('When the list is built, this many weakest bots of each league of the last level of Liga podwórkowa go to the waiting queue and the bots that have waited longest take their places. 0 turns rotation off.') }}</x-ui.text>
                @if ($this->rotationShortage)
                    <p class="mt-2 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:bg-amber-500/10 dark:text-amber-300">
                        {{ __('Only :waiting bots are waiting, but :needed are needed to rotate the same number from each of :leagues leagues. Some leagues will rotate fewer bots.', $this->rotationShortage) }}
                    </p>
                @endif
            </div>

            <x-ui.separator :text="__('Sponsor')" />

            <x-ui.input wire:model.live.blur="sponsorName" :label="__('Sponsor name')" maxlength="80" />

            <x-ui.input wire:model.live.blur="sponsorLabel" :label="__('Label next to the logo')" maxlength="40"
                list="sponsor-labels" placeholder="powered by" />
            @include('partials.sponsor-labels')

            <x-ui.input wire:model.live.blur="sponsorUrl" type="url" :label="__('Sponsor website')"
                placeholder="https://" maxlength="255" />

            {{-- Logo: edytor (kadr 1:1, tło, kolory), podgląd, usuwanie --}}
            <div class="space-y-2">
                <x-ui.label>{{ __('Sponsor logo') }}</x-ui.label>
                <x-ui.image-cropper model="logo" aspect="1/1" format="png" :width="600" :current="$this->logoPreview"
                    :label="__('Choose logo')" :hint="__('PNG, JPG or WebP. After choosing, crop it to a square and remove the background if needed.')" />
                @if ($this->logoPreview)
                    <x-ui.btn type="button" size="xs" variant="ghost" icon="trash" wire:click="clearLogo">{{ __('Remove logo') }}</x-ui.btn>
                @endif
                <x-ui.error name="logo" />
            </div>

            {{-- Baner: szeroka grafika, tło paska sezonu na stronie głównej (kadr 24:5 = 1920×400) --}}
            <div class="space-y-2">
                <x-ui.label>{{ __('Sponsor banner') }}</x-ui.label>
                <x-ui.image-cropper model="banner" aspect="24/5" format="jpeg" :width="1920" :current="$this->bannerPreview"
                    :label="__('Choose banner')" :hint="__('Background of the season bar on the home page. After choosing, set the crop: phones show the middle of the image.')" />
                @if ($this->bannerPreview)
                    <x-ui.btn type="button" size="xs" variant="ghost" icon="trash" wire:click="clearBanner">{{ __('Remove banner') }}</x-ui.btn>
                @endif
                <x-ui.error name="banner" />
            </div>

            <div class="flex justify-end gap-2">
                <x-ui.modal.close>
                    <x-ui.btn variant="ghost" type="button">{{ __('Cancel') }}</x-ui.btn>
                </x-ui.modal.close>

                {{-- Przycisk jest zablokowany na czas wysyłania pliku --}}
                <x-ui.btn variant="primary" type="submit" wire:loading.attr="disabled" wire:target="logo,banner">
                    <span wire:loading.remove wire:target="save">{{ __('Save changes') }}</span>
                    <span wire:loading wire:target="save">{{ __('Saving...') }}</span>
                </x-ui.btn>
            </div>
        </form>
    </x-ui.modal>

    {{-- Modal: potwierdzenie aktywacji / zakończenia sezonu --}}
    <x-ui.modal name="season-status" class="min-w-[22rem] md:w-[26rem]">
        <div class="space-y-6">
            <div>
                <x-ui.heading size="lg">{{ $statusTitle }}</x-ui.heading>
                <x-ui.text class="mt-2">{{ $statusMessage }}</x-ui.text>
            </div>

            <div class="flex justify-end gap-2">
                <x-ui.modal.close>
                    <x-ui.btn variant="ghost">{{ __('Cancel') }}</x-ui.btn>
                </x-ui.modal.close>
                <x-ui.btn variant="primary" wire:click="applyStatus">
                    <span wire:loading.remove wire:target="applyStatus">{{ __('Confirm') }}</span>
                    <span wire:loading wire:target="applyStatus">{{ __('Saving...') }}</span>
                </x-ui.btn>
            </div>
        </div>
    </x-ui.modal>

    {{-- Modal: usuwanie szkicu --}}
    <x-ui.modal name="delete-season" class="min-w-[22rem]">
        <div class="space-y-6">
            <div>
                <x-ui.heading size="lg">{{ __('Delete season?') }}</x-ui.heading>
                <x-ui.text class="mt-2">
                    {{ __('The season :title will be permanently deleted.', ['title' => $deleteTitle]) }}</x-ui.text>
            </div>

            <div class="flex justify-end gap-2">
                <x-ui.modal.close>
                    <x-ui.btn variant="ghost">{{ __('Cancel') }}</x-ui.btn>
                </x-ui.modal.close>
                <x-ui.hold-btn x-on:held="$wire.delete()">{{ __('Delete season') }}</x-ui.hold-btn>
            </div>
        </div>
    </x-ui.modal>
</div>
