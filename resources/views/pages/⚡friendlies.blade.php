<?php

use App\Enums\CompetitionType;
use App\Models\Friendly;
use App\Models\Matchday;
use App\Models\User;
use App\Support\Friendlies;
use App\Support\Players;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Renderless;
use Livewire\Component;

/**
 * Sparingi (27.11.2026, nowy wygląd 13.12.2026): baner z miejscami w kolejce (jedno na każdy wolny typ rozgrywek),
 * losowanie rywala z animacją bębna (najpierw drużyny z puli, z którymi jeszcze nie było sparingu), wskazanie rywala,
 * link do znajomego, pula sparingów z pewnymi miejscami, wyniki z „Rewanżem” i ranking. Wyzwanie od razu jest
 * sparingiem: bez akceptacji i bez cofania. Zasady w App\Support\Friendlies i App\Support\FriendlyPairing.
 */
new #[Layout('layouts::shell')] class extends Component {
    /** Szukana drużyna do wyzwania. */
    public string $search = '';

    /** Sparing, którego grafika wyniku jest otwarta (okno „Pochwal się wynikiem”). */
    public ?int $story = null;

    public function mount(): void
    {
        abort_unless(Friendlies::on(), 404);
    }

    public function render(): View
    {
        return $this->view()->title(__('Friendlies'));
    }

    private function me(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }

    /** Wybrana kolejka sparingów (28.12.2026): każda opublikowana, otwarta kolejka sezonu; null = najbliższa. */
    #[\Livewire\Attributes\Url(as: 'kolejka')]
    public ?int $number = null;

    /**
     * Kolejki, na które można umawiać sparingi (Friendlies::openMatchdays).
     *
     * @return Collection<int, Matchday>
     */
    #[Computed]
    public function openMatchdays(): Collection
    {
        return Friendlies::openMatchdays();
    }

    #[Computed]
    public function matchday(): ?Matchday
    {
        return $this->openMatchdays->firstWhere('number', $this->number) ?? $this->openMatchdays->first();
    }

    /** Losowanie od razu po wejściu (28.12.2026): „Losuj rywala teraz” z planszy składów i „Twoich rozgrywek” (?losuj=1). */
    #[\Livewire\Attributes\Url(as: 'losuj')]
    public bool $autoDraw = false;

    public function updatedNumber(): void
    {
        unset($this->matchday);
        $this->refresh();
    }

    /** Dlaczego nie mogę teraz umówić sparingu (null: mogę). */
    #[Computed]
    public function blocker(): ?string
    {
        return $this->matchday ? Friendlies::blocker($this->me(), $this->matchday) : __('There is no open matchday for a friendly right now.');
    }

    /**
     * Moje sparingi w najbliższej kolejce (czekające wyzwania i przyjęte).
     *
     * @return Collection<int, Friendly>
     */
    #[Computed]
    public function active(): Collection
    {
        return $this->matchday ? Friendlies::activeFor($this->me()->id, $this->matchday) : collect();
    }

    /**
     * Ile meczów gram w kolejce w rozgrywkach sezonu i ile sparingów mogę jeszcze umówić (jeden na każdy wolny typ rozgrywek).
     *
     * @return array{matches: int, left: int}|null
     */
    #[Computed]
    public function room(): ?array
    {
        if (! $this->matchday) {
            return null;
        }

        return [
            'matches' => Friendlies::competitionMatches($this->me()->id, $this->matchday),
            'left' => count(Friendlies::openSets($this->me()->id, $this->matchday)),
        ];
    }

    /** Typ rozgrywek, w którym zagram kolejny sparing (pierwszy wolny). */
    #[Computed]
    public function mySet(): ?string
    {
        return $this->matchday ? (Friendlies::openSets($this->me()->id, $this->matchday)[0] ?? null) : null;
    }

    /**
     * Wolni do sparingu w najbliższej kolejce: drużyny z wolnym typem rozgrywek, z liczbą wolnych miejsc (bez mnie).
     * Kolejność (11.12.2026): najpierw drużyny z puli (same akceptują), potem reszta; w obu grupach od najlepszej
     * według listy sezonu (FriendlyPairing::rank).
     *
     * @return list<array{user: User, slots: int, auto: bool}>
     */
    #[Computed]
    public function available(): array
    {
        if (! $this->matchday) {
            return [];
        }
        $rows = Friendlies::available($this->matchday, $this->me()->id);
        $rank = $this->seasonRank;
        $met = $this->meetings;
        // 13.12.2026: w obu grupach najpierw drużyny, z którymi jeszcze nie było sparingu.
        usort($rows, fn (array $a, array $b) => [$a['auto'] ? 0 : 1, $met[$a['user']->id] ?? 0, $rank[$a['user']->id] ?? PHP_INT_MAX, $a['user']->id]
            <=> [$b['auto'] ? 0 : 1, $met[$b['user']->id] ?? 0, $rank[$b['user']->id] ?? PHP_INT_MAX, $b['user']->id]);

        return $rows;
    }

    /**
     * Lista sezonu: user_id => miejsce (1 = najlepszy).
     *
     * @return array<int, int>
     */
    #[Computed]
    public function seasonRank(): array
    {
        return $this->matchday ? \App\Support\FriendlyPairing::rank($this->matchday->season_id) : [];
    }

    /**
     * Ile sparingów mam z każdym rywalem w sezonie: user_id => liczba (rozegrane i umówione).
     *
     * @return array<int, int>
     */
    #[Computed]
    public function meetings(): array
    {
        return $this->matchday ? Friendlies::meetings($this->me()->id, $this->matchday->season_id) : [];
    }

    /**
     * Rachunki do wyrównania (13.12.2026): drużyny z listy, z którymi przegrałem ostatnie spotkanie albo mam ujemny
     * bilans (Rivals::grudges): user_id => powód.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function grudges(): array
    {
        $ids = [...array_map(fn (array $row) => $row['user']->id, $this->available), ...$this->results->pluck('id')->all()];

        return \App\Support\Rivals::grudges($this->me()->id, array_values(array_unique($ids)));
    }

    /**
     * Moje miejsca w najbliższej kolejce, po typach rozgrywek: rozgrywki sezonu, umówiony sparing, link czekający
     * na znajomego, pewne miejsce w puli (rywal wkrótce) albo wolne miejsce.
     *
     * @return list<array{set: string, kind: string, title: string, sub: string}>
     */
    #[Computed]
    public function places(): array
    {
        $md = $this->matchday;
        if (! $md) {
            return [];
        }
        $me = $this->me();
        $entry = array_map(fn (CompetitionType $type) => $type->value, \App\Support\PlayerCompetitions::entryTypes($me->id, $md->season_id, $md->number));
        $reserved = Friendlies::reservedInRound($me->id, $md->season_id, $md->number);
        $bySet = $this->active->keyBy(fn (Friendly $friendly) => (string) $friendly->setFor($me->id));

        $out = [];
        foreach (\App\Support\Questions::sets() as $set) {
            $label = CompetitionType::from($set)->label();
            $friendly = $bySet->get($set);
            if (in_array($set, $entry, true)) {
                $out[] = ['set' => $set, 'kind' => 'entry', 'title' => $label, 'sub' => __('you play in the competition')];
            } elseif ($friendly && $friendly->status === Friendly::ACCEPTED) {
                $out[] = ['set' => $set, 'kind' => 'taken', 'title' => Friendlies::label($friendly, $me->id), 'sub' => __('in the :set slot', ['set' => $label])];
            } elseif ($friendly) {
                $out[] = ['set' => $set, 'kind' => 'link', 'title' => __('Link for a friend'), 'sub' => __('waiting for the first who opens it')];
            } elseif (in_array($set, $reserved, true)) {
                $out[] = ['set' => $set, 'kind' => 'soon', 'title' => Friendlies::waitingLabel(), 'sub' => __('set your squad now')];
            } else {
                $out[] = ['set' => $set, 'kind' => 'free', 'title' => __('Free slot'), 'sub' => __('in the :set slot', ['set' => $label])];
            }
        }

        return $out;
    }

    /**
     * Bęben losowania: drużyny z puli z wolnym miejscem, z którymi nie mam jeszcze sparingu w tej kolejce.
     *
     * @return list<array{user: User, slots: int, auto: bool}>
     */
    #[Computed]
    public function drawPool(): array
    {
        $rivals = $this->active->map(fn (Friendly $friendly) => $friendly->rivalOf($this->me()->id)?->id)->filter()->all();

        return array_values(array_filter($this->available, fn (array $row) => $row['auto'] && ! in_array($row['user']->id, $rivals, true)));
    }

    /**
     * Losowanie rywala (13.12.2026): losowo spośród drużyn z bębna (najpierw ludzie, automat tylko bez ludzi), z którymi grałem najmniej razy w sezonie (najpierw
     * te, z którymi jeszcze nie grałem). Sparing jest umówiony od razu i nie można go cofnąć. Zwraca id wylosowanej
     * drużyny (animacja bębna zatrzymuje się na niej), null: nie udało się.
     */
    #[Renderless]
    public function drawRival(): ?int
    {
        // Bęben kręci się po wejściu tylko raz (bez ponownego losowania po odświeżeniu strony).
        $this->autoDraw = false;
        if (! $this->matchday || $this->blocker) {
            $this->dispatch('ui-toast', variant: 'danger', text: $this->blocker ?? __('There is no open matchday for a friendly right now.'));

            return null;
        }
        $pool = $this->drawPool;
        if ($pool === []) {
            $this->dispatch('ui-toast', variant: 'danger', text: __('There is no team to draw right now. Point at a rival or send a link to a friend.'));

            return null;
        }

        // Najpierw ludzie (16.12.2026): automat tylko wtedy, gdy w bębnie nie ma żadnego gracza z wolnym miejscem.
        $automatIds = \App\Models\Automat::where('active', true)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $humans = array_values(array_filter($pool, fn (array $row) => ! in_array($row['user']->id, $automatIds, true)));
        $pool = $humans !== [] ? $humans : $pool;

        $met = $this->meetings;
        $fewest = min(array_map(fn (array $row) => $met[$row['user']->id] ?? 0, $pool));
        $best = array_values(array_filter($pool, fn (array $row) => ($met[$row['user']->id] ?? 0) === $fewest));
        $winner = $best[random_int(0, count($best) - 1)]['user'];

        try {
            Friendlies::challenge($this->me(), $this->matchday, $winner, Friendly::ORIGIN_DRAW);
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', variant: 'danger', text: $e->getMessage());

            return null;
        }

        return $winner->id;
    }

    /** Ostatnia rozliczona kolejka bieżącego sezonu z sparingami (wyniki wszystkich sparingów). */
    #[Computed]
    public function resultsMatchday(): ?Matchday
    {
        $season = \App\Models\Season::current();

        return $season ? Matchday::where('season_id', $season->id)
            ->whereIn('id', Friendly::whereNotNull('settled_at')->select('matchday_id'))
            ->orderByDesc('number')->first() : null;
    }

    /**
     * Wyniki wszystkich sparingów tej kolejki.
     *
     * @return list<array{home: string, away: string, home_goals: int, away_goals: int, home_user: int, away_user: int|null, away_bot: int|null}>
     */
    #[Computed]
    public function matchdayResults(): array
    {
        return $this->resultsMatchday ? Friendlies::results($this->resultsMatchday) : [];
    }

    /** Dopisanie do puli: pewne miejsca w najbliższej kolejce (rywale po rozliczeniu poprzedniej kolejki). */
    public function joinPool(): void
    {
        \App\Support\FriendlyPairing::join($this->me());
        $this->dispatch('ui-toast', variant: 'success', text: __('You are in the friendly pool. Every free slot is a sure friendly.'));
        $this->refresh();
    }

    public function leavePool(): void
    {
        \App\Support\FriendlyPairing::leave($this->me());
        $this->dispatch('ui-toast', variant: 'success', text: __('You left the friendly pool.'));
        $this->refresh();
    }

    /** Zaproszenie z linku, które gość otworzył przed zalogowaniem. */
    #[Computed]
    public function invite(): ?Friendly
    {
        $token = session('friendly_token');
        $friendly = $token ? Friendly::with(['challenger', 'matchday'])->where('token', $token)->first() : null;

        return $friendly && $friendly->status === Friendly::PENDING && $friendly->challenger_id !== $this->me()->id
            && $friendly->opponent_id === null && $friendly->matchday?->isOpenForTips() ? $friendly : null;
    }

    /**
     * Rozegrane sparingi, najnowsze na górze.
     *
     * @return Collection<int, Friendly>
     */
    #[Computed]
    public function played(): Collection
    {
        return Friendly::of($this->me()->id)->with(['challenger', 'opponent', 'opponentBot', 'matchday'])->whereNotNull('settled_at')->latest('settled_at')->limit(20)->get();
    }

    /**
     * Ranking sparingów bieżącego sezonu (pierwsza dziesiątka).
     *
     * @return list<array{user: User, played: int, won: int, drawn: int, lost: int, for: int, against: int, points: int}>
     */
    #[Computed]
    public function ranking(): array
    {
        $season = \App\Models\Season::current();

        return $season ? Friendlies::ranking($season->id) : [];
    }

    /** @return array{played: int, won: int, drawn: int, lost: int} */
    #[Computed]
    public function record(): array
    {
        return Friendlies::record($this->me()->id);
    }

    /**
     * Drużyny do wyzwania (po nazwie drużyny albo gracza), bez mnie i graczy bez prawa gry.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function results(): Collection
    {
        $term = trim($this->search);
        if (mb_strlen($term) < 2) {
            return collect();
        }

        return User::with('roles')->whereKeyNot($this->me()->id)
            ->where(fn ($q) => $q->where('team_name', 'like', '%'.$term.'%')->orWhere('name', 'like', '%'.$term.'%'))
            ->orderBy('team_name')->limit(20)->get()
            ->filter(fn (User $user) => Players::canPlay($user))->take(8)->values();
    }

    /** Wyzwanie gracza (id) albo otwarty link (null). */
    public function challenge(?int $userId = null, ?string $origin = null): void
    {
        if (! $this->matchday) {
            return;
        }
        $opponent = $userId ? User::find($userId) : null;
        try {
            Friendlies::challenge($this->me(), $this->matchday, $opponent, $origin === Friendly::ORIGIN_REMATCH ? Friendly::ORIGIN_REMATCH : null);
            $this->search = '';
            $this->dispatch('ui-toast', variant: 'success', text: $opponent ? __('Friendly arranged: :team.', ['team' => Friendlies::teamName($opponent)]) : __('Link ready. Send it to a friend!'));
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', variant: 'danger', text: $e->getMessage());
        }
        $this->refresh();
    }

    /** Rewanż: nowe wyzwanie tego samego rywala w najbliższej kolejce. */
    public function rematch(int $friendlyId): void
    {
        $friendly = Friendly::of($this->me()->id)->find($friendlyId);
        $rival = $friendly?->rivalOf($this->me()->id);
        if ($rival) {
            $this->challenge($rival->id, Friendly::ORIGIN_REMATCH);
        }
    }

    /** Grafika wyniku rozegranego sparingu w oknie. */
    public function showStory(int $friendlyId): void
    {
        $this->story = Friendly::of($this->me()->id)->whereNotNull('settled_at')->whereKey($friendlyId)->exists() ? $friendlyId : null;
        if ($this->story) {
            $this->dispatch('ui-sheet', name: 'friendly-story');
        }
    }

    #[Computed]
    public function storyFriendly(): ?Friendly
    {
        return $this->story ? $this->played->firstWhere('id', $this->story) : null;
    }

    public function accept(int $friendlyId): void
    {
        $friendly = Friendly::find($friendlyId);
        if (! $friendly) {
            return;
        }
        try {
            Friendlies::accept($friendly, $this->me());
            session()->forget('friendly_token');
            $this->dispatch('ui-toast', variant: 'success', text: __('Friendly accepted. Set your squad!'));
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', variant: 'danger', text: $e->getMessage());
        }
        $this->refresh();
    }

    public function dismissInvite(): void
    {
        session()->forget('friendly_token');
        $this->refresh();
    }

    private function refresh(): void
    {
        unset($this->matchday, $this->active, $this->room, $this->blocker, $this->invite, $this->mySet, $this->results, $this->available, $this->seasonRank, $this->places, $this->drawPool, $this->meetings, $this->grudges);
    }
}; ?>

