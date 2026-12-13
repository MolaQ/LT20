<?php

namespace App\Support;

use App\Enums\MatchdayStatus;
use App\Enums\PlayerPosition;
use App\Models\Automat;
use App\Models\BotTip;
use App\Models\Competition;
use App\Models\CompetitionEntry;
use App\Models\DesignatedPlayer;
use App\Models\Fixture;
use App\Models\Friendly;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\Tip;
use App\Models\User;
use App\Notifications\FriendlyAssigned;
use App\Notifications\PushMessage;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sparingi (mecze towarzyskie, 27.11.2026). Zasady:
 *  - sparing zajmuje wolny typ rozgrywek w kolejce; każdy gra w swoim wolnym typie, z własnym składem,
 *  - jeden wolny typ rozgrywek = jedno miejsce na sparing (13.12.2026, wcześniej limit 4 meczów): gracz tylko w lidze
 *    ma 3 sparingi, po odpadnięciu z Pucharu Polski przy grze w Lidze Legend (dwa pojedynki) ma jeszcze sparing,
 *    a kto gra we wszystkich czterech typach rozgrywek, nie ma żadnego; sparingi umawia się do pierwszego gwizdka,
 *  - wyzwanie do gracza albo otwarty link (przyjmuje pierwszy, kto go otworzy i może zagrać); ta sama para gra
 *    w kolejce najwyżej jeden sparing; wyzwany musi przyjąć, chyba że jest automatem albo w puli sparingów
 *    (sam akceptuje, App\Support\FriendlyPairing),
 *  - wynik liczony jak pojedynek ligowy (ScoreMatchday): atak (typ i zawodnicy) minus obrona rywala; pytania
 *    w sparingach nie są aktywne (13.12.2026), żeby obie strony grały według tych samych zasad,
 *  - tylko prestiż: bilans na profilu, bez punktów do tabel, nagród i Hall of Fame. Zawodnicy ze sparingu dostają
 *    tylko doświadczenie i odpoczywają jak po meczu; ich gole, asysty i czyste konta decydują tylko o wyniku
 *    sparingu i nie trafiają do ich historii (Squad::settle).
 */
final class Friendlies
{
    /** Barwy sparingu (klucz CompetitionColors, 13.12.2026): fioletowe barwy sparingów, edytowalne w panelu barw. */
    public const COLORS = 'friendlies';

    /** Najwięcej sparingów gracza w kolejce: tyle, ile typów rozgrywek (gdy nie gra w żadnych rozgrywkach). */
    public const MAX_FRIENDLIES = 4;

    /** Czy moduł sparingów jest włączony (panel: Moduły). Wyłączony: bez stron, kafelków i rozliczania. */
    public static function on(): bool
    {
        return Modules::enabled(Modules::FRIENDLIES);
    }

    /** Najbliższa kolejka, na którą można umówić sparing (otwarta do typowania). */
    public static function nextMatchday(): ?Matchday
    {
        $season = Season::current();

        return $season ? Matchday::where('season_id', $season->id)
            ->where('status', MatchdayStatus::Planned->value)
            ->where('is_draft', false)
            ->whereNotNull('kickoff_at')
            ->where('kickoff_at', '>', now())
            ->orderBy('kickoff_at')
            ->get()
            ->first(fn (Matchday $m) => $m->isOpenForTips() && $m->isFilled()) : null;
    }

    /**
     * Wolne typy rozgrywek gracza w kolejce (bez tych, w których gra w rozgrywkach sezonu).
     *
     * @return list<string>
     */
    public static function freeSets(int $userId, Matchday $matchday): array
    {
        $taken = array_map(fn ($type) => $type->value, PlayerCompetitions::entryTypes($userId, $matchday->season_id, $matchday->number));

        return array_values(array_diff(Questions::sets(), $taken));
    }

    /**
     * Sparingi gracza w kolejce, które zajmują mu miejsce: przyjęte i jego wyzwania czekające na odpowiedź
     * (wyzwanie do niego zajmie miejsce dopiero po przyjęciu).
     *
     * @return Collection<int, Friendly>
     */
    public static function activeFor(int $userId, Matchday $matchday): Collection
    {
        return Friendly::of($userId)->with(['challenger', 'opponent', 'opponentBot'])->where('matchday_id', $matchday->id)
            ->whereIn('status', [Friendly::PENDING, Friendly::ACCEPTED])->orderBy('id')->get()
            ->filter(fn (Friendly $friendly) => $friendly->setFor($userId) !== null)->values();
    }

