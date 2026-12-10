<?php

namespace App\Support;

use App\Enums\CompetitionType;
use App\Enums\MatchdayStatus;
use App\Models\Competition;
use App\Models\CompetitionEntry;
use App\Models\DesignatedPlayer;
use App\Models\Fixture;
use App\Models\Friendly;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\TeamScore;
use App\Models\Tip;
use App\Models\User;
use App\Notifications\MatchdayRecap;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;
use Throwable;

/**
 * Mail z podsumowaniem kolejki (28.11.2026), rano po meczu (SEND_HOUR dnia po pierwszym gwizdku): wynik Lecha,
 * typ i punkty gracza, jego mecz ligowy, miejsce w tabeli, sparing i następna kolejka z przyciskiem do typowania.
 * Do graczy z listy sezonu z potwierdzonym adresem i prawem gry, którzy nie wyłączyli maila (users.email_recap).
 * Raz na kolejkę (matchdays.recap_email_at), z harmonogramu co 5 minut; kolejki starsze niż MAX_DAYS dni po meczu
 * już nie (np. pierwsze uruchomienie po wdrożeniu nie wysyła zaległych podsumowań).
 * 30.11.2026: tabela wszystkich rozgrywek gracza w kolejce (rozgrywki · Ty · wynik · rywal), kto ze składu punktował,
 * przypomnienie o pustym składzie, moduł do wyłączenia (Modules::RECAP_MAIL) i licznik kliknięć przycisku (recap_clicks).
 */
final class RecapMail
{
    public const SEND_HOUR = 9;

    public const MAX_DAYS = 3;

    public static function tick(): int
    {
        $season = Season::current();
        if (! $season || ! Modules::enabled(Modules::RECAP_MAIL)) {
            return 0;
        }

        $matchday = Matchday::where('season_id', $season->id)
            ->where('status', MatchdayStatus::Played->value)
            ->whereNull('recap_email_at')
            ->whereNotNull('lech_goals')
            ->whereNotNull('kickoff_at')
            ->where('kickoff_at', '>', now()->subDays(self::MAX_DAYS))
            ->orderByDesc('kickoff_at')
            ->first();

        if (! $matchday || ! $matchday->kickoff_at || now()->lt(self::sendAt($matchday))) {
            return 0;
        }

        $matchday->forceFill(['recap_email_at' => now()])->save();

        return self::send($matchday);
    }

    /** Pora wysyłki: rano dnia po meczu. */
    public static function sendAt(Matchday $matchday): CarbonInterface
    {
        return $matchday->kickoff_at->copy()->addDay()->setTime(self::SEND_HOUR, 0);
    }

    /** @return Collection<int, User> */
    public static function recipients(Matchday $matchday): Collection
    {
        return User::with('roles')
            ->whereIn('id', SeasonTeam::where('season_id', $matchday->season_id)->whereNotNull('user_id')->select('user_id'))
            ->whereNotNull('email_verified_at')
            ->where('email_recap', true)
            ->get()
            ->filter(fn (User $user) => Players::canPlay($user))
            ->values();
    }

    public static function send(Matchday $matchday): int
    {
        $users = self::recipients($matchday);
        $next = Matchday::where('season_id', $matchday->season_id)
            ->where('status', MatchdayStatus::Planned->value)
            ->where('is_draft', false)
            ->whereNotNull('kickoff_at')
            ->where('kickoff_at', '>', now())
            ->orderBy('kickoff_at')
            ->first();
        /** @var array<int, array<int, int>> $ranks */
        $ranks = [];

        foreach ($users as $user) {
            try {
                $recap = self::for($user, $matchday, $ranks);
                $user->notify((new MatchdayRecap($matchday, $recap, $next))->locale($user->locale ?: config('app.locale')));
            } catch (Throwable $e) {
                report($e);
            }
        }

        $matchday->forceFill(['recap_sent' => $users->count()])->save();

        return $users->count();
    }