@php
    $me = auth()->user();
    $record = $this->record;
    $md = $this->matchday;
    $active = $this->active;
    $met = $this->meetings;
    $drawPool = $this->drawPool;
    $fresh = count(array_filter($drawPool, fn ($row) => ($met[$row['user']->id] ?? 0) === 0));
    $left = $this->room['left'] ?? 0;
    $rivals = $active->map(fn ($f) => $f->rivalOf($me->id)?->id)->filter()->all();
    $purple = \App\Support\CompetitionColors::style(Friendlies::COLORS);
    // Bęben: twarze drużyn z puli (do 40), wylosowana zawsze jest wśród nich.
    $faces = array_slice($drawPool, 0, 40);
    // Bilans z rywalem: „jeszcze nie graliście” albo „grał z Tobą n×”.
    $grudges = $this->grudges;
    $history = fn (int $id) => ($met[$id] ?? 0) === 0 ? ['good', __('not played yet')] : ['default', __('played you :n×', ['n' => $met[$id]])];
@endphp

<div class="flex flex-col gap-4">
    {{-- Baner: miejsca w najbliższej kolejce (13.12.2026) --}}
    <section class="comp-banner rounded-3xl p-5 sm:p-6" style="{{ $purple }}">
        <div class="relative z-10 flex flex-col gap-4">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <p class="text-xs font-bold uppercase tracking-wider opacity-80">
                        {{ $md ? __('Matchday :number', ['number' => $md->number]).' · '.$md->fixture.' · '.$md->kickoff_at?->translatedFormat('D j M, H:i') : __('Next matchday') }}
                    </p>
                    <h1 class="font-display text-4xl font-semibold uppercase leading-none sm:text-5xl">{{ __('Friendlies') }}</h1>
                    @if ($this->openMatchdays->count() > 1)
                        {{-- Sparingi na kilka kolejek naprzód (28.12.2026): wybór kolejki --}}
                        <div class="mt-3 flex flex-wrap gap-1.5" role="tablist">
                            @foreach ($this->openMatchdays as $option)
                                <button type="button" wire:key="md-{{ $option->id }}" wire:click="$set('number', {{ $option->number }})" role="tab" aria-selected="{{ $md?->id === $option->id ? 'true' : 'false' }}"
                                    @class(['rounded-full px-3 py-1 text-xs font-bold transition', 'bg-[var(--c-accent)] text-[var(--c-bg2)]' => $md?->id === $option->id, 'bg-black/25 ring-1 ring-white/15 hover:bg-black/35' => $md?->id !== $option->id])>
                                    {{ __('Matchday :number', ['number' => $option->number]) }} · {{ $option->opponent }}
                                </button>
                            @endforeach
                        </div>
                    @endif
                    <p class="mt-2 max-w-xl text-sm opacity-90">{{ __('Draw a rival or point at one in the next matchday. A friendly counts only for prestige: tip and squad, no questions, no table or Hall of Fame points.') }}</p>
                </div>
                <div class="grid grid-cols-3 gap-2 text-center">
                    @foreach ([['won', __('Won')], ['drawn', __('Drawn')], ['lost', __('Lost')]] as [$key, $label])
                        <div class="min-w-14 rounded-xl bg-black/20 px-2.5 py-1.5 ring-1 ring-white/15">
                            <b class="block font-display text-2xl tabular-nums leading-none">{{ $record[$key] }}</b>
                            <span class="text-[11px] font-semibold uppercase tracking-wider opacity-75">{{ $label }}</span>
                        </div>
                    @endforeach
                </div>
            </div>
            @if ($this->places !== [])
                <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                    @foreach ($this->places as $place)
                        <div wire:key="slot-{{ $place['set'] }}" @class([
                            'min-w-0 rounded-2xl px-3 py-2.5',
                            'bg-black/25 ring-1 ring-white/15' => $place['kind'] === 'entry',
                            'bg-[var(--c-accent)] text-[var(--c-bg2)]' => $place['kind'] === 'taken',
                            'border-2 border-dashed border-[var(--c-accent)] bg-white/10' => in_array($place['kind'], ['soon', 'link', 'free'], true),
                        ])>
                            <b class="block truncate text-sm" title="{{ $place['title'] }}">{{ $place['title'] }}</b>
                            <span class="block truncate text-xs opacity-80">{{ $place['sub'] }}</span>
                        </div>
                    @endforeach
                </div>
            @endif
            @if ($md)
                <div class="flex flex-wrap gap-2 text-xs font-bold">
                    <span class="rounded-full bg-black/25 px-3 py-1">{{ $left > 0 ? trans_choice('You have :n free slot left|You have :n free slots left|You have :n free slots left', $left, ['n' => $left]) : __('All your slots are taken') }}</span>
                    @if ($me->friendly_pool && $left > 0)
                        <span class="rounded-full bg-black/25 px-3 py-1">{{ __('Free slots get a rival right after the previous matchday is settled') }}</span>
                    @endif
                    <span class="rounded-full bg-black/25 px-3 py-1">{{ __('One friendly for each competition type you do not play in') }}</span>
                </div>
            @endif
        </div>
    </section>

    {{-- Zaproszenie z linku otwarte przed zalogowaniem --}}
    @if ($invite = $this->invite)
        <x-ui.card hero class="space-y-3">
            <p class="font-display text-xl font-semibold uppercase">{{ __(':team invites you to a friendly', ['team' => Friendlies::teamName($invite->challenger)]) }}</p>
            <p class="text-sm opacity-90">{{ __('Matchday :number', ['number' => $invite->matchday->number]) }} · {{ $invite->matchday->kickoff_at?->translatedFormat('D j M, H:i') }}</p>
            <div class="flex gap-2">
                <x-ui.button variant="light" wire:click="accept({{ $invite->id }})">{{ __('Accept') }}</x-ui.button>
                <x-ui.button variant="ghost" wire:click="dismissInvite">{{ __('Not now') }}</x-ui.button>
            </div>
        </x-ui.card>
    @endif

    {{-- Moje sparingi w kolejce: umówione (szczegóły i skład) i link dla znajomego --}}
    @foreach ($active as $friendly)
        @if ($friendly->status === Friendly::ACCEPTED)
            <section class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-ui-line bg-ui-surface p-4 sm:p-5" wire:key="active-{{ $friendly->id }}">
                <div class="min-w-0">
                    <p class="truncate font-display text-lg font-semibold uppercase">{{ Friendlies::label($friendly, $me->id) }}</p>
                    @php $rivalId = $friendly->rivalOf($me->id)?->id; @endphp
                    @if ($rivalId)
                        @php [$tone, $text] = $history($rivalId); @endphp
                        <x-ui.chip :variant="$tone">{{ $text }}</x-ui.chip>
                    @endif
                </div>
                <x-ui.button size="sm" class="w-auto!" :href="route('tips')">{{ __('Set your squad') }}</x-ui.button>
            </section>
        @elseif ($friendly->opponent_id === null)
            @php $link = route('friendly.invite', ['token' => $friendly->token, 'z' => $me->id]); @endphp
            <x-ui.card class="space-y-3" wire:key="active-{{ $friendly->id }}">
                <p class="font-semibold">{{ __('Your invite link is ready. The first player to accept it plays you.') }}</p>
                <div x-data="{ copied: false }" class="flex flex-col gap-2 sm:flex-row">
                    <input readonly value="{{ $link }}" class="h-10 w-full rounded-xl border border-ui-line bg-ui-raised px-3 text-sm" @focus="$el.select()">
                    <x-ui.button size="sm" variant="ghost" class="sm:w-auto" x-on:click="navigator.clipboard.writeText({{ \Illuminate\Support\Js::from($link) }}); copied = true">
                        <span x-text="copied ? @js(__('Copied')) : @js(__('Copy link'))">{{ __('Copy link') }}</span>
                    </x-ui.button>
                    <a href="https://wa.me/?text={{ rawurlencode(__('Play a friendly with me in LechTYPER, matchday :number:', ['number' => $md?->number]).' '.$link) }}" target="_blank" rel="noopener"
                        class="inline-flex items-center justify-center rounded-2xl bg-[#25d366] px-3 py-2 text-sm font-semibold text-white">WhatsApp</a>
                </div>
            </x-ui.card>
        @endif
    @endforeach

    @if ($this->blocker)
        <x-ui.card class="text-sm text-ui-muted">{{ $this->blocker }}</x-ui.card>
    @else
        <div class="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1.25fr)_minmax(0,1fr)]">
            {{-- Losowanie: bęben zatrzymuje się na wylosowanej drużynie (13.12.2026); ?losuj=1 kręci od razu (28.12.2026) --}}
            <section id="losowanie" class="flex min-w-0 scroll-mt-24 flex-col gap-3 rounded-2xl border border-ui-line bg-ui-surface p-4 sm:p-5"
                @if ($this->autoDraw) x-init="$nextTick(() => { $el.scrollIntoView({ block: 'center' }); spin(); })" @endif
                x-data="{
                    faces: {{ \Illuminate\Support\Js::from(array_map(fn ($row) => $row['user']->id, $faces)) }},
                    idx: -1, spinning: false, done: false, winner: null,
                    async spin() {
                        if (this.spinning || this.faces.length === 0) return;
                        this.spinning = true;
                        const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                        let delay = 55, slow = 0, result;
                        this.$wire.drawRival().then(id => { result = id || 0; }, () => { result = 0; });
                        while (result === undefined || (result && slow < 12)) {
                            this.idx = (this.idx + 1) % this.faces.length;
                            if (result !== undefined) { slow++; delay = Math.min(delay * 1.18, 360); }
                            await new Promise(r => setTimeout(r, reduce ? 0 : delay));
                        }
                        if (! result) { this.spinning = false; this.idx = -1; return; }
                        this.idx = this.faces.indexOf(result);
                        this.winner = result;
                        this.done = true;
                        setTimeout(() => this.$wire.$refresh(), reduce ? 50 : 1500);
                    },
                }">
                <div>
                    <x-ui.heading size="lg">{{ __('Draw a rival') }}</x-ui.heading>
                    <p class="text-sm text-ui-muted">{{ __('We draw from the teams in the pool, first those you have not played yet.') }}</p>
                </div>
                <div class="flex flex-wrap gap-1.5">
                    <x-ui.chip>{{ trans_choice('You have :n free slot left|You have :n free slots left|You have :n free slots left', $left, ['n' => $left]) }}</x-ui.chip>
                    <x-ui.chip variant="good">{{ __('In the drum: :all teams, :fresh you have not played yet', ['all' => count($drawPool), 'fresh' => $fresh]) }}</x-ui.chip>
                </div>
                <div class="relative grid h-36 place-items-center overflow-hidden rounded-2xl bg-zinc-950 [perspective:600px]">
                    <div class="comp-banner flex h-24 w-[min(26rem,90%)] items-center gap-3 rounded-2xl px-4" style="{{ $purple }}">
                        <template x-if="idx < 0">
                            <div class="flex items-center gap-3">
                                <x-ui.icon name="question-mark-circle" class="size-12 opacity-80" />
                                <div><b class="block font-display text-2xl uppercase leading-tight">?</b><small class="text-xs opacity-80">{{ __('press Draw') }}</small></div>
                            </div>
                        </template>
                        @foreach ($faces as $i => $row)
                            <div class="flex min-w-0 items-center gap-3" x-show="idx === {{ $i }}" x-cloak wire:key="face-{{ $row['user']->id }}"
                                x-effect="if (idx === {{ $i }} && ! window.matchMedia('(prefers-reduced-motion: reduce)').matches) $el.animate([{ transform: 'rotateX(80deg)', opacity: .3 }, { transform: 'rotateX(0)', opacity: 1 }], { duration: 180, easing: 'ease-out' })">
                                <x-crest :team="$row['user']" :size="48" />
                                <div class="min-w-0">
                                    <b class="block truncate font-display text-2xl uppercase leading-tight">{{ Friendlies::teamName($row['user']) }}</b>
                                    <small class="text-xs opacity-80" x-text="done ? @js(__('Your rival!')) : @js(__('drawing…'))"></small>
                                    @if (isset($grudges[$row['user']->id]))
                                        <span x-show="done" x-cloak class="mt-1 inline-flex rounded-full bg-black/30 px-2 py-0.5 text-[11px] font-bold text-amber-300">{{ __('Chance for :reason', ['reason' => $grudges[$row['user']->id]]) }}</span>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-3">
                    <button type="button" x-on:click="spin()" x-bind:disabled="spinning || faces.length === 0"
                        class="inline-flex min-h-12 items-center gap-2 rounded-full px-6 font-bold shadow-lg transition hover:-translate-y-0.5 disabled:translate-y-0 disabled:opacity-60 comp-chip" style="{{ $purple }}">
                        <x-ui.icon name="sparkles" variant="mini" class="size-5" />
                        <span x-text="done ? @js(__('Rival drawn')) : (spinning ? @js(__('Drawing…')) : @js(__('Draw a rival')))">{{ __('Draw a rival') }}</span>
                    </button>
                </div>
                <p class="text-xs text-ui-muted">{{ __('A draw cannot be undone, just like pointing at a rival: the friendly is arranged at once.') }}</p>
            </section>

            {{-- Wskazanie rywala: szukanie po nazwie, bez szukania drużyny z wolnymi miejscami --}}
            <section id="rywale" class="flex min-w-0 scroll-mt-24 flex-col gap-3 rounded-2xl border border-ui-line bg-ui-surface p-4 sm:p-5" x-data="{ all: false }">
                <div>
                    <x-ui.heading size="lg">{{ __('Point at a rival') }}</x-ui.heading>
                    <p class="text-sm text-ui-muted">{{ __('The friendly is arranged at once and cannot be undone.') }}</p>
                </div>
                <x-ui.input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Find a team')" />
                @php
                    $free = collect($this->available)->keyBy(fn ($row) => $row['user']->id);
                    $list = mb_strlen(trim($this->search)) >= 2
                        ? $this->results->map(fn ($user) => $free->get($user->id) ?? ['user' => $user, 'slots' => 0, 'auto' => false])->all()
                        : $this->available;
                @endphp
                <div class="flex flex-col gap-1.5">
                    @forelse ($list as $i => $row)
                        @php [$tone, $text] = $history($row['user']->id); @endphp
                        <div @class(['flex min-w-0 items-center gap-2 rounded-xl border border-ui-line px-2.5 py-2', 'border-l-4 border-l-amber-400' => isset($grudges[$row['user']->id])]) wire:key="pick-{{ $row['user']->id }}" @if ($i >= 6) x-show="all" x-cloak @endif>
                            <x-crest :team="$row['user']" :size="22" />
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-sm font-semibold">{{ Friendlies::teamName($row['user']) }}</p>
                                <div class="mt-0.5 flex flex-wrap gap-1">
                                    @if (isset($grudges[$row['user']->id]))
                                        <x-ui.chip variant="gold" class="max-w-full whitespace-normal">{{ $grudges[$row['user']->id] }}</x-ui.chip>
                                    @endif
                                    <x-ui.chip :variant="$tone">{{ $text }}</x-ui.chip>
                                    @if ($row['auto'])
                                        <x-ui.chip>{{ __('in the pool') }}</x-ui.chip>
                                    @endif
                                </div>
                            </div>
                            @if (in_array($row['user']->id, $rivals, true))
                                <x-ui.icon name="check-circle" variant="mini" class="size-5 shrink-0 text-emerald-500" />
                            @elseif ($row['slots'] > 0)
                                <x-ui.button size="sm" variant="ghost" class="w-auto! shrink-0" wire:click="challenge({{ $row['user']->id }})" wire:confirm="{{ __('Arrange a friendly with :team? It cannot be undone.', ['team' => Friendlies::teamName($row['user'])]) }}">{{ __('Play a friendly') }}</x-ui.button>
                            @else
                                <span class="shrink-0 text-xs text-ui-muted">{{ __('no free slot') }}</span>
                            @endif
                        </div>
                    @empty
                        <p class="text-sm text-ui-muted">{{ __('No team found.') }}</p>
                    @endforelse
                    @if (count($list) > 6)
                        <x-ui.button size="sm" variant="ghost" x-show="! all" x-on:click="all = true">{{ __('Show all (:n)', ['n' => count($list)]) }}</x-ui.button>
                    @endif
                </div>
                <x-ui.separator />
                <x-ui.button size="sm" variant="ghost" wire:click="challenge">{{ __('Create a link for a friend') }}</x-ui.button>
            </section>
        </div>
    @endif

    {{-- Pula sparingów: pewne miejsca (13.12.2026), układ dopracowany 14.12.2026 --}}
    <section class="comp-banner rounded-2xl p-4 sm:p-5" style="{{ $purple }}">
        <div class="relative z-10 flex flex-col gap-4 sm:flex-row sm:items-center">
            <div class="flex min-w-0 flex-1 items-start gap-3">
                <span class="grid size-11 shrink-0 place-items-center rounded-xl bg-white/15 ring-1 ring-white/25">
                    <x-ui.icon :name="$me->friendly_pool ? 'check-circle' : 'user-group'" class="size-6" />
                </span>
                <div class="min-w-0 space-y-1.5">
                    <p class="font-display text-xl font-semibold uppercase leading-tight">{{ $me->friendly_pool ? __('You are in the friendly pool') : __('Friendly pool') }}</p>
                    <ul class="space-y-1 text-sm opacity-90">
                        @foreach ([
                            ['bolt', __('Every free slot is a sure friendly. Its card shows up at once in tips and squads, so you can set your squad right away.')],
                            ['clock', __('Rivals for your free slots are assigned 3 hours before kick-off, by the friendlies table. You can join even without a free slot: you are in for the next matchdays.')],
                            ['eye', __('Other teams see you as "in the pool" and can draw you or point at you.')],
                        ] as [$icon, $text])
                            <li class="flex items-start gap-2"><x-ui.icon :name="$icon" variant="micro" class="mt-0.5 size-4 shrink-0 opacity-80" />{{ $text }}</li>
                        @endforeach
                    </ul>
                </div>
            </div>
            <div class="shrink-0 sm:w-56">
                @if ($me->friendly_pool)
                    <x-ui.button size="sm" variant="ghost" wire:click="leavePool">{{ __('Leave the friendly pool') }}</x-ui.button>
                @else
                    <x-ui.button size="sm" variant="light" wire:click="joinPool">{{ __('Join the friendly pool') }}</x-ui.button>
                @endif
            </div>
        </div>
    </section>

    {{-- Wyniki ostatniej rozliczonej kolejki i ranking sezonu obok siebie na szerokim ekranie (14.12.2026) --}}
    @if ($this->matchdayResults !== [] || $this->ranking !== [])
        <div class="grid items-start gap-5 lg:grid-cols-2">
            @if ($this->matchdayResults !== [])
                <section class="overflow-hidden rounded-2xl border border-ui-line bg-ui-surface">
                    <header class="comp-banner flex items-center justify-between gap-2 px-4 py-3" style="{{ $purple }}">
                        <h3 class="relative z-10 font-display text-lg font-semibold uppercase">{{ __('Friendlies of matchday :number', ['number' => $this->resultsMatchday?->number]) }}</h3>
                        <span class="relative z-10 text-xs font-semibold opacity-80">{{ trans_choice(':count friendly|:count friendlies|:count friendlies', count($this->matchdayResults), ['count' => count($this->matchdayResults)]) }}</span>
                    </header>
                    <ul class="divide-y divide-ui-line">
                        @foreach ($this->matchdayResults as $i => $row)
                            @php
                                $homeWin = $row['home_goals'] > $row['away_goals'];
                                $awayWin = $row['away_goals'] > $row['home_goals'];
                            @endphp
                            <li @class(['grid grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] items-center gap-3 px-4 py-2.5 text-sm', 'bg-ui-raised/60' => in_array($me->id, [$row['home_user'], $row['away_user']], true)]) wire:key="mdr-{{ $i }}">
                                <span class="flex min-w-0 items-center justify-end gap-2">
                                    <span @class(['truncate', 'font-bold' => $homeWin || $row['home_user'] === $me->id, 'text-ui-muted' => $awayWin])>{{ $row['home'] }}</span>
                                    <x-crest :user-id="$row['home_user']" :size="22" />
                                </span>
                                <span class="comp-chip min-w-12 rounded-lg px-2 py-1 text-center font-display text-base font-bold tabular-nums" style="{{ $purple }}">{{ $row['home_goals'] }}:{{ $row['away_goals'] }}</span>
                                <span class="flex min-w-0 items-center gap-2">
                                    <x-crest :user-id="$row['away_user']" :bot="$row['away_bot'] !== null" :size="22" />
                                    <span @class(['truncate', 'font-bold' => $awayWin || $row['away_user'] === $me->id, 'text-ui-muted' => $homeWin, 'italic' => $row['away_bot'] !== null])>{{ $row['away'] }}</span>
                                </span>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            {{-- Ranking sezonu: 3 pkt za wygraną, 1 za remis; podium wyróżnione --}}
            @if ($this->ranking !== [])
                <section class="overflow-hidden rounded-2xl border border-ui-line bg-ui-surface">
                    <header class="comp-banner flex items-center justify-between gap-2 px-4 py-3" style="{{ $purple }}">
                        <h3 class="relative z-10 font-display text-lg font-semibold uppercase">{{ __('Friendlies ranking') }}</h3>
                        <a href="{{ \App\Models\Season::current() ? route('results', ['season_slug' => 'sezon-' . \App\Models\Season::current()->number, 'competition_slug' => 'sparingi']) : route('friendlies.table') }}" wire:navigate class="relative z-10 text-xs font-semibold underline-offset-2 opacity-90 hover:underline">{{ __('Full table') }}</a>
                    </header>
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="text-[11px] uppercase tracking-wider text-ui-muted">
                                <tr class="border-b border-ui-line">
                                    {{-- Miejsce i drużyna stoją w miejscu przy przewijaniu w bok (24.12.2026) --}}
                                    <th class="pin-cell sticky start-0 z-10 w-10 min-w-10 max-w-10 py-2 ps-3 pe-1 text-start">#</th>
                                    <th class="pin-cell award-sticky sticky start-10 z-10 py-2 pe-2 text-start max-md:max-w-44">{{ __('Team') }}</th>
                                    <th class="w-10 px-1.5 py-2 text-center">{{ __('Pl') }}</th>
                                    <th class="w-20 px-1.5 py-2 text-center">{{ __('W–D–L') }}</th>
                                    <th class="w-16 px-1.5 py-2 text-center">{{ __('Goals') }}</th>
                                    <th class="w-14 py-2 pe-4 text-end">{{ __('Pts') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-ui-line">
                                @foreach ($this->ranking as $i => $row)
                                    @php $own = $row['user']->id === $me->id; @endphp
                                    <tr wire:key="rank-{{ $row['user']->id }}" @class(['bg-amber-50 font-bold dark:bg-amber-500/10' => $own])>
                                        <td @class(['pin-cell sticky start-0 z-10 w-10 min-w-10 max-w-10 py-2 ps-3 pe-1', 'pin-mine shadow-[inset_4px_0_0_#f59e0b]' => $own])>
                                            <span @class(['inline-grid size-6 place-items-center rounded-full text-xs font-bold tabular-nums', 'bg-amber-400 text-amber-950' => $i === 0, 'bg-zinc-300 text-zinc-800' => $i === 1, 'bg-orange-300 text-orange-950' => $i === 2, 'text-ui-muted' => $i > 2])>{{ $i + 1 }}</span>
                                        </td>
                                        <td @class(['pin-cell award-sticky sticky start-10 z-10 max-w-[12rem] py-2 pe-2 max-md:max-w-44', 'pin-mine' => $own])>
                                            <a href="{{ route('team.show', $row['user']) }}" wire:navigate class="flex min-w-0 items-center gap-2 hover:underline">
                                                <x-crest :team="$row['user']" :size="20" />
                                                <span class="truncate">{{ Friendlies::teamName($row['user']) }}</span>
                                            </a>
                                        </td>
                                        <td class="px-1.5 py-2 text-center tabular-nums">{{ $row['played'] }}</td>
                                        <td class="whitespace-nowrap px-1.5 py-2 text-center tabular-nums text-ui-muted">{{ $row['won'] }}–{{ $row['drawn'] }}–{{ $row['lost'] }}</td>
                                        <td class="whitespace-nowrap px-1.5 py-2 text-center tabular-nums text-ui-muted">{{ $row['for'] }}:{{ $row['against'] }}</td>
                                        <td class="py-2 pe-4 text-end">
                                            <span class="comp-chip inline-grid min-w-8 place-items-center rounded-md px-1.5 py-0.5 text-xs font-bold tabular-nums" style="{{ $purple }}">{{ $row['points'] }}</span>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>
            @endif
        </div>
    @endif

    {{-- Wyniki i rewanże --}}
    @if ($this->played->isNotEmpty())
        <x-ui.section-title>{{ __('Results') }}</x-ui.section-title>
        <x-ui.card class="divide-y divide-ui-line">
            @foreach ($this->played as $friendly)
                @php
                    [$mine, $theirs] = $friendly->scoreFor($me->id) ?? [0, 0];
                    $rival = $friendly->rivalOf($me->id);
                @endphp
                <div class="flex items-center gap-3 py-2.5" wire:key="p-{{ $friendly->id }}">
                    <x-ui.chip :variant="$mine > $theirs ? 'good' : ($mine < $theirs ? 'bad' : 'default')">{{ $mine }}:{{ $theirs }}</x-ui.chip>
                    <div class="min-w-0 flex-1">
                        <p class="truncate font-semibold">{{ $friendly->rivalName($me->id) }}</p>
                        <p class="text-xs text-ui-muted">{{ __('Matchday :number', ['number' => $friendly->matchday?->number]) }}</p>
                    </div>
                    <button type="button" wire:click="showStory({{ $friendly->id }})" class="grid size-9 place-items-center rounded-xl text-ui-muted hover:bg-ui-raised hover:text-ui-ink" aria-label="{{ __('Show off the result') }}">
                        <x-ui.icon name="share" variant="mini" class="size-5" />
                    </button>
                    @if ($rival && ! $this->blocker && ! $active->contains(fn ($f) => $f->rivalOf($me->id)?->id === $rival->id))
                        <x-ui.button size="sm" variant="ghost" class="w-auto" wire:click="rematch({{ $friendly->id }})">{{ __('Rematch') }}</x-ui.button>
                    @endif
                </div>
            @endforeach
        </x-ui.card>
    @endif

    {{-- Grafika wyniku sparingu do relacji --}}
    <x-ui.modal name="friendly-story" class="w-full md:w-[26rem]">
        <div class="space-y-4">
            <x-ui.heading size="lg">{{ __('Show off the result') }}</x-ui.heading>
            <x-ui.text>{{ __('Tap the share icon on the graphic to post it in a story or send it to friends.') }}</x-ui.text>
            @if ($storyFriendly = $this->storyFriendly)
                <x-friendly-story :friendly="$storyFriendly" :user-id="$me->id" wire:key="fstory-{{ $storyFriendly->id }}" />
            @endif
        </div>
    </x-ui.modal>
</div>
