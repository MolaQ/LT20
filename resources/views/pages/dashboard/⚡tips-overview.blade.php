<?php

use App\Enums\CompetitionType;
use App\Enums\MatchdayStatus;
use App\Models\CompetitionEntry;
use App\Models\DesignatedPlayer;
use App\Models\Matchday;
use App\Models\MatchdayQuestion;
use App\Models\QuestionAnswer;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\Tip;
use App\Support\AwardRace;
use App\Support\CompetitionColors;
use App\Support\HomeStats;
use App\Support\Oracle;
use App\Support\Players;
use App\Support\Questions;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Podgląd typów kolejki dla admina: kto już typował, a kto jeszcze nie.
 * Tylko odczyt (uprawnienie season-list), nic tu nie zmienia danych.
 */
new class extends Component {
    use WithPagination;

    #[Url(as: 'season', except: 0)]
    public int $seasonId = 0;

    /** 0 = pierwsza nierozliczona kolejka sezonu (albo ostatnia, gdy wszystkie są rozliczone). */
    #[Url(as: 'matchday', except: 0)]
    public int $number = 0;

    /** all | tipped | missing; od 17.12.2026 domyślnie „Już typowali”. */
    #[Url(as: 'show', except: 'tipped')]
    public string $show = 'tipped';

    /** Zakładka (17.12.2026): typy (tabela graczy) albo odpowiedzi (podsumowanie odpowiedzi na pytania). */
    #[Url(as: 'widok', except: 'typy')]
    public string $tab = 'typy';

    /** Sortowanie tabeli (09.12.2026): position | team | tip | saved | zestaw pytań (score_set, liczba odpowiedzi). */
    #[Url(as: 'sort', except: 'position')]
    public string $sort = 'position';

    #[Url(as: 'dir', except: 'asc')]
    public string $dir = 'asc';

    /** Podsumowanie odpowiedzi (16.12.2026): 0 = wszyscy, 10/20/50 = tylko najlepiej odpowiadający w sezonie (Wyrocznia). */
    #[Url(as: 'top', except: 0)]
    public int $top = 0;

    /** Gracz (user_id) w oknie z pytaniami, odpowiedziami i składami. */
    public int $peek = 0;

    /** Klik w nagłówek: ta sama kolumna odwraca kierunek, nowa zaczyna od rosnąco (liczby i daty od największych). */
    public function sortBy(string $column): void
    {
        if (! in_array($column, array_merge(['position', 'team', 'tip', 'saved'], Questions::sets()), true)) {
            return;
        }
        if ($this->sort === $column) {
            $this->dir = $this->dir === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sort = $column;
            $this->dir = in_array($column, ['position', 'team'], true) ? 'asc' : 'desc';
        }
        $this->resetPage();
    }

    /** Okno z pytaniami i odpowiedziami gracza w tej kolejce. */
    public function openPeek(int $userId): void
    {
        $this->peek = $userId;
        unset($this->peekData);
        $this->dispatch('ui-sheet', name: 'tip-peek');
    }

    /**
     * Pytania kolejki z odpowiedziami gracza i wystawieni zawodnicy, w każdym zestawie (rozgrywkach).
     *
     * @return array{team: string, tip: ?string, sets: array<string, array{label: string, questions: list<array{text: string, side: ?string, answer: ?bool, correct: ?bool, voided: bool}>, players: list<string>}>}|null
     */
    #[Computed]
    public function peekData(): ?array
    {
        $md = $this->matchday;
        if (! $md || $this->peek <= 0) {
            return null;
        }
        $team = SeasonTeam::where('season_id', $md->season_id)->where('user_id', $this->peek)->first();
        $tip = Tip::where('matchday_id', $md->id)->where('user_id', $this->peek)->first();
        $answers = QuestionAnswer::whereIn('matchday_question_id', MatchdayQuestion::where('matchday_id', $md->id)->select('id'))
            ->where('user_id', $this->peek)->get()->keyBy('matchday_question_id');
        $picks = DesignatedPlayer::with('player:id,name,number')->where('matchday_id', $md->id)->where('user_id', $this->peek)->get();

        $sets = [];
        foreach (Questions::sets() as $set) {
            $questions = [];
            foreach (Questions::for($md, $set) as $question) {
                $answer = $answers->get($question->id);
                $questions[] = [
                    'text' => $question->text,
                    'side' => $answer?->side,
                    'answer' => $answer?->answer,
                    'correct' => $question->correct,
                    'voided' => (bool) $question->voided,
                ];
            }
            $players = $picks->filter(fn (DesignatedPlayer $p) => $p->score_set->value === $set)
                ->map(fn (DesignatedPlayer $p) => trim(($p->player?->number ? $p->player->number.'. ' : '').($p->player->name ?? '')))
                ->values()->all();
            if ($questions !== [] || $players !== []) {
                $sets[$set] = ['label' => Questions::setLabel($set), 'questions' => $questions, 'players' => array_values($players)];
            }
        }

        return [
            'team' => $team instanceof SeasonTeam ? $team->name : '',
            'tip' => $tip instanceof Tip ? $tip->score($md->is_home) : null,
            'sets' => $sets,
        ];
    }

    public function mount(): void
    {
        if (!Season::whereKey($this->seasonId)->exists()) {
            $this->seasonId = Season::current()?->id ?? (int) Season::orderByDesc('number')->value('id');
        }
        $this->pickDefaultMatchday();
        $this->updatedTop();
        if (! in_array($this->tab, ['typy', 'odpowiedzi'], true)) {
            $this->tab = 'typy';
        }
        if (! in_array($this->show, ['all', 'tipped', 'missing'], true)) {
            $this->show = 'tipped';
        }
    }

    /** Domyślnie pierwsza nierozliczona kolejka sezonu, a gdy wszystkie są rozliczone, ostatnia. */
    private function pickDefaultMatchday(): void
    {
        if ($this->number > 0 && Matchday::where('season_id', $this->seasonId)->where('number', $this->number)->exists()) {
            return;
        }
        $this->number = (int) (Matchday::where('season_id', $this->seasonId)->where('status', '!=', MatchdayStatus::Played->value)->min('number')
            ?? Matchday::where('season_id', $this->seasonId)->max('number')
            ?? 0);
    }

    public function render(): View
    {
        return $this->view()->title(__('Tips overview'));
    }

    public function updatedSeasonId(): void
    {
        $this->number = 0;
        $this->pickDefaultMatchday();
        $this->resetPage();
    }

    public function updatedNumber(): void
    {
        $this->resetPage();
    }

    public function updatedShow(): void
    {
        $this->resetPage();
    }

    public function updatedTop(): void
    {
        if (! in_array($this->top, [0, 10, 20, 50], true)) {
            $this->top = 0;
        }
    }

    /**
     * Najlepiej odpowiadający w sezonie (klasyfikacja Wyroczni, tylko gracze z wymaganą liczbą odpowiedzi), pierwsze $top miejsc.
     *
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function oracleTop(): array
    {
        $season = Season::find($this->seasonId);
        if (! $season || $this->top <= 0) {
            return [];
        }

        return array_slice(array_values(array_filter(AwardRace::ranking($season, Oracle::KEY), fn (array $row) => $row['rank'] !== null)), 0, $this->top);
    }

    /**
     * Odpowiedzi na pytania kolejki (16.12.2026): w każdym zestawie pytania z liczbą odpowiedzi TAK i NIE,
     * prawidłową odpowiedzią i unieważnieniem. Przy filtrze top tylko odpowiedzi najlepiej odpowiadających.
     *
     * @return array<string, list<array{text: string, yes: int, no: int, correct: ?bool, voided: bool}>>
     */
    #[Computed]
    public function answerSummary(): array
    {
        $md = $this->matchday;
        if (! $md) {
            return [];
        }
        $questions = Questions::for($md);
        $counts = QuestionAnswer::whereIn('matchday_question_id', $questions->pluck('id'))
            ->when($this->top > 0, fn ($q) => $q->whereIn('user_id', array_map(fn (array $row) => (int) $row['user_id'], $this->oracleTop)))
            ->selectRaw('matchday_question_id, answer, count(*) as total')
            ->groupBy('matchday_question_id', 'answer')
            ->toBase()->get();
        $tally = [];
        foreach ($counts as $row) {
            $tally[(int) $row->matchday_question_id][(bool) $row->answer ? 'yes' : 'no'] = (int) $row->total;
        }

        $out = [];
        foreach ($questions as $question) {
            $out[$question->score_set][] = [
                'text' => $question->text,
                'yes' => $tally[$question->id]['yes'] ?? 0,
                'no' => $tally[$question->id]['no'] ?? 0,
                'correct' => $question->correct,
                'voided' => (bool) $question->voided,
            ];
        }

        return $out;
    }

    #[Computed]
    public function seasons()
    {
        return Season::orderByDesc('number')->get();
    }

    #[Computed]
    public function matchdays()
    {
        return Matchday::where('season_id', $this->seasonId)->orderBy('number')->get();
    }

    #[Computed]
    public function matchday(): ?Matchday
    {
        return $this->matchdays->firstWhere('number', $this->number) ?? $this->matchdays->first();
    }

    /**
     * Gracze sezonu (na liście, z rolą i bez bana) – boty nie typują. Przy wybranej kolejce tylko ci, którzy byli
     * w grze przed jej pierwszym gwizdkiem (Players::expected).
     */
    private function playersQuery()
    {
        if ($this->matchday) {
            return Players::expected($this->matchday);
        }

        return SeasonTeam::query()
            ->where('season_id', $this->seasonId)
            ->whereNotNull('user_id')
            ->whereIn('user_id', Players::eligible()->select('id'));
    }

    /** Liczniki: ilu graczy powinno typować i ilu już typowało. */
    #[Computed]
    public function totals(): array
    {
        if (!$this->matchday) {
            return [0, 0];
        }

        $total = $this->playersQuery()->count();
        $tipped = $this->playersQuery()
            ->whereIn('user_id', Tip::where('matchday_id', $this->matchday->id)->select('user_id'))
            ->count();

        return [$total, $tipped];
    }

    #[Computed]
    public function players()
    {
        $query = $this->playersQuery()->with('user:id,name,team_name');
        $dir = $this->dir === 'desc' ? 'desc' : 'asc';
        $mdId = $this->matchday?->id ?? 0;
        $tip = fn (string $column) => Tip::select($column)->where('matchday_id', $mdId)->whereColumn('tips.user_id', 'season_teams.user_id')->limit(1);
        match (true) {
            $this->sort === 'team' => $query->orderBy(\App\Models\User::select('team_name')->whereColumn('users.id', 'season_teams.user_id')->limit(1), $dir),
            $this->sort === 'tip' => $query->orderBy($tip('lech_goals'), $dir)->orderBy($tip('opponent_goals'), $dir === 'asc' ? 'desc' : 'asc'),
            $this->sort === 'saved' => $query->orderBy($tip('saved_at'), $dir),
            in_array($this->sort, Questions::sets(), true) => $query->orderBy(QuestionAnswer::selectRaw('count(*)')
                ->whereColumn('question_answers.user_id', 'season_teams.user_id')->where('score_set', $this->sort)
                ->whereIn('matchday_question_id', MatchdayQuestion::where('matchday_id', $mdId)->select('id')), $dir),
            default => $query->orderBy('position', $dir),
        };
        $query->orderBy('position');

        if ($this->matchday) {
            $tipped = Tip::where('matchday_id', $this->matchday->id)->select('user_id');

            if ($this->show === 'tipped') {
                $query->whereIn('user_id', $tipped);
            } elseif ($this->show === 'missing') {
                $query->whereNotIn('user_id', $tipped);
            }
        }

        return $query->paginate(25);
    }

    /**
     * Szczegóły graczy z bieżącej strony: typ, rozgrywki, w których grają w tej kolejce, oraz w każdych z nich
     * pytania z bonusem ataku i obrony i liczba wystawionych zawodników.
     *
     * @return array<int, array{tip: ?Tip, sets: array<string, array{attack: int, defense: int, answered: int, players: int}>}>
     */
    #[Computed]
    public function details(): array
    {
        if (!$this->matchday) {
            return [];
        }

        $md = $this->matchday;
        $ids = $this->players->getCollection()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $tips = Tip::where('matchday_id', $md->id)->whereIn('user_id', $ids)->get()->keyBy('user_id');

        // Rozgrywki, w których gracz jeszcze gra w tej kolejce (jak PlayerCompetitions::types, tylko dla całej strony naraz).
        $plays = CompetitionEntry::query()
            ->join('competitions', 'competitions.id', '=', 'competition_entries.competition_id')
            ->join('season_teams', 'season_teams.id', '=', 'competition_entries.season_team_id')
            ->where('competitions.season_id', $md->season_id)
            ->whereIn('season_teams.user_id', $ids)
            ->where(fn ($q) => $q->whereNull('competition_entries.eliminated_round')->orWhere('competition_entries.eliminated_round', '>=', $md->number))
            ->toBase()
            ->get(['season_teams.user_id', 'competitions.type']);

        $answers = QuestionAnswer::whereIn('matchday_question_id', MatchdayQuestion::where('matchday_id', $md->id)->select('id'))
            ->whereIn('user_id', $ids)
            ->get(['user_id', 'score_set', 'side']);

        $designated = DesignatedPlayer::where('matchday_id', $md->id)
            ->whereIn('user_id', $ids)
            ->selectRaw('user_id, score_set, COUNT(*) as total')
            ->groupBy('user_id', 'score_set')
            ->toBase()
            ->get();

        $out = [];
        foreach ($ids as $id) {
            $out[$id] = ['tip' => $tips->get($id), 'sets' => []];
        }
        foreach ($plays as $row) {
            $set = CompetitionType::from((string) $row->type)->scoreSet()->value;
            $out[(int) $row->user_id]['sets'][$set] = ['attack' => 0, 'defense' => 0, 'answered' => 0, 'players' => 0];
        }
        foreach ($answers as $answer) {
            if (isset($out[$answer->user_id]['sets'][$answer->score_set])) {
                $out[$answer->user_id]['sets'][$answer->score_set]['answered']++;
                $out[$answer->user_id]['sets'][$answer->score_set][$answer->side === 'defense' ? 'defense' : 'attack']++;
            }
        }
        foreach ($designated as $row) {
            if (isset($out[(int) $row->user_id]['sets'][(string) $row->score_set])) {
                $out[(int) $row->user_id]['sets'][(string) $row->score_set]['players'] = (int) $row->total;
            }
        }

        return $out;
    }

    /**
     * Kolumny rozgrywek (najwyżej cztery naraz): zestaw => nazwa, styl barw i liczba pytań w tej kolejce.
     *
     * @return array<string, array{label: string, style: string, questions: int}>
     */
    #[Computed]
    public function sets(): array
    {
        $colors = [CompetitionType::League->value => 'league_1', CompetitionType::Cup->value => 'cup', CompetitionType::Champions->value => 'champions', CompetitionType::Legends->value => 'legends'];
        $questions = $this->matchday ? Questions::for($this->matchday)->countBy('score_set') : collect();

        $out = [];
        foreach (Questions::sets() as $set) {
            $out[$set] = ['label' => Questions::setLabel($set), 'style' => CompetitionColors::style($colors[$set]), 'questions' => (int) $questions->get($set, 0)];
        }

        return $out;
    }

    /**
     * Liczby w banerze: ustawione składy (gracz w jednych rozgrywkach, spośród tych, którzy typowali) i ilu
     * odpowiedziało na pytania (spośród graczy kolejki).
     *
     * @return array{squads: array{set: int, total: int}, answers: int}
     */
    #[Computed]
    public function readiness(): array
    {
        if (!$this->matchday) {
            return ['squads' => ['set' => 0, 'total' => 0], 'answers' => 0];
        }

        return [
            'squads' => HomeStats::squads($this->matchday, $this->playersQuery()->select('user_id')),
            'answers' => QuestionAnswer::whereIn('matchday_question_id', MatchdayQuestion::where('matchday_id', $this->matchday->id)->select('id'))
                ->whereIn('user_id', $this->playersQuery()->select('user_id'))->distinct()->count('user_id'),
        ];
    }
}; ?>