    /**
     * Przyjęte sparingi gracza w kolejce (z rywalami): typ rozgrywek gracza => sparing.
     *
     * @return Collection<string, Friendly>
     */
    public static function acceptedIn(int $userId, Matchday $matchday): Collection
    {
        if (! self::on()) {
            return collect();
        }

        return Friendly::of($userId)->with(['challenger', 'opponent', 'opponentBot'])->where('matchday_id', $matchday->id)
            ->where('status', Friendly::ACCEPTED)->orderBy('id')->get()
            ->keyBy(fn (Friendly $friendly) => (string) $friendly->setFor($userId))
            ->forget('');
    }

    /**
     * Typy rozgrywek przyjętych sparingów gracza w kolejce sezonu (numer kolejki = runda).
     *
     * @return list<string>
     */
    public static function setsInRound(int $userId, int $seasonId, int $round): array
    {
        if (! self::on()) {
            return [];
        }

        $sets = Friendly::of($userId)->where('status', Friendly::ACCEPTED)
            ->whereHas('matchday', fn ($q) => $q->where('season_id', $seasonId)->where('number', $round))
            ->get()
            ->map(fn (Friendly $friendly) => (string) $friendly->setFor($userId))
            ->all();

        return array_values(array_unique(array_filter($sets, fn (string $set) => $set !== '')));
    }

    /** Ile meczów gracz rozgrywa w kolejce w rozgrywkach sezonu (Liga Legend bywa dwoma pojedynkami, wolny los się nie liczy). */
    public static function competitionMatches(int $userId, Matchday $matchday): int
    {
        $entryIds = CompetitionEntry::whereHas('seasonTeam', fn ($q) => $q->where('season_id', $matchday->season_id)->where('user_id', $userId))
            ->pluck('id')->all();

        $fixtures = $entryIds === [] ? 0 : Fixture::whereHas('competition', fn ($q) => $q->where('season_id', $matchday->season_id))
            ->where('round', $matchday->number)
            ->where(fn ($q) => $q->whereIn('home_entry_id', $entryIds)->orWhereIn('away_entry_id', $entryIds))
            ->get()
            ->reject(fn (Fixture $fixture) => $fixture->isBye())
            ->count();

        return max($fixtures, count(PlayerCompetitions::entryTypes($userId, $matchday->season_id, $matchday->number)));
    }

    /**
     * Typy rozgrywek, w których gracz może jeszcze zagrać sparing w kolejce: wolne typy bez zajętych przez jego sparingi.
     * Każdy wolny typ to jedno miejsce (13.12.2026), bez względu na liczbę meczów w rozgrywkach (Liga Legend: dwa).
     *
     * @return list<string>
     */
    public static function openSets(int $userId, Matchday $matchday): array
    {
        $active = self::activeFor($userId, $matchday);
        $taken = $active->map(fn (Friendly $friendly) => $friendly->setFor($userId))->all();

        return array_values(array_diff(self::freeSets($userId, $matchday), $taken));
    }

    /**
     * Ile sparingów gracz ma z każdym rywalem w sezonie (rozegrane i umówione, 13.12.2026): user_id rywala => liczba.
     * Do wyboru rywala: najpierw drużyny, z którymi jeszcze nie grał.
     *
     * @return array<int, int>
     */
    public static function meetings(int $userId, int $seasonId): array
    {
        $out = [];
        $friendlies = Friendly::of($userId)->where('status', Friendly::ACCEPTED)->whereNotNull('opponent_id')
            ->whereHas('matchday', fn ($q) => $q->where('season_id', $seasonId))
            ->get(['challenger_id', 'opponent_id']);
        foreach ($friendlies as $friendly) {
            $rival = (int) $friendly->challenger_id === $userId ? (int) $friendly->opponent_id : (int) $friendly->challenger_id;
            $out[$rival] = ($out[$rival] ?? 0) + 1;
        }

        return $out;
    }