    /**
     * Dorobek gracza w kolejce. $ranks to pamięć tabel (id rozgrywek => id wpisów od najlepszego), wspólna dla całej wysyłki.
     *
     * @param  array<int, array<int, int>>  $ranks
     *
     * @param-out array<int, array<int, int>>  $ranks
     *
     * @return array{tip: array{0: int, 1: int}|null, points: int, bonus: int, duel: array{mine: int, theirs: int, rival: string}|null, place: int|null, teams: int, league: string|null, friendly: array{mine: int, theirs: int, rival: string}|null, rows: array<int, array{competition: string, mine: int, theirs: int, rival: string}>, squad: array<int, array{name: string, goals: int, assists: int, clean: bool}>, empty: array<int, string>}
     */
    public static function for(User $user, Matchday $matchday, array &$ranks = []): array
    {
        $out = ['tip' => null, 'points' => 0, 'bonus' => 0, 'duel' => null, 'place' => null, 'teams' => 0, 'league' => null, 'friendly' => null,
            'rows' => [], 'squad' => [], 'empty' => []];

        $tip = Tip::where('matchday_id', $matchday->id)->where('user_id', $user->id)->first();
        if ($tip) {
            $out['tip'] = [(int) $tip->lech_goals, (int) $tip->opponent_goals];
        }

        $team = SeasonTeam::where('season_id', $matchday->season_id)->where('user_id', $user->id)->first();
        $entry = $team ? CompetitionEntry::with('competition')->where('season_team_id', $team->id)
            ->whereHas('competition', fn ($q) => $q->whereIn('type', [CompetitionType::League->value, CompetitionType::Swiss->value]))
            ->first() : null;

        $competition = $entry?->competition;
        if ($entry && $competition instanceof Competition) {
            $score = TeamScore::where('matchday_id', $matchday->id)->where('season_team_id', $team->id)
                ->where('score_set', CompetitionType::League->value)->first();
            if ($score) {
                $out['points'] = (int) $score->tip_points;
                $out['bonus'] = (int) $score->offense_bonus + (int) $score->defense_bonus;
            }

            $fixture = Fixture::where('competition_id', $competition->id)->where('round', $matchday->number)
                ->where(fn ($q) => $q->where('home_entry_id', $entry->id)->orWhere('away_entry_id', $entry->id))
                ->whereNotNull('home_goals')
                ->first();
            if ($fixture) {
                $home = $fixture->home_entry_id === $entry->id;
                $rival = CompetitionEntry::with('seasonTeam.user:id,name,team_name', 'seasonTeam.bot:id,name')
                    ->find($home ? $fixture->away_entry_id : $fixture->home_entry_id)?->seasonTeam;
                $rival = $rival instanceof SeasonTeam ? $rival : null;
                $out['duel'] = [
                    'mine' => (int) ($home ? $fixture->home_goals : $fixture->away_goals),
                    'theirs' => (int) ($home ? $fixture->away_goals : $fixture->home_goals),
                    'rival' => $rival ? (string) $rival->name : '',
                ];
            }

            $ranked = $ranks[$competition->id] ??= Standings::rankedEntryIds($competition);
            $index = array_search($entry->id, $ranked, true);
            $out['place'] = $index === false ? null : $index + 1;
            $out['teams'] = count($ranked);
            $out['league'] = $competition->name ?: $competition->type->label();
        }

        if ($team) {
            [$out['rows'], $sets] = self::rows($team, $matchday);
            [$out['squad'], $out['empty']] = self::squad($user, $matchday, $sets);
        }

        $friendly = Friendlies::on() ? Friendly::of($user->id)->with(['challenger', 'opponent'])->where('matchday_id', $matchday->id)->whereNotNull('settled_at')->first() : null;
        if ($friendly && ($score = $friendly->scoreFor($user->id))) {
            $out['friendly'] = ['mine' => $score[0], 'theirs' => $score[1], 'rival' => Friendlies::teamName($friendly->rivalOf($user->id))];
        }

        return $out;
    }