@php
    $md = $this->matchday;
    [$total, $done] = $this->totals;
    $percent = $total > 0 ? (int) round($done * 100 / $total) : 0;
    $arrow = fn (string $column) => $sort === $column ? '<span class="ms-0.5 text-club">' . ($dir === 'asc' ? '▲' : '▼') . '</span>' : '';
@endphp

<div class="flex w-full flex-col gap-6">
    <x-admin-hero :title="__('Tips overview')" :subtitle="__('Who has already tipped the selected matchday and who has not.')" icon="check-badge"
        :eyebrow="$md ? __('Matchday :number', ['number' => $md->number]) . ' · ' . $md->fixture : null">
        @if ($md)
            <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <x-admin-hero-stat :label="__('Players who tipped')" :value="$done . ' / ' . $total" :percent="$percent" />
                <x-admin-hero-stat :label="__('Still missing')" :value="max(0, $total - $done)" :tone="$total - $done > 0 ? 'warn' : 'good'" />
                @php [$squadsSet, $squadsTotal] = [$this->readiness['squads']['set'], $this->readiness['squads']['total']]; @endphp
                <x-admin-hero-stat :label="__('Squads set')" :value="$squadsSet . ' / ' . $squadsTotal" :percent="$squadsTotal > 0 ? $squadsSet * 100 / $squadsTotal : 0" />
                <x-admin-hero-stat :label="__('Answered the questions')" :value="$this->readiness['answers'] . ' / ' . $total" :percent="$total > 0 ? $this->readiness['answers'] * 100 / $total : 0" />
            </div>
            <div class="text-xs text-white/60">
                {{ $md->kickoff_at ? __('Kickoff: :date', ['date' => $md->kickoff_at->translatedFormat('l, j F, H:i')]) : '' }}
                · {{ __('Counted: players who were in the game before the kickoff.') }}
            </div>
        @endif
    </x-admin-hero>

    {{-- Zakładki (17.12.2026): Typy i Odpowiedzi na pytania --}}
    @php
        $questionCount = array_sum(array_column($this->sets, 'questions'));
        $tabs = [
            'typy' => [__('Tips'), __('Tips'), 'check-badge', $md ? $done . ' / ' . $total : null],
            'odpowiedzi' => [__('Answers to the questions'), __('Answers'), 'question-mark-circle', $md ? (string) $questionCount : null],
        ];
    @endphp
    <div class="grid grid-cols-2 gap-1.5 rounded-2xl border border-ui-line bg-ui-surface p-1.5 shadow-sm sm:inline-grid sm:w-fit" role="tablist">
        @foreach ($tabs as $tabKey => [$tabLabel, $tabShort, $tabIcon, $tabCount])
            <button type="button" role="tab" wire:click="$set('tab', '{{ $tabKey }}')" aria-selected="{{ $tab === $tabKey ? 'true' : 'false' }}"
                @class([
                    'group flex min-w-0 items-center justify-center gap-2 rounded-xl px-4 py-2.5 text-sm font-bold transition sm:justify-start sm:px-5',
                    'bg-club text-club-ink shadow-md shadow-club/25' => $tab === $tabKey,
                    'text-ui-muted hover:bg-ui-raised hover:text-ui-ink' => $tab !== $tabKey,
                ])>
                <x-ui.icon :name="$tabIcon" variant="mini" class="size-4 shrink-0" />
                <span class="truncate sm:hidden">{{ $tabShort }}</span>
                <span class="hidden truncate sm:inline">{{ $tabLabel }}</span>
                @if ($tabCount !== null)
                    <span @class(['shrink-0 rounded-full px-2 py-0.5 text-[11px] tabular-nums', 'bg-white/20' => $tab === $tabKey, 'bg-ui-raised text-ui-muted group-hover:bg-ui-surface' => $tab !== $tabKey])>{{ $tabCount }}</span>
                @endif
            </button>
        @endforeach
    </div>

    {{-- Wybór sezonu, kolejki i filtra --}}
    <div class="flex flex-col gap-3 rounded-2xl border border-ui-line bg-ui-surface p-4">
        <div class="flex flex-wrap items-end gap-3">
            @if ($this->seasons->isNotEmpty())
                <div class="w-full sm:w-52">
                    <x-ui.select wire:model.live="seasonId" :label="__('Season')">
                        @foreach ($this->seasons as $option)
                            <x-ui.select.option :value="$option->id">{{ $option->title }} ({{ $option->status->label() }})</x-ui.select.option>
                        @endforeach
                    </x-ui.select>
                </div>
            @endif
            @if ($tab === 'typy')
                <x-ui.segmented wire:model.live="show" class="w-full sm:ms-auto sm:w-96"
                    :options="['tipped' => __('Already tipped'), 'missing' => __('Not tipped yet'), 'all' => __('Everyone')]" />
            @endif
        </div>
        @if ($this->matchdays->isNotEmpty())
            <x-ui.filter-pills model="number" :value="$number" :label="__('Matchday')" scroll class="w-full"
                :options="$this->matchdays->mapWithKeys(fn ($o) => [$o->number => $o->number.'. '.(filled($o->opponent) ? $o->opponent : '–')])->all()" />
        @endif
    </div>

    @if (!$md)
        <x-ui.card>
            <x-ui.text>{{ __('No matchdays yet.') }}</x-ui.text>
        </x-ui.card>
    @else
        @php $sets = $this->sets; @endphp
        @if ($tab === 'odpowiedzi')
            @include('partials.tips-answer-summary')
        @else
        <section class="overflow-hidden rounded-2xl border border-ui-line bg-ui-surface">
            <div class="overflow-x-auto">
                <table class="w-full min-w-[960px] text-sm">
                    <thead>
                        <tr class="border-b border-ui-line text-left text-[11px] font-bold uppercase tracking-wider text-ui-muted">
                            <th class="px-4 py-3"><button type="button" wire:click="sortBy('position')" class="uppercase hover:text-ui-ink">#{!! $arrow('position') !!}</button></th>
                            <th class="px-4 py-3"><button type="button" wire:click="sortBy('team')" class="uppercase hover:text-ui-ink">{{ __('Team') }}{!! $arrow('team') !!}</button></th>
                            <th class="px-4 py-3 text-center"><button type="button" wire:click="sortBy('tip')" class="uppercase hover:text-ui-ink">{{ __('Tip') }}{!! $arrow('tip') !!}</button></th>
                            @foreach ($sets as $key => $set)
                                <th class="px-2 py-2">
                                    <button type="button" wire:click="sortBy('{{ $key }}')" class="inline-flex max-w-full items-center gap-1" title="{{ __('Sort by answered questions') }}">
                                        <span class="comp-chip inline-flex max-w-full items-center truncate rounded-lg px-2 py-1 text-[11px] normal-case tracking-normal" style="{{ $set['style'] }}">{{ $set['label'] }}</span>{!! $arrow($key) !!}
                                    </button>
                                </th>
                            @endforeach
                            <th class="px-4 py-3"><button type="button" wire:click="sortBy('saved')" class="uppercase hover:text-ui-ink">{{ __('Saved') }}{!! $arrow('saved') !!}</button></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-ui-line">
                        @forelse ($this->players as $team)
                            @php $detail = $this->details[$team->user_id] ?? ['tip' => null, 'sets' => []]; @endphp
                            <tr wire:key="tips-row-{{ $team->id }}" @class(['transition hover:bg-ui-raised/50', 'bg-amber-50/40 dark:bg-amber-500/5' => !$detail['tip']])>
                                <td class="px-4 py-3 tabular-nums text-ui-muted">{{ $team->position }}</td>
                                <td class="px-4 py-3">
                                    <button type="button" wire:click="openPeek({{ $team->user_id }})" class="text-start font-semibold hover:text-club hover:underline">{{ $team->name }}</button>
                                    <div class="text-xs text-ui-muted">{{ $team->league->label() }}</div>
                                </td>
                                <td class="px-4 py-3 text-center">
                                    @if ($detail['tip'])
                                        <span class="inline-block min-w-12 rounded-lg bg-good/15 px-2 py-1 font-display text-base font-bold tabular-nums text-good">{{ $detail['tip']->score($md->is_home) }}</span>
                                    @else
                                        <span class="inline-block min-w-12 rounded-lg bg-ui-raised px-2 py-1 font-bold text-ui-muted">—</span>
                                    @endif
                                </td>
                                @foreach ($sets as $key => $set)
                                    @php $cell = $detail['sets'][$key] ?? null; @endphp
                                    <td class="px-2 py-3">
                                        @if ($cell === null)
                                            <span class="text-ui-muted/50">—</span>
                                        @else
                                            <button type="button" wire:click="openPeek({{ $team->user_id }})" title="{{ __('Show questions and answers') }}"
                                                class="flex flex-col gap-1 rounded-lg p-1 text-start transition hover:bg-ui-raised">
                                                <div class="flex items-center gap-1">
                                                    @foreach (['attack' => ['swords', 'var(--q-attack)', __('Attack')], 'defense' => ['shield', 'var(--q-defense)', __('Defence')]] as $side => [$icon, $color, $title])
                                                        <span @class(['inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-bold', 'text-white' => $cell[$side] > 0, 'bg-ui-raised text-ui-muted' => $cell[$side] === 0])
                                                            @if ($cell[$side] > 0) style="background: {{ $color }}" @endif title="{{ $title }}">
                                                            <x-ui.icon :name="$icon" variant="micro" class="size-3.5" />{{ $cell[$side] }}
                                                        </span>
                                                    @endforeach
                                                </div>
                                                <div class="flex items-center gap-2 text-[11px] text-ui-muted">
                                                    <span title="{{ __('Fielded players') }}" class="inline-flex items-center gap-0.5"><x-ui.icon name="user-group" variant="micro" class="size-3" />{{ $cell['players'] }}</span>
                                                    @if ($set['questions'] > 0)
                                                        <span title="{{ __('Questions') }}">{{ __(':done/:all q.', ['done' => $cell['answered'], 'all' => $set['questions']]) }}</span>
                                                    @endif
                                                </div>
                                            </button>
                                        @endif
                                    </td>
                                @endforeach
                                <td class="px-4 py-3 text-xs text-ui-muted">{{ $detail['tip']?->saved_at->translatedFormat('j F, H:i:s') ?? '—' }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="{{ 4 + count($sets) }}" class="px-4 py-8 text-center text-ui-muted">{{ __('No players match your filters.') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($this->players->hasPages())
                <div class="border-t border-ui-line px-4 py-3">{{ $this->players->links() }}</div>
            @endif
        </section>

        @endif

        {{-- Okno: pytania z odpowiedziami gracza i wystawieni zawodnicy (09.12.2026) --}}
        <x-ui.modal name="tip-peek" class="w-full md:w-[40rem]">
            @php $peekData = $this->peekData; @endphp
            @if ($peekData)
                <div class="flex items-baseline justify-between gap-3">
                    <x-ui.heading size="lg">{{ $peekData['team'] }}</x-ui.heading>
                    <span class="text-sm text-ui-muted">{{ __('Tip') }}: <b class="font-display text-base text-ui-ink">{{ $peekData['tip'] ?? '—' }}</b></span>
                </div>
                @forelse ($peekData['sets'] as $key => $peekSet)
                    <div class="space-y-2">
                        <span class="comp-chip inline-flex rounded-lg px-2 py-1 text-[11px] font-bold" style="{{ $sets[$key]['style'] ?? '' }}">{{ $peekSet['label'] }}</span>
                        @if ($peekSet['questions'] !== [])
                            <ul class="divide-y divide-ui-line rounded-xl border border-ui-line">
                                @foreach ($peekSet['questions'] as $q)
                                    <li class="flex items-start gap-2 px-3 py-2 text-sm">
                                        @if ($q['side'])
                                            <span class="mt-0.5 grid size-5 shrink-0 place-items-center rounded-full text-white" style="background: {{ $q['side'] === 'defense' ? 'var(--q-defense)' : 'var(--q-attack)' }}" title="{{ $q['side'] === 'defense' ? __('Defence') : __('Attack') }}">
                                                <x-ui.icon :name="$q['side'] === 'defense' ? 'shield' : 'swords'" variant="micro" class="size-3" />
                                            </span>
                                        @else
                                            <span class="mt-0.5 size-5 shrink-0 rounded-full bg-ui-raised"></span>
                                        @endif
                                        <span @class(['min-w-0 flex-1 leading-snug', 'line-through text-ui-muted' => $q['voided']])>{{ $q['text'] }}</span>
                                        @if ($q['answer'] === null)
                                            <span class="shrink-0 text-xs text-ui-muted">{{ __('no answer') }}</span>
                                        @else
                                            @php
                                                $hit = $q['correct'] === null || $q['voided'] ? null : $q['answer'] === $q['correct'];
                                            @endphp
                                            <span @class(['shrink-0 rounded-md px-2 py-0.5 text-xs font-bold',
                                                'bg-good/15 text-good' => $hit === true, 'bg-bad-soft text-bad' => $hit === false, 'bg-ui-raised' => $hit === null])>
                                                {{ $q['answer'] ? __('YES') : __('NO') }}@if ($hit !== null) {{ $hit ? '✓' : '✗' }}@endif
                                            </span>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                        <div class="text-xs text-ui-muted">
                            <x-ui.icon name="user-group" variant="micro" class="inline size-3.5" />
                            {{ $peekSet['players'] === [] ? __('No players fielded.') : implode(', ', $peekSet['players']) }}
                        </div>
                    </div>
                @empty
                    <x-ui.text>{{ __('No questions or players in this matchday.') }}</x-ui.text>
                @endforelse
            @endif
        </x-ui.modal>
    @endif
</div>
