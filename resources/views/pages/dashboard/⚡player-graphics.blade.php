<?php

use App\Enums\MatchdayStatus;
use App\Models\LechPlayer;
use App\Models\Matchday;
use App\Support\PlayerGraphics;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Grafiki zawodników do mediów społecznościowych (Panel → Grafiki zawodników, 03.12.2026, App\Support\PlayerGraphics).
 * Parametry w adresie: zakres (kolejka, sezon, wszystkie sezony), kolejka, pozycja, kryterium i zawodnik.
 * Bez zawodnika: ranking par drużyna + zawodnik („Najskuteczniejsi obrońcy kolejki”); z zawodnikiem: kto ma go najlepszego.
 * Zestawy (pack) dla galerii w panelu mediów: „matchday” (gwiazdy ostatniej kolejki), „season” (to samo dla sezonu)
 * i „all” (dla wszystkich sezonów, 14.12.2026),
 * kilka grafik z jednego wczytania strony. Obrazki robi przycisk udostępniania (pobranie, publikacja, planowanie).
 */
new class extends Component
{
    #[Url(except: 'matchday')]
    public string $scope = 'matchday';

    #[Url(as: 'matchday', except: 0)]
    public int $matchdayId = 0;

    #[Url(except: '')]
    public string $position = '';

    #[Url(except: 'contribution')]
    public string $by = 'contribution';

    #[Url(except: 0)]
    public int $player = 0;

    #[Url(except: '')]
    public string $pack = '';

    public function mount(): void
    {
        $this->normalize();
    }

    public function updated(): void
    {
        $this->normalize();
    }

    private function normalize(): void
    {
        $this->scope = in_array($this->scope, PlayerGraphics::SCOPES, true) ? $this->scope : 'matchday';
        $this->by = in_array($this->by, PlayerGraphics::CRITERIA, true) ? $this->by : 'contribution';
        $this->position = array_key_exists($this->position, PlayerGraphics::positions()) ? $this->position : '';
        $this->pack = in_array($this->pack, ['matchday', 'season', 'all'], true) ? $this->pack : '';
    }

    public function render(): View
    {
        return $this->view()->title(__('Player graphics'));
    }

    /** Rozegrane kolejki do wyboru (najnowsze najpierw). */
    #[Computed]
    public function matchdays()
    {
        return Matchday::with('season')->where('matchdays.status', MatchdayStatus::Played->value)
            ->join('seasons', 'seasons.id', '=', 'matchdays.season_id')
            ->orderByDesc('seasons.number')->orderByDesc('matchdays.number')
            ->select('matchdays.*')->limit(40)->get();
    }

    #[Computed]
    public function matchday(): ?Matchday
    {
        return ($this->matchdayId ? $this->matchdays->firstWhere('id', $this->matchdayId) : null) ?? $this->matchdays->first();
    }

    /** Zawodnicy z liczbami w grze (do wyboru), według pozycji i numeru. */
    #[Computed]
    public function players()
    {
        $order = array_flip(\App\Enums\PlayerPosition::values());
        $ids = \Illuminate\Support\Facades\DB::table('star_stats')->where('season_id', 0)->distinct()->pluck('lech_player_id');

        return LechPlayer::whereIn('id', $ids)->get()
            ->sortBy(fn (LechPlayer $p) => [$order[$p->position->value] ?? 9, $p->number ?? 999, $p->name])->values();
    }

    /**
     * Grafiki do narysowania: z parametrów albo zestaw dla galerii.
     *
     * @return list<array{kind: string, scope: string, by: string, position: ?string, player: int}>
     */
    #[Computed]
    public function graphics(): array
    {
        $g = fn (string $kind, string $scope, string $by, ?string $position = null, int $player = 0) => compact('kind', 'scope', 'by', 'position', 'player');

        if ($this->pack === 'matchday') {
            $list = [$g('ranking', 'matchday', 'contribution')];
            foreach (array_keys(PlayerGraphics::positions()) as $position) {
                $list[] = $g('ranking', 'matchday', 'contribution', $position);
            }
            // 11.12.2026: „Gdzie zagrał najlepiej?” w tej kolejce i „Gdzie gra najlepiej?” od początku gry (wszystkie sezony).
            foreach (PlayerGraphics::standouts($this->matchday, 'contribution', 3) as $id) {
                $list[] = $g('player', 'matchday', 'contribution', null, $id);
                $list[] = $g('player', 'all', 'contribution', null, $id);
            }
            $list[] = $g('teams', 'matchday', 'experience');
            $list[] = $g('ranking', 'matchday', 'scored');

            return $list;
        }
        if (in_array($this->pack, ['season', 'all'], true)) {
            // 14.12.2026: te same grafiki co po kolejce (ranking, pozycje, wyróżnieni zawodnicy, drużyny), tylko dla sezonu
            // albo wszystkich sezonów, oraz rankingi pozostałych kryteriów.
            $scope = $this->pack;
            $list = [$g('ranking', $scope, 'contribution')];
            foreach (array_keys(PlayerGraphics::positions()) as $position) {
                $list[] = $g('ranking', $scope, 'contribution', $position);
            }
            foreach (PlayerGraphics::standouts($this->matchday, 'contribution', 3, $scope) as $id) {
                $list[] = $g('player', $scope, 'contribution', null, $id);
            }
            $list[] = $g('teams', $scope, 'experience');
            // Gole w grze (gole + asysty, 14.12.2026): w grze asysta też daje gola.
            foreach (['experience', 'scored', 'clean_sheets'] as $by) {
                $list[] = $g('ranking', $scope, $by);
            }

            return $list;
        }

        $kind = match (true) {
            $this->player > 0 => 'player',
            // -1: ranking drużyn (suma kryterium całej kadry Lecha) zamiast par drużyna + zawodnik (07.12.2026).
            $this->player === -1 => 'teams',
            default => 'ranking',
        };

        return [$g($kind, $this->scope, $this->by, $this->position ?: null, $this->player)];
    }
}; ?>