    /**
     * Pojedynki gracza w kolejce we wszystkich rozgrywkach (od najważniejszych) i typy dorobku, w których grał.
     *
     * @return array{0: array<int, array{competition: string, mine: int, theirs: int, rival: string}>, 1: array<string, string>}
     */
    private static function rows(SeasonTeam $team, Matchday $matchday): array
    {
        $entries = CompetitionEntry::with('competition')->where('season_team_id', $team->id)
            ->whereHas('competition', fn ($q) => $q->where('season_id', $matchday->season_id))
            ->get()->keyBy('id');
        if ($entries->isEmpty()) {
            return [[], []];
        }

        $fixtures = Fixture::whereIn('competition_id', $entries->pluck('competition_id'))
            ->where('round', $matchday->number)
            ->where(fn ($q) => $q->whereIn('home_entry_id', $entries->keys())->orWhereIn('away_entry_id', $entries->keys()))
            ->orderBy('id')->get();
        $rivals = CompetitionEntry::with('seasonTeam.user:id,name,team_name', 'seasonTeam.bot:id,name')
            ->whereIn('id', $fixtures->flatMap(fn (Fixture $f) => [$f->home_entry_id, $f->away_entry_id])->filter()->unique())
            ->get()->keyBy('id');

        $rows = [];
        $sets = [];
        foreach ($fixtures as $fixture) {
            $home = $entries->has($fixture->home_entry_id);
            $entry = $entries->get($home ? $fixture->home_entry_id : $fixture->away_entry_id);
            $competition = $entry?->competition;
            if (! $competition instanceof Competition) {
                continue;
            }
            // Typ dorobku => nazwy rozgrywek (do przypomnienia o pustym składzie).
            $set = $competition->type->scoreSet()->value;
            $label = $competition->name ?: $competition->type->label();
            $sets[$set] = isset($sets[$set]) && ! str_contains($sets[$set], $label) ? $sets[$set].', '.$label : $label;
            if ($fixture->home_goals === null || $fixture->away_goals === null) {
                continue;
            }
            $rival = $rivals->get($home ? $fixture->away_entry_id : $fixture->home_entry_id)?->seasonTeam;
            $rows[] = [
                'competition' => $competition->name ?: $competition->type->label(),
                'mine' => (int) ($home ? $fixture->home_goals : $fixture->away_goals),
                'theirs' => (int) ($home ? $fixture->away_goals : $fixture->home_goals),
                'rival' => $rival instanceof SeasonTeam ? (string) $rival->name : (string) config('club.name'),
            ];
        }

        return [$rows, $sets];
    }

    /**
     * Kto ze składów gracza punktował (gole, asysty, czyste konta; zawodnik raz, z najlepszym wynikiem)
     * i typy dorobku, w których skład był pusty.
     *
     * @param  array<string, string>  $sets  typ dorobku => nazwa
     * @return array{0: array<int, array{name: string, goals: int, assists: int, clean: bool}>, 1: array<int, string>}
     */
    private static function squad(User $user, Matchday $matchday, array $sets): array
    {
        $picks = DesignatedPlayer::with('player:id,name')->where('matchday_id', $matchday->id)->where('user_id', $user->id)->get();

        $scorers = [];
        foreach ($picks->where('counted', true) as $pick) {
            if ($pick->goals + $pick->assists === 0 && ! $pick->clean_sheet) {
                continue;
            }
            $name = (string) $pick->player?->name;
            $now = $scorers[$pick->lech_player_id] ?? ['name' => $name, 'goals' => 0, 'assists' => 0, 'clean' => false];
            $scorers[$pick->lech_player_id] = [
                'name' => $name,
                'goals' => max($now['goals'], (int) $pick->goals),
                'assists' => max($now['assists'], (int) $pick->assists),
                'clean' => $now['clean'] || (bool) $pick->clean_sheet,
            ];
        }
        usort($scorers, fn (array $a, array $b) => [$b['goals'], $b['assists'], $b['clean']] <=> [$a['goals'], $a['assists'], $a['clean']]);

        $filled = $picks->map(fn (DesignatedPlayer $pick) => $pick->score_set->value)->unique()->all();
        $empty = array_values(array_diff_key($sets, array_flip($filled)));

        return [$scorers, $empty];
    }

    /** Podpisany link przycisku w mailu: liczy kliknięcie i przenosi do typowania albo wyników. */
    public static function link(Matchday $matchday, User $user, string $to): string
    {
        return URL::signedRoute('email.recap.open', ['matchday' => $matchday->id, 'user' => $user->id, 'to' => $to]);
    }

    /** Wynik meczu Lecha („Lech Poznań 2:1 Legia”). */
    public static function score(Matchday $matchday): string
    {
        return $matchday->is_home
            ? 'Lech Poznań '.$matchday->lech_goals.':'.$matchday->opponent_goals.' '.$matchday->opponent
            : $matchday->opponent.' '.$matchday->opponent_goals.':'.$matchday->lech_goals.' Lech Poznań';
    }
}