    /** Czy ta para ma już w kolejce sparing (czekający albo przyjęty). */
    public static function paired(int $userId, int $rivalId, Matchday $matchday, ?Friendly $except = null): bool
    {
        return Friendly::where('matchday_id', $matchday->id)->whereIn('status', [Friendly::PENDING, Friendly::ACCEPTED])
            ->when($except, fn ($q) => $q->whereKeyNot($except->id))
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('challenger_id', $userId)->where('opponent_id', $rivalId))
                ->orWhere(fn ($w) => $w->where('challenger_id', $rivalId)->where('opponent_id', $userId)))
            ->exists();
    }

    /** Czy gracz sam akceptuje wyzwania: automat albo gracz w puli sparingów. */
    public static function acceptsAutomatically(User $user): bool
    {
        return $user->friendly_pool || Automat::where('user_id', $user->id)->where('active', true)->exists();
    }

    /** Dlaczego gracz nie może teraz umówić sparingu w kolejce (null: może). */
    public static function blocker(User $user, Matchday $matchday, ?Friendly $except = null): ?string
    {
        if (! self::on()) {
            return __('Friendlies are turned off.');
        }
        if (! Players::canPlay($user)) {
            return __('You cannot play now.');
        }
        if ($matchday->is_draft || ! $matchday->isOpenForTips() || ! $matchday->isFilled()) {
            return __('Friendlies can be arranged only until the kick-off of an open matchday.');
        }
        if (self::freeSets($user->id, $matchday) === []) {
            return __('You play in all four competition types in this matchday, so there is no room for a friendly.');
        }
        if (self::openSets($user->id, $matchday) === []) {
            return __('You have no free competition type left for another friendly in this matchday.');
        }

        return null;
    }

    /**
     * Wyzwanie na sparing: do gracza albo otwarty link (bez rywala).
     *
     * @throws DomainException
     */
    public static function challenge(User $me, Matchday $matchday, ?User $opponent = null): Friendly
    {
        if ($reason = self::blocker($me, $matchday)) {
            throw new DomainException($reason);
        }

        if ($opponent) {
            if ($opponent->id === $me->id) {
                throw new DomainException(__('You cannot play a friendly against yourself.'));
            }
            if (self::blocker($opponent, $matchday)) {
                throw new DomainException(__(':team cannot play a friendly in this matchday.', ['team' => self::teamName($opponent)]));
            }
            if (self::paired($me->id, $opponent->id, $matchday)) {
                throw new DomainException(__('You already have a friendly with :team in this matchday.', ['team' => self::teamName($opponent)]));
            }
        }

        $friendly = Friendly::create([
            'matchday_id' => $matchday->id,
            'challenger_id' => $me->id,
            'opponent_id' => $opponent?->id,
            'token' => Str::random(32),
            'challenger_set' => self::openSets($me->id, $matchday)[0],
            'status' => Friendly::PENDING,
        ]);

        // Automat i gracz z puli sparingów przyjmują od razu (gracz z puli dostaje push i mail).
        if ($opponent && self::acceptsAutomatically($opponent)) {
            self::accept($friendly, $opponent);
            self::notifyAssigned($opponent, $friendly);

            return $friendly->refresh();
        }

        if ($opponent && Push::enabled() && $opponent->wantsPush('friendly')) {
            $opponent->notify(new PushMessage(
                'Friendly challenge',
                ':team challenges you to a friendly in matchday :number. Accept it before kick-off!',
                route('friendlies'),
                'friendly-'.$friendly->id,
                [],
                ['team' => self::teamName($me), 'number' => $matchday->number],
            ));
        }

        return $friendly;
    }

    /**
     * Przyjęcie wyzwania (wyzwany albo pierwszy gracz z otwartego linku).
     *
     * @throws DomainException
     */
    public static function accept(Friendly $friendly, User $me): void
    {
        if (! self::on()) {
            throw new DomainException(__('Friendlies are turned off.'));
        }

        $matchday = $friendly->matchday;

        if ($friendly->status !== Friendly::PENDING || ! $matchday) {
            throw new DomainException(__('This friendly is no longer waiting for an answer.'));
        }
        if ($friendly->challenger_id === $me->id) {
            throw new DomainException(__('You cannot play a friendly against yourself.'));
        }
        if ($friendly->opponent_id !== null && $friendly->opponent_id !== $me->id) {
            throw new DomainException(__('This challenge is for another player.'));
        }
        if ($reason = self::blocker($me, $matchday, $friendly)) {
            throw new DomainException($reason);
        }
        if (self::paired($me->id, $friendly->challenger_id, $matchday, $friendly)) {
            throw new DomainException(__('You already have a friendly with :team in this matchday.', ['team' => self::teamName($friendly->challenger)]));
        }

        $friendly->update([
            'opponent_id' => $me->id,
            'opponent_set' => self::openSets($me->id, $matchday)[0],
            'status' => Friendly::ACCEPTED,
        ]);

        // Automat, który już zagrał w tej kolejce, dobiera skład i odpowiedzi także do sparingu.
        Automats::refresh($friendly->challenger_id, $matchday);
        Automats::refresh($me->id, $matchday);

        $challenger = $friendly->challenger;
        if ($challenger && Push::enabled() && $challenger->wantsPush('friendly')) {
            $challenger->notify(new PushMessage(
                'Friendly accepted',
                ':team accepted your friendly in matchday :number. Set your squad and questions!',
                route('tips'),
                'friendly-'.$friendly->id,
                [],
                ['team' => self::teamName($me), 'number' => $matchday->number],
            ));
        }
    }

    /**
     * Gracz dostał rywala bez swojego kliknięcia (pula sparingów: automat, bot albo wyzwanie przyjęte automatycznie):
     * push i mail (mail tylko z włączonymi mailami przypominającymi). Automaty nic nie dostają.
     */
    public static function notifyAssigned(?User $user, Friendly $friendly): void
    {
        if ($user === null || Automat::where('user_id', $user->id)->exists()) {
            return;
        }

        $friendly->loadMissing(['challenger', 'opponent', 'opponentBot', 'matchday']);
        $params = ['team' => $friendly->rivalName($user->id), 'number' => (int) $friendly->matchday?->number];

        try {
            if (Push::enabled() && $user->wantsPush('friendly')) {
                $user->notify(new PushMessage(
                    'Friendly rival assigned',
                    ':team is your friendly rival in matchday :number. Set your squad and questions!',
                    route('tips'),
                    'friendly-'.$friendly->id,
                    [],
                    $params,
                ));
            }
            if ($user->email_verified_at !== null && $user->email_reminder_hours > 0) {
                $user->notify((new FriendlyAssigned($friendly))->locale($user->locale ?: config('app.locale')));
            }
        } catch (Throwable $e) {
            Log::warning('Friendly '.$friendly->id.' notification: '.$e->getMessage());
        }
    }

    /** Wyzwany odmawia. */
    public static function decline(Friendly $friendly, User $me): void
    {
        if ($friendly->status === Friendly::PENDING && $friendly->opponent_id === $me->id) {
            $friendly->update(['status' => Friendly::DECLINED]);
        }
    }

    /** Wyzywający wycofuje wyzwanie, dopóki nikt go nie przyjął. */
    public static function cancel(Friendly $friendly, User $me): void
    {
        if ($friendly->status === Friendly::PENDING && $friendly->challenger_id === $me->id) {
            $friendly->update(['status' => Friendly::CANCELLED]);
        }
    }

    /**
     * Typy rozgrywek sparingów kolejki: klub (Squad::clubKey) => typ => 1 mecz (do rozliczenia wystawionych zawodników).
     *
     * @return array<string, array<string, int>>
     */
    public static function matchesOf(Matchday $matchday): array
    {
        if (! self::on()) {
            return [];
        }

        $out = [];
        foreach (Friendly::where('matchday_id', $matchday->id)->where('status', Friendly::ACCEPTED)->get() as $friendly) {
            $out[Squad::clubKey($friendly->challenger_id, null)][$friendly->challenger_set] = 1;
            if ($friendly->hasRival() && $friendly->opponent_set) {
                $out[Squad::clubKey($friendly->opponent_id, $friendly->opponent_bot_id)][$friendly->opponent_set] = 1;
            }
        }

        return $out;
    }

    /**
     * Typy rozgrywek sparingów botów w kolejce (bot_id => typy), żeby bot wystawił w nich skład (Squad::pickForBots).
     *
     * @return array<int, list<string>>
     */
    public static function botSets(Matchday $matchday): array
    {
        if (! self::on()) {
            return [];
        }

        $out = [];
        foreach (Friendly::where('matchday_id', $matchday->id)->where('status', Friendly::ACCEPTED)->whereNotNull('opponent_bot_id')->get() as $friendly) {
            if ($friendly->opponent_set) {
                $out[(int) $friendly->opponent_bot_id][] = $friendly->opponent_set;
            }
        }

        return array_map(fn (array $sets) => array_values(array_unique($sets)), $out);
    }

    /**
     * Typy rozgrywek, w których bot (jego zespół w sezonie) może zagrać sparing w kolejce: wolne typy bez zajętych
     * przez jego sparingi (jeden wolny typ = jedno miejsce, 13.12.2026).
     *
     * @return list<string>
     */
    public static function botOpenSets(SeasonTeam $team, Matchday $matchday): array
    {
        $alive = fn ($q) => $q->whereNull('eliminated_round')->orWhere('eliminated_round', '>=', $matchday->number);
        $entries = CompetitionEntry::where('season_team_id', $team->id)->where($alive)->get();
        $taken = Competition::whereIn('id', $entries->pluck('competition_id'))->get()
            ->map(fn (Competition $competition) => $competition->type->scoreSet()->value)->unique()->values()->all();

        $friendlies = Friendly::where('matchday_id', $matchday->id)->where('opponent_bot_id', $team->bot_id)
            ->where('status', Friendly::ACCEPTED)->pluck('opponent_set')->filter()->all();

        return array_values(array_diff(Questions::sets(), $taken, $friendlies));
    }

    /**
     * Wyniki sparingów kolejki (z ScoreMatchday): jak pojedynek ligowy, każdy w swoim typie rozgrywek.
     *
     * @param  array<string, array<string, array<string, mixed>>>  $lineups  klub => typ => dorobek zawodników (Squad::settle)
     * @param  Collection<int, Tip>  $tips  typy graczy według user_id
     */
    public static function settle(Matchday $matchday, array $lineups, Collection $tips): int
    {
        if (! self::on()) {
            return 0;
        }

        $friendlies = Friendly::where('matchday_id', $matchday->id)->where('status', Friendly::ACCEPTED)
            ->where(fn ($q) => $q->whereNotNull('opponent_id')->orWhereNotNull('opponent_bot_id'))->get();
        // Boty typują jak w każdych rozgrywkach (BotTip zespołu bota w sezonie, ScoreMatchday::botTips).
        $botTeams = SeasonTeam::where('season_id', $matchday->season_id)->whereNotNull('bot_id')->pluck('id', 'bot_id');
        $botTips = BotTip::where('matchday_id', $matchday->id)->get()->keyBy('season_team_id');

        foreach ($friendlies as $friendly) {
            $sides = [];
            $opponent = $friendly->opponent_bot_id !== null ? [null, (int) $friendly->opponent_bot_id] : [(int) $friendly->opponent_id, null];
            foreach ([[$friendly->challenger_id, null, $friendly->challenger_set], [$opponent[0], $opponent[1], (string) $friendly->opponent_set]] as [$userId, $botId, $set]) {
                $tip = $userId !== null ? $tips->get($userId) : $botTips->get($botTeams[$botId] ?? 0);
                $points = $tip ? Scoring::tip($tip->lech_goals, $tip->opponent_goals, (int) $matchday->lech_goals, (int) $matchday->opponent_goals)['points'] : 0;
                $lineup = $lineups[Squad::clubKey($userId, $botId)][$set] ?? [];
                // Bez pytań (13.12.2026): w sparingach liczy się tylko typ i skład.
                $sides[] = [
                    'offense' => $points + ($lineup['attack'] ?? 0),
                    'defense' => $lineup['defense'] ?? 0,
                    'own_goals' => $lineup['own_goals'] ?? 0,
                ];
            }

            [$a, $b] = $sides;
            $friendly->update([
                'challenger_goals' => Scoring::goals($a['offense'] + $b['own_goals'], $b['defense']),
                'opponent_goals' => Scoring::goals($b['offense'] + $a['own_goals'], $a['defense']),
                'settled_at' => now(),
            ]);
        }

        return $friendlies->count();
    }

    /**
     * Skład strony sparingu z dorobkiem z raportu meczu Lecha (13.12.2026): w designated_players sparingu atak i obrona
     * są zerowane (Squad::settle), więc liczymy je tu tak samo jak Squad::pickValues: zagrał = gole + asysty w ataku,
     * czyste konto bramkarza i obrońcy w obronie; wybór z blokadą (counted = false) nic nie daje.
     *
     * @return array{picks: list<array{name: string, number: int|null, attack: int, defense: int, counted: bool}>, attack: int, defense: int, own_goals: int}
     */
    public static function lineup(Matchday $matchday, ?int $userId, ?int $botId, string $set): array
    {
        $picks = DesignatedPlayer::with('player')->where('matchday_id', $matchday->id)->where('score_set', $set)
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId), fn ($q) => $q->where('bot_id', $botId))
            ->get();
        $report = $matchday->lech_match_id ? Squad::report($matchday) : [];
        $cleanGk = Designation::value('clean_sheet_goalkeeper');
        $cleanDf = Designation::value('clean_sheet_defender');

        $out = ['picks' => [], 'attack' => 0, 'defense' => 0, 'own_goals' => 0];
        foreach ($picks as $pick) {
            $r = $report[$pick->lech_player_id] ?? null;
            $played = $pick->counted !== false && $r !== null && $r['played'];
            $attack = $played ? (int) $r['goals'] + (int) $r['assists'] : 0;
            $goalkeeper = $pick->player?->position === PlayerPosition::Goalkeeper;
            $defense = $played && $r['clean_sheet'] === true ? (int) ($goalkeeper ? $cleanGk : $cleanDf) : 0;
            $out['picks'][] = ['name' => (string) $pick->player?->name, 'number' => $pick->player?->number, 'attack' => $attack, 'defense' => $defense, 'counted' => $pick->counted !== false];
            $out['attack'] += $attack;
            $out['defense'] += $defense;
            $out['own_goals'] += $played ? (int) $r['own_goals'] : 0;
        }

        return $out;
    }

    /**
     * Ponowne rozliczenie sparingów kolejki bez pytań (13.12.2026, migracja po zmianie zasad): typ i skład z lineup(),
     * bez zmian w zawodnikach (doświadczenie i odpoczynek zostają). Zwraca liczbę przeliczonych sparingów.
     */
    public static function rescore(Matchday $matchday): int
    {
        if ($matchday->lech_goals === null || $matchday->opponent_goals === null) {
            return 0;
        }
        $friendlies = Friendly::where('matchday_id', $matchday->id)->where('status', Friendly::ACCEPTED)->whereNotNull('settled_at')
            ->where(fn ($q) => $q->whereNotNull('opponent_id')->orWhereNotNull('opponent_bot_id'))->get();
        $tips = Tip::where('matchday_id', $matchday->id)->get()->keyBy('user_id');
        $botTeams = SeasonTeam::where('season_id', $matchday->season_id)->whereNotNull('bot_id')->pluck('id', 'bot_id');
        $botTips = BotTip::where('matchday_id', $matchday->id)->get()->keyBy('season_team_id');

        foreach ($friendlies as $friendly) {
            $sides = [];
            $opponent = $friendly->opponent_bot_id !== null ? [null, (int) $friendly->opponent_bot_id] : [(int) $friendly->opponent_id, null];
            foreach ([[(int) $friendly->challenger_id, null, (string) $friendly->challenger_set], [$opponent[0], $opponent[1], (string) $friendly->opponent_set]] as [$userId, $botId, $set]) {
                $tip = $userId !== null ? $tips->get($userId) : $botTips->get($botTeams[$botId] ?? 0);
                $points = $tip ? Scoring::tip($tip->lech_goals, $tip->opponent_goals, (int) $matchday->lech_goals, (int) $matchday->opponent_goals)['points'] : 0;
                $lineup = self::lineup($matchday, $userId, $botId, $set);
                $sides[] = ['offense' => $points + $lineup['attack'], 'defense' => $lineup['defense'], 'own_goals' => $lineup['own_goals']];
            }
            [$a, $b] = $sides;
            $friendly->update([
                'challenger_goals' => Scoring::goals($a['offense'] + $b['own_goals'], $b['defense']),
                'opponent_goals' => Scoring::goals($b['offense'] + $a['own_goals'], $a['defense']),
            ]);
        }

        return $friendlies->count();
    }

    /**
     * Ranking sparingów sezonu (tabela sparingów, trofeum „Król Sparingów” na koniec sezonu): 3 punkty za wygraną,
     * 1 za remis; przy równej liczbie punktów lepsza różnica bramek, potem więcej rozegranych. Liczą się też sparingi
     * z botem (punkty dostaje tylko gracz). W tabeli gracze, którzy rozegrali w sezonie choć jeden sparing albo mają już
     * umówiony (11.12.2026, z zerowym dorobkiem); przy pełnym remisie wyżej lepszy na liście sezonu
     * (FriendlyPairing::rank). $limit null = wszyscy.
     *
     * @return list<array{user: User, played: int, won: int, drawn: int, lost: int, for: int, against: int, points: int}>
     */
    public static function ranking(int $seasonId, ?int $limit = 10): array
    {
        $rows = [];
        $friendlies = Friendly::whereNotNull('settled_at')
            ->where(fn ($q) => $q->whereNotNull('opponent_id')->orWhereNotNull('opponent_bot_id'))
            ->whereHas('matchday', fn ($q) => $q->where('season_id', $seasonId))
            ->get();

        foreach ($friendlies as $friendly) {
            foreach (array_filter([$friendly->challenger_id, (int) $friendly->opponent_id]) as $userId) {
                [$mine, $theirs] = $friendly->scoreFor($userId) ?? [0, 0];
                $row = $rows[$userId] ?? ['played' => 0, 'won' => 0, 'drawn' => 0, 'lost' => 0, 'for' => 0, 'against' => 0, 'points' => 0];
                $row['played']++;
                $row['for'] += $mine;
                $row['against'] += $theirs;
                $result = $mine > $theirs ? 'won' : ($mine < $theirs ? 'lost' : 'drawn');
                $row[$result]++;
                $row['points'] += ['won' => 3, 'drawn' => 1, 'lost' => 0][$result];
                $rows[$userId] = $row;
            }
        }

        // Umówione, jeszcze nierozliczone sparingi: drużyny od razu w tabeli.
        $scheduled = Friendly::whereNull('settled_at')->where('status', Friendly::ACCEPTED)
            ->whereHas('matchday', fn ($q) => $q->where('season_id', $seasonId))
            ->get(['challenger_id', 'opponent_id']);
        foreach ($scheduled as $friendly) {
            foreach (array_filter([(int) $friendly->challenger_id, (int) $friendly->opponent_id]) as $userId) {
                $rows[$userId] ??= ['played' => 0, 'won' => 0, 'drawn' => 0, 'lost' => 0, 'for' => 0, 'against' => 0, 'points' => 0];
            }
        }

        $rank = FriendlyPairing::rank($seasonId);
        uksort($rows, fn (int $a, int $b) => [$rows[$b]['points'], $rows[$b]['for'] - $rows[$b]['against'], $rows[$b]['played'], $rank[$a] ?? PHP_INT_MAX, $a]
            <=> [$rows[$a]['points'], $rows[$a]['for'] - $rows[$a]['against'], $rows[$a]['played'], $rank[$b] ?? PHP_INT_MAX, $b]);
        $users = User::whereIn('id', array_keys($rows))->get(['id', 'name', 'team_name'])->keyBy('id');

        $out = [];
        foreach (array_slice($rows, 0, $limit, true) as $userId => $row) {
            $user = $users->get($userId);
            if ($user instanceof User) {
                $out[] = ['user' => $user] + $row;
            }
        }

        return $out;
    }

    /**
     * Drużyny, które mogą jeszcze zagrać sparing w kolejce (mają wolny typ rozgrywek), z liczbą wolnych miejsc:
     * gracze z zespołem w sezonie i gracze z puli, bez $exceptUserId. Liczone zbiorczo (kilka zapytań na całą listę).
     * „auto”: sam akceptuje wyzwania (pula albo automat, bez pokazywania, który to).
     *
     * @return list<array{user: User, slots: int, auto: bool}>
     */
    public static function available(Matchday $matchday, ?int $exceptUserId = null): array
    {
        if (! self::on()) {
            return [];
        }

        $teams = SeasonTeam::where('season_id', $matchday->season_id)->whereNotNull('user_id')->pluck('user_id', 'id');
        $competitions = Competition::where('season_id', $matchday->season_id)->get()->keyBy('id');
        $entries = CompetitionEntry::whereIn('competition_id', $competitions->keys())
            ->where(fn ($q) => $q->whereNull('eliminated_round')->orWhere('eliminated_round', '>=', $matchday->number))
            ->get(['id', 'competition_id', 'season_team_id']);

        $types = [];
        foreach ($entries as $entry) {
            $userId = $teams[$entry->season_team_id] ?? null;
            if ($userId === null) {
                continue;
            }
            $types[(int) $userId][$competitions[$entry->competition_id]->type->scoreSet()->value] = true;
        }

        $friendlies = [];
        foreach (Friendly::where('matchday_id', $matchday->id)->whereIn('status', [Friendly::PENDING, Friendly::ACCEPTED])->get() as $friendly) {
            $friendlies[$friendly->challenger_id] = ($friendlies[$friendly->challenger_id] ?? 0) + 1;
            if ($friendly->status === Friendly::ACCEPTED && $friendly->opponent_id !== null) {
                $friendlies[$friendly->opponent_id] = ($friendlies[$friendly->opponent_id] ?? 0) + 1;
            }
        }

        $automats = Automat::where('active', true)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $users = User::with('roles')
            ->where(fn ($q) => $q->whereIn('id', $teams->values())->orWhere('friendly_pool', true))
            ->when($exceptUserId, fn ($q) => $q->whereKeyNot($exceptUserId))
            ->orderBy('team_name')->orderBy('name')->get();

        $out = [];
        foreach ($users as $user) {
            if (! Players::canPlay($user)) {
                continue;
            }
            $slots = count(Questions::sets()) - count($types[$user->id] ?? []) - ($friendlies[$user->id] ?? 0);
            if ($slots > 0) {
                $out[] = ['user' => $user, 'slots' => $slots, 'auto' => $user->friendly_pool || in_array($user->id, $automats, true)];
            }
        }

        return $out;
    }

    /**
     * Wyniki rozliczonych sparingów kolejki, od najwięcej goli: nazwy, bramki, gracze (z botem jako rywalem).
     *
     * @return list<array{home: string, away: string, home_goals: int, away_goals: int, home_user: int, away_user: int|null, away_bot: int|null}>
     */
    public static function results(Matchday $matchday): array
    {
        if (! self::on()) {
            return [];
        }

        return array_values(Friendly::with(['challenger:id,name,team_name', 'opponent:id,name,team_name', 'opponentBot:id,name'])
            ->where('matchday_id', $matchday->id)->whereNotNull('settled_at')
            ->get()
            ->sortByDesc(fn (Friendly $f) => [(int) $f->challenger_goals + (int) $f->opponent_goals, -$f->id])
            ->map(fn (Friendly $f) => [
                'home' => self::teamName($f->challenger),
                'away' => $f->rivalName($f->challenger_id),
                'home_goals' => (int) $f->challenger_goals,
                'away_goals' => (int) $f->opponent_goals,
                'home_user' => $f->challenger_id,
                'away_user' => $f->opponent_id,
                'away_bot' => $f->opponent_bot_id,
            ])->all());
    }

    /**
     * Bilans sparingów gracza.
     *
     * @return array{played: int, won: int, drawn: int, lost: int}
     */
    public static function record(int $userId): array
    {
        $out = ['played' => 0, 'won' => 0, 'drawn' => 0, 'lost' => 0];
        foreach (Friendly::of($userId)->whereNotNull('settled_at')->get() as $friendly) {
            [$mine, $theirs] = $friendly->scoreFor($userId) ?? [0, 0];
            $out['played']++;
            $out[$mine > $theirs ? 'won' : ($mine < $theirs ? 'lost' : 'drawn')]++;
        }

        return $out;
    }

    /** Nazwa drużyny gracza (albo jego nazwa). */
    public static function teamName(?User $user): string
    {
        return $user ? ($user->team_name ?: $user->name) : '';
    }

    /** Nazwa typu rozgrywek sparingu na kafelkach i w nagłówkach („Sparing z FC Arka”). */
    public static function label(Friendly $friendly, int $userId): string
    {
        $rival = $friendly->rivalName($userId);

        return $rival !== '' ? __('Friendly vs :team', ['team' => $rival]) : __('Friendly');
    }
}