@php
    $md = $this->matchday;
    $site = parse_url((string) config('app.url'), PHP_URL_HOST) ?: config('app.name');
    $hashtag = config('club.hashtag') ? '#' . config('club.hashtag') : '';
    $criteria = PlayerGraphics::criteria();
    $units = PlayerGraphics::units();
    $positions = PlayerGraphics::positions();
    $fmt = fn ($v) => PlayerGraphics::format((float) $v);
    $scopes = ['matchday' => __('Matchday'), 'season' => __('Current season'), 'all' => __('All seasons')];
    $frames = ['pg-gold', 'pg-silver', 'pg-bronze'];
    $select = 'w-full rounded-lg border border-ui-line bg-ui-surface px-3 py-2 text-sm';
@endphp

<div class="flex w-full flex-col gap-6">
    <x-admin-graphics-tabs />
    <x-admin-hero :title="__('Player graphics')" icon="star"
        :subtitle="__('Cards of the best players in the game: one row is a team and its player. Choose the range, position and criterion, or one player to see where he plays best.')" />

    <x-ui.card class="space-y-4">
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-5">
            <label class="space-y-1 text-sm">
                <span class="font-semibold">{{ __('Range') }}</span>
                <select wire:model.live="scope" class="{{ $select }}">
                    @foreach ($scopes as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="space-y-1 text-sm">
                <span class="font-semibold">{{ __('Matchday') }}</span>
                <select wire:model.live="matchdayId" class="{{ $select }}" @disabled($scope !== 'matchday' && $pack !== 'matchday')>
                    <option value="0">{{ __('Last played') }}</option>
                    @foreach ($this->matchdays as $option)
                        <option value="{{ $option->id }}">{{ __('Season :n', ['n' => $option->season?->number]) }} · {{ __('Matchday :n', ['n' => $option->number]) }}{{ $option->opponent ? ' · ' . $option->opponent : '' }}</option>
                    @endforeach
                </select>
            </label>
            <label class="space-y-1 text-sm">
                <span class="font-semibold">{{ __('Criterion') }}</span>
                <select wire:model.live="by" class="{{ $select }}">
                    @foreach ($criteria as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="space-y-1 text-sm">
                <span class="font-semibold">{{ __('Position') }}</span>
                <select wire:model.live="position" class="{{ $select }}" @disabled($player > 0)>
                    <option value="">{{ __('Everyone') }}</option>
                    @foreach ($positions as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="space-y-1 text-sm">
                <span class="font-semibold">{{ __('Footballer') }}</span>
                <select wire:model.live="player" class="{{ $select }}">
                    <option value="0">{{ __('Ranking of all') }}</option>
                    <option value="-1">{{ __('Ranking of teams (whole squad)') }}</option>
                    @foreach ($this->players as $option)
                        <option value="{{ $option->id }}">{{ $option->number ? $option->number . '. ' : '' }}{{ $option->name }}</option>
                    @endforeach
                </select>
            </label>
        </div>
        <div class="flex flex-wrap items-center gap-2 text-sm">
            <span class="text-ui-muted">{{ __('Sets for the gallery:') }}</span>
            @foreach (['' => __('My parameters'), 'matchday' => __('Stars of the matchday'), 'season' => __('Season rankings'), 'all' => __('All-time rankings')] as $key => $label)
                <button type="button" wire:click="$set('pack', '{{ $key }}')"
                    class="{{ $pack === $key ? 'bg-(--club-primary) text-white' : 'border border-ui-line hover:bg-ui-raised' }} rounded-full px-3 py-1 font-semibold">{{ $label }}</button>
            @endforeach
        </div>
    </x-ui.card>

    <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-3">
        @foreach ($this->graphics as $i => $graphic)
            @php
                $scopeLabel = PlayerGraphics::scopeLabel($graphic['scope'], $md);
                $unit = $units[$graphic['by']];
                if ($graphic['kind'] === 'player') {
                    $star = PlayerGraphics::player($graphic['player']);
                    $rows = $star ? PlayerGraphics::rows($graphic['scope'], $md, $graphic['by'], null, $star->id, PlayerGraphics::OWNERS + 1) : [];
                    $owners = $star ? PlayerGraphics::owners($graphic['scope'], $md, $star->id) : 0;
                    // Jedna kolejka: „gdzie zagrał”, sezon i cała gra: „gdzie gra” (11.12.2026).
                    $played = $graphic['scope'] === 'matchday';
                    $title = $star ? __($played ? ':name: where did he play best?' : ':name: where does he play best?', ['name' => $star->name]) . ' · ' . $scopeLabel : '';
                    $text = $rows ? __($played ? ':name: where did he play best? :list.' : ':name: where does he play best? :list.', ['name' => $star->name, 'list' => collect($rows)->map(fn ($r, $k) => ($k + 1) . '. ' . $r['club'] . ' ' . $fmt($r['value']))->implode(', ')]) : '';
                } elseif ($graphic['kind'] === 'teams') {
                    // Drużyny: suma kryterium całej kadry; w kartach i na liście nazwa drużyny, pod nią zawodnicy i występy.
                    $rows = array_map(fn ($r) => $r + ['name' => $r['club'], 'number' => null, 'position' => null,
                        'club' => trans_choice(':count footballer|:count footballers', $r['players']) . ' · ' . $units['fielded'] . ' ' . $r['fielded']],
                        PlayerGraphics::teams($graphic['scope'], $md, $graphic['by'], $graphic['position']));
                    $eyebrow = $graphic['position'] ? __('Teams') . ' · ' . $positions[$graphic['position']] : __('Teams');
                    $title = $eyebrow . ': ' . mb_strtolower($criteria[$graphic['by']]) . ' · ' . $scopeLabel;
                    $text = $rows ? $title . ': ' . collect($rows)->map(fn ($r, $k) => ($k + 1) . '. ' . $r['name'] . ' ' . $fmt($r['value']))->implode(', ') . '.' : '';
                } else {
                    $rows = PlayerGraphics::rows($graphic['scope'], $md, $graphic['by'], $graphic['position']);
                    $eyebrow = $graphic['position'] ? $positions[$graphic['position']] : __('Stars of the game');
                    $title = $eyebrow . ': ' . mb_strtolower($criteria[$graphic['by']]) . ' · ' . $scopeLabel;
                    $text = $rows ? $title . ': ' . collect($rows)->map(fn ($r, $k) => ($k + 1) . '. ' . $r['name'] . ' (' . $r['club'] . ') ' . $fmt($r['value']))->implode(', ') . '.' : '';
                }
            @endphp

            @if ($rows === [])
                <x-ui.card wire:key="pg-{{ $i }}-{{ md5(json_encode($graphic)) }}">
                    <x-ui.text>{{ $graphic['kind'] === 'player' ? __('This player has no numbers in the chosen range.') : ($graphic['kind'] === 'teams' ? __('No teams with numbers for this criterion in the chosen range.') : __('No players with numbers for this criterion in the chosen range.')) }}</x-ui.text>
                </x-ui.card>
            @else
                <div class="flex flex-col gap-2 rounded-xl border border-ui-line bg-ui-surface p-3" wire:key="pg-{{ $i }}-{{ md5(json_encode($graphic)) }}">
                    <div class="text-sm font-semibold">{{ $title }}</div>
                    @if ($graphic['kind'] === 'player')
                        <x-player-graphic class="rounded-lg" :data-share-text="$text" :star="$star" :rows="$rows" :owners="$owners" :by="$graphic['by']" :scope="$scopeLabel" :played="$played">
                            <div class="absolute right-2 bottom-14" data-share-hide>
                                <x-share-image :title="$title" class="bg-black/40 text-white" />
                            </div>
                        </x-player-graphic>
                    @else
                    <div class="pg rounded-lg" data-share-target data-share-size="1080" data-share-text="{{ $text }}">
                        <div class="pg-head">
                            <span class="pg-tag">{{ $scopeLabel }}</span>
                            <x-app-logo-icon class="pg-logo" />
                        </div>
                            <div class="pg-title">
                                <div class="pg-eyebrow">{{ $eyebrow }}</div>
                                <div class="pg-poster {{ mb_strlen($criteria[$graphic['by']]) > 16 ? 'pg-long' : '' }}">{{ $criteria[$graphic['by']] }}</div>
                            </div>
                            <div class="pg-cards">
                                @foreach ([1, 0, 2] as $place)
                                    @if ($row = $rows[$place] ?? null)
                                        <div class="pg-card {{ $frames[$place] }}">
                                            <div class="pg-card-in">
                                                <div class="pg-poster pg-rank">{{ $place + 1 }}</div>
                                                <x-crest :user-id="$row['user_id'] ?? null" :size="44" class="mt-[0.8cqw] [&>svg]:h-auto [&>svg]:w-[5cqw]" />
                                                @if ($row['position'])
                                                    <div class="pg-no">{{ $row['number'] ? __('No. :n', ['n' => $row['number']]) . ' · ' : '' }}{{ $row['position']->short() }}</div>
                                                @endif
                                                <div class="pg-poster pg-name">{{ $row['name'] }}</div>
                                                <div class="pg-club">{{ $row['club'] }}</div>
                                                <div class="pg-poster pg-value">{{ $fmt($row['value']) }} <span class="pg-unit">{{ $unit }}</span></div>
                                            </div>
                                        </div>
                                    @endif
                                @endforeach
                            </div>
                            <div class="pg-list">
                                @foreach (array_slice($rows, 3) as $k => $row)
                                    <div class="pg-row">
                                        <span class="pg-poster pg-rank">{{ $k + 4 }}</span>
                                        <x-crest :user-id="$row['user_id'] ?? null" :size="26" class="[&>svg]:h-auto [&>svg]:w-[4cqw]" />
                                        <span class="pg-row-text"><b>{{ $row['name'] }}</b><span>{{ $row['club'] }}</span></span>
                                        <span class="pg-poster pg-value">{{ $fmt($row['value']) }}</span>
                                    </div>
                                @endforeach
                            </div>

                        <div class="pg-foot">
                            <span>{{ $hashtag }}</span>
                            <span class="pg-site">{{ $site }}</span>
                        </div>
                        <div class="absolute right-2 bottom-14" data-share-hide>
                            <x-share-image :title="$title" class="bg-black/40 text-white" />
                        </div>
                    </div>
                    @endif
                    @if (filled($text))
                        <button type="button" class="rounded-md border border-ui-line px-2 py-1.5 text-xs hover:bg-ui-raised"
                            x-data="{ done: false }"
                            @click="navigator.clipboard.writeText({{ \Illuminate\Support\Js::from($text . ' ' . $hashtag . ' ' . $site) }}).then(() => { done = true; setTimeout(() => done = false, 2000) })">
                            <span x-show="!done">{{ __('Copy the post text') }}</span>
                            <span x-show="done" x-cloak>{{ __('Copied') }}</span>
                        </button>
                    @endif
                </div>
            @endif
        @endforeach
    </div>
</div>
