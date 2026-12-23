<?php

use App\Enums\MatchdayStatus;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\User;
use App\Support\Players;
use App\Support\Push;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Statystyki powiadomień (30.11.2026, tylko Admin): ilu graczy ma push w przeglądarce, które rodzaje push mają włączone,
 * ustawienia maili (przypomnienie przed kolejką, podsumowanie i jego kanał) oraz skuteczność maila z podsumowaniem:
 * ile poszło i ile osób kliknęło przycisk w mailu w każdej kolejce (recap_clicks). Od 2.4.121 także skuteczność
 * przypomnień o braku typu: ilu graczy otypowało kolejkę po pushu „dzień przed”, „ostatni dzwonek” i po mailu.
 */
new class extends Component {
    public function render(): View
    {
        return $this->view()->title(__('Notification statistics'));
    }

    /**
     * Gracze z ustawieniami powiadomień (bez zablokowanych kont).
     *
     * @return \Illuminate\Support\Collection<int, User>
     */
    #[Computed]
    public function players()
    {
        return Players::eligible()->get(['id', 'email_verified_at', 'push_prefs', 'email_reminder_hours', 'email_recap']);
    }

    /** Id graczy z co najmniej jedną subskrypcją push. @return array<int, int> */
    #[Computed]
    public function subscribed(): array
    {
        return DB::table('push_subscriptions')->where('subscribable_type', (new User)->getMorphClass())
            ->distinct()->pluck('subscribable_id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return array<string, int> */
    #[Computed]
    public function totals(): array
    {
        $players = $this->players;
        $subscribed = array_flip($this->subscribed);

        return [
            'players' => $players->count(),
            'push' => $players->filter(fn (User $u) => isset($subscribed[$u->id]))->count(),
            'devices' => DB::table('push_subscriptions')->where('subscribable_type', (new User)->getMorphClass())->count(),
            'verified' => $players->whereNotNull('email_verified_at')->count(),
            'recap' => $players->whereNotNull('email_verified_at')->where('email_recap', true)->count(),
            'eve' => $players->whereNotNull('email_verified_at')->where('email_reminder_hours', '>', 0)->count(),
        ];
    }

    /** Rodzaje push: ilu graczy z subskrypcją ma dany rodzaj włączony. @return array<string, int> */
    #[Computed]
    public function kinds(): array
    {
        $subscribed = array_flip($this->subscribed);
        $withPush = $this->players->filter(fn (User $u) => isset($subscribed[$u->id]));
        $out = [];
        foreach (Push::KINDS as $kind) {
            $out[$kind] = $withPush->filter(fn (User $u) => $u->wantsPush($kind))->count();
        }

        return $out;
    }

    /** Kanał podsumowania kolejki (mail tylko z potwierdzonym adresem, push tylko z subskrypcją). @return array<string, int> */
    #[Computed]
    public function channels(): array
    {
        $subscribed = array_flip($this->subscribed);
        $out = ['both' => 0, 'email' => 0, 'push' => 0, 'none' => 0];
        foreach ($this->players as $user) {
            $email = $user->email_verified_at !== null && (bool) $user->email_recap;
            $push = isset($subscribed[$user->id]) && $user->wantsPush('results');
            $out[$email ? ($push ? 'both' : 'email') : ($push ? 'push' : 'none')]++;
        }

        return $out;
    }

    /** Przypomnienie mailem przed kolejką: godziny => gracze (0 = wyłączone). @return array<int, int> */
    #[Computed]
    public function eveHours(): array
    {
        return $this->players->whereNotNull('email_verified_at')->countBy(fn (User $u) => (int) $u->email_reminder_hours)->sortKeysDesc()->all();
    }

    /**
     * Przypomnienia o braku typu w kolejkach bieżącego sezonu (2.4.121): ilu graczy je dostało i ilu potem otypowało
     * przed pierwszym gwizdkiem (tips.created_at po wysyłce). Push z matchday_push_reminders, mail z matchday_email_reminders
     * (bez maili o brakach w składzie do graczy, którzy mieli już typ).
     *
     * @return array<int, array{number: int, opponent: string, eve: array{sent: int, tipped: int}, reminder: array{sent: int, tipped: int}, email: array{sent: int, tipped: int}}>
     */
    #[Computed]
    public function reminders(): array
    {
        $season = Season::current() ?? Season::orderByDesc('number')->first();
        $matchdays = Matchday::where('season_id', $season?->id ?? 0)->orderByDesc('number')->get(['id', 'number', 'opponent', 'kickoff_at']);
        $ids = $matchdays->pluck('id');

        $push = DB::table('matchday_push_reminders')->whereIn('matchday_id', $ids)->get(['matchday_id', 'user_id', 'kind', 'sent_at']);
        $email = DB::table('matchday_email_reminders')->whereIn('matchday_id', $ids)->get(['matchday_id', 'user_id', 'sent_at']);
        if ($push->isEmpty() && $email->isEmpty()) {
            return [];
        }

        // Chwila typu gracza w kolejce (jeden typ na kolejkę).
        $tips = [];
        foreach (DB::table('tips')->whereIn('matchday_id', $ids)->get(['matchday_id', 'user_id', 'created_at']) as $tip) {
            $tips[$tip->matchday_id][$tip->user_id] = $tip->created_at;
        }

        $empty = ['sent' => 0, 'tipped' => 0];
        $out = [];
        foreach ($matchdays as $md) {
            $row = ['number' => (int) $md->number, 'opponent' => (string) $md->opponent, 'eve' => $empty, 'reminder' => $empty, 'email' => $empty];
            $kickoff = $md->kickoff_at;
            $count = function (string $kind, object $sent) use (&$row, $tips, $md, $kickoff) {
                $at = $tips[$md->id][$sent->user_id] ?? null;
                // Mail do gracza, który miał już typ (braki w składzie lub pytaniach), nie jest przypomnieniem o typie.
                if ($kind === 'email' && $at !== null && $at <= $sent->sent_at) {
                    return;
                }
                $row[$kind]['sent']++;
                if ($at !== null && $at > $sent->sent_at && ($kickoff === null || Carbon::parse($at)->lte($kickoff))) {
                    $row[$kind]['tipped']++;
                }
            };
            foreach ($push->where('matchday_id', $md->id) as $sent) {
                if (isset($row[$sent->kind])) {
                    $count($sent->kind, $sent);
                }
            }
            foreach ($email->where('matchday_id', $md->id) as $sent) {
                $count('email', $sent);
            }
            if ($row['eve']['sent'] + $row['reminder']['sent'] + $row['email']['sent'] > 0) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * Mail z podsumowaniem w kolejkach bieżącego sezonu: wysłane, kliknięcia, odsetek.
     *
     * @return array<int, array{number: int, opponent: string, sent_at: ?string, sent: ?int, clicks: int, percent: ?int}>
     */
    #[Computed]
    public function recaps(): array
    {
        $season = Season::current() ?? Season::orderByDesc('number')->first();
        $matchdays = Matchday::where('season_id', $season?->id ?? 0)->where('status', MatchdayStatus::Played->value)
            ->orderByDesc('number')->get(['id', 'number', 'opponent', 'recap_email_at', 'recap_sent']);
        $clicks = DB::table('recap_clicks')->whereIn('matchday_id', $matchdays->pluck('id'))
            ->groupBy('matchday_id')->selectRaw('matchday_id, COUNT(*) as n')->pluck('n', 'matchday_id');

        return $matchdays->map(function (Matchday $md) use ($clicks) {
            $sent = $md->recap_sent !== null ? (int) $md->recap_sent : null;
            $count = (int) ($clicks[$md->id] ?? 0);

            return [
                'number' => (int) $md->number,
                'opponent' => (string) $md->opponent,
                'sent_at' => $md->recap_email_at?->translatedFormat('j.m H:i'),
                'sent' => $sent,
                'clicks' => $count,
                'percent' => $sent ? (int) round($count * 100 / $sent) : null,
            ];
        })->all();
    }
}; ?>

@php
    $t = $this->totals;
    $pct = fn (int $part, int $whole) => $whole > 0 ? (int) round($part * 100 / $whole) : 0;
    $kindLabels = [
        'open' => __('Tipping is open'), 'eve' => __('Day before the match'), 'reminder' => __('Last call'), 'lineup' => __('Squad and questions'),
        'results' => __('Results and points'), 'rival' => __('Your rival has tipped'), 'friendly' => __('Friendlies'),
    ];
    $channelLabels = ['both' => __('Email and push'), 'email' => __('Email'), 'push' => __('Push'), 'none' => __('Nothing')];
@endphp

<div class="flex w-full flex-col gap-6">
    <x-admin-hero :title="__('Notification statistics')" icon="bell" :subtitle="__('Who gets push notifications and emails, which kinds are on and how many players use the button in the matchday summary.')">
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <x-admin-hero-stat :label="__('Players')" :value="$t['players']" />
            <x-admin-hero-stat :label="__('With push')" :value="$t['push']" :percent="$t['players'] ? $t['push'] * 100 / $t['players'] : 0" tone="good" />
            <x-admin-hero-stat :label="__('Push devices')" :value="$t['devices']" />
            <x-admin-hero-stat :label="__('Confirmed email')" :value="$t['verified']" :percent="$t['players'] ? $t['verified'] * 100 / $t['players'] : 0" />
        </div>
    </x-admin-hero>

    <div class="grid grid-cols-2 gap-3">
        <x-ui.stat :value="$t['recap']" :label="__('Summary by email')" />
        <x-ui.stat :value="$t['eve']" :label="__('Email reminder before the match')" />
    </div>

    <div class="grid gap-4 lg:grid-cols-3">
        {{-- Rodzaje push u graczy z subskrypcją --}}
        <x-ui.card class="space-y-3">
            <x-ui.heading>{{ __('Push kinds') }}</x-ui.heading>
            <x-ui.text size="sm">{{ __('Of :count players with push.', ['count' => $t['push']]) }}</x-ui.text>
            @foreach ($this->kinds as $kind => $count)
                <div wire:key="kind-{{ $kind }}" class="text-sm">
                    <div class="flex justify-between gap-2"><span>{{ $kindLabels[$kind] ?? $kind }}</span><b class="tabular-nums">{{ $count }} · {{ $pct($count, $t['push']) }}%</b></div>
                    <div class="mt-1 h-1.5 rounded-full bg-ui-raised"><div class="h-1.5 rounded-full bg-club" style="width: {{ $pct($count, $t['push']) }}%"></div></div>
                </div>
            @endforeach
        </x-ui.card>

        {{-- Kanał podsumowania kolejki --}}
        <x-ui.card class="space-y-3">
            <x-ui.heading>{{ __('Matchday summary') }}</x-ui.heading>
            <x-ui.text size="sm">{{ __('How players get the summary (email needs a confirmed address, push a subscription).') }}</x-ui.text>
            @foreach ($this->channels as $channel => $count)
                <div wire:key="channel-{{ $channel }}" class="text-sm">
                    <div class="flex justify-between gap-2"><span>{{ $channelLabels[$channel] }}</span><b class="tabular-nums">{{ $count }} · {{ $pct($count, $t['players']) }}%</b></div>
                    <div class="mt-1 h-1.5 rounded-full bg-ui-raised"><div class="h-1.5 rounded-full {{ $channel === 'none' ? 'bg-ui-muted' : 'bg-club' }}" style="width: {{ $pct($count, $t['players']) }}%"></div></div>
                </div>
            @endforeach
        </x-ui.card>

        {{-- Przypomnienie mailem przed kolejką --}}
        <x-ui.card class="space-y-3">
            <x-ui.heading>{{ __('Email reminder') }}</x-ui.heading>
            <x-ui.text size="sm">{{ __('Of :count players with a confirmed email.', ['count' => $t['verified']]) }}</x-ui.text>
            @foreach ($this->eveHours as $hours => $count)
                <div wire:key="eve-{{ $hours }}" class="flex justify-between gap-2 text-sm">
                    <span>{{ $hours > 0 ? trans_choice(':count hour before the match|:count hours before the match', $hours) : __('Do not send') }}</span>
                    <b class="tabular-nums">{{ $count }} · {{ $pct($count, $t['verified']) }}%</b>
                </div>
            @endforeach
        </x-ui.card>
    </div>

    {{-- Przypomnienia o braku typu: ilu dostało i ilu potem otypowało (2.4.121) --}}
    <x-ui.card class="space-y-3">
        <x-ui.heading>{{ __('Tip reminders and tips') }}</x-ui.heading>
        <x-ui.text size="sm">{{ __('Players without a tip who got a reminder, and how many of them tipped after it, before kick-off. Push is counted from version 2.4.121.') }}</x-ui.text>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-[11px] font-bold uppercase tracking-wider text-ui-muted">
                    <tr>
                        <th class="py-2 pe-2 text-left">{{ __('Matchday') }}</th>
                        <th class="px-2 py-2 text-right">{{ __('Day before the match') }}</th>
                        <th class="px-2 py-2 text-right">{{ __('Last call') }}</th>
                        <th class="py-2 ps-2 text-right">{{ __('Email reminder') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-ui-line">
                    @forelse ($this->reminders as $row)
                        <tr wire:key="reminder-{{ $row['number'] }}">
                            <td class="py-2 pe-2"><span class="me-1 inline-grid h-6 min-w-6 place-items-center rounded-md bg-ui-raised px-1 text-xs font-bold tabular-nums text-ui-muted">{{ $row['number'] }}</span> {{ $row['opponent'] }}</td>
                            @foreach (['eve', 'reminder', 'email'] as $kind)
                                <td class="{{ $loop->last ? 'py-2 ps-2' : 'px-2 py-2' }} text-right tabular-nums">
                                    @if ($row[$kind]['sent'] === 0)
                                        <span class="text-ui-muted">—</span>
                                    @else
                                        <span title="{{ __(':tipped of :sent tipped after the reminder', ['tipped' => $row[$kind]['tipped'], 'sent' => $row[$kind]['sent']]) }}">{{ $row[$kind]['tipped'] }}/{{ $row[$kind]['sent'] }}</span>
                                        <b class="ms-1">{{ $pct($row[$kind]['tipped'], $row[$kind]['sent']) }}%</b>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="4" class="py-6 text-center text-ui-muted">{{ __('No reminders sent yet.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-ui.card>

    {{-- Mail z podsumowaniem: wysłane i kliknięcia w kolejkach --}}
    <x-ui.card class="space-y-3">
        <x-ui.heading>{{ __('Summary emails and clicks') }}</x-ui.heading>
        <x-ui.text size="sm">{{ __('A click is counted once per player and matchday, when the player opens the game with the button in the email.') }}</x-ui.text>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-[11px] font-bold uppercase tracking-wider text-ui-muted">
                    <tr>
                        <th class="py-2 pe-2 text-left">{{ __('Matchday') }}</th>
                        <th class="px-2 py-2 text-left">{{ __('Sent') }}</th>
                        <th class="px-2 py-2 text-right">{{ __('Emails') }}</th>
                        <th class="px-2 py-2 text-right">{{ __('Clicks') }}</th>
                        <th class="py-2 ps-2 text-right">%</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-ui-line">
                    @forelse ($this->recaps as $row)
                        <tr wire:key="recap-{{ $row['number'] }}">
                            <td class="py-2 pe-2"><span class="me-1 inline-grid h-6 min-w-6 place-items-center rounded-md bg-ui-raised px-1 text-xs font-bold tabular-nums text-ui-muted">{{ $row['number'] }}</span> {{ $row['opponent'] }}</td>
                            <td class="px-2 py-2 text-ui-muted">{{ $row['sent_at'] ?? '—' }}</td>
                            <td class="px-2 py-2 text-right tabular-nums">{{ $row['sent'] ?? '—' }}</td>
                            <td class="px-2 py-2 text-right tabular-nums">{{ $row['clicks'] }}</td>
                            <td class="py-2 ps-2 text-right">
                                {{-- Pasek skuteczności maila (14.12.2026) --}}
                                @if ($row['percent'] === null)
                                    <span class="text-ui-muted">—</span>
                                @else
                                    <div class="ms-auto flex w-32 items-center gap-2">
                                        <div class="h-1.5 flex-1 overflow-hidden rounded-full bg-ui-raised">
                                            <div class="h-full rounded-full bg-club" style="width: {{ min(100, max(0, (float) $row['percent'])) }}%"></div>
                                        </div>
                                        <span class="w-10 font-bold tabular-nums">{{ $row['percent'] }}%</span>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="py-6 text-center text-ui-muted">{{ __('No settled matchdays yet.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-ui.card>
</div>
