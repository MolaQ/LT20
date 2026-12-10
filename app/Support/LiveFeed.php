<?php

namespace App\Support;

use App\Enums\CompetitionType;
use App\Enums\SeasonStatus;
use App\Models\Competition;
use App\Models\CompetitionEntry;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\SeasonTeam;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

/**
 * Wyniki na żywo jako gotowe pliki JSON (08.12.2026, Studio i strona wyników).
 *
 * Po każdej zmianie admina (LiveScore::touch) liczymy raz stan wszystkich rozgrywek kolejki i zapisujemy go do
 * public/live: serwer WWW podaje te pliki bez uruchamiania PHP, więc liczba oglądających nie obciąża aplikacji.
 *
 * - live/state.json: mały plik, o który przeglądarki pytają co kilkanaście sekund (wersja, wynik i zegar meczu Lecha,
 *   lista rozgrywek z adresem ich pliku). Cron co minutę odświeża w nim etap meczu.
 * - live/m{kolejka}/{wersja}/c{rozgrywki}.json: tabela na żywo, pojedynki i zdarzenia jednych rozgrywek. Nazwa zawiera
 *   wersję, więc plik się nie zmienia i przeglądarka pobiera go tylko po zmianie wersji.
 *
 * Zdarzenia (gol w pojedynku, wyzerowany bonus, gol w meczu Lecha) powstają z porównania z poprzednim stanem i mają
 * rosnące numery: przeglądarka pamięta ostatni widziany numer, więc po powrocie pokazuje, co się zmieniło od zerknięcia.
 * Gdy zapis do public się nie uda, te same treści podaje trasa /live/... z pamięci podręcznej (LiveFeedController).
 */
final class LiveFeed
{
    public const DIR = 'live';

    /** Ile ostatnich zdarzeń trzymamy (wszystkie rozgrywki razem) i ile idzie do pliku jednych rozgrywek. */
    private const EVENTS_KEEP = 300;

    private const EVENTS_PER_FILE = 60;

    /** Ile ostatnich wersji katalogów zostaje na dysku (przeglądarka mogła właśnie pobierać starszą). */
    private const KEEP_VERSIONS = 3;

    private const TTL = 12 * 3600;

    /** Rozgrywki „topowe”: domyślne dla niezalogowanych. */
    public static function isTop(Competition $competition): bool
    {
        return ($competition->type === CompetitionType::League && $competition->tier === 1)
            || in_array($competition->type, [CompetitionType::Cup, CompetitionType::Champions, CompetitionType::Europa, CompetitionType::Conference, CompetitionType::Legends], true);
    }

    /** Po zmianie admina (w tle, po wysłaniu odpowiedzi): bez wyjątków na zewnątrz. */
    public static function publishSafely(int $matchdayId): void
    {
        try {
            $matchday = Matchday::find($matchdayId);
            if ($matchday !== null) {
                self::publish($matchday);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Cron co minutę: etap i zegar w state.json (płyną z czasem), pełne przeliczenie tylko przy nowej wersji,
     * a po przeliczeniu kolejki „nie na żywo”.
     */
    public static function tick(): void
    {
        $season = Season::where('status', SeasonStatus::Active->value)->orderByDesc('number')->first();
        $matchday = $season ? LiveScore::current($season->id) : null;
        $state = self::readState();
        if ($matchday === null) {
            if (($state['live'] ?? false) === true) {
                self::writeState(['live' => false, 'v' => 'idle-'.now()->getTimestamp(), 'matchday' => $state['matchday'] ?? null, 'competitions' => []]);
            }

            return;
        }
        if (($state['matchday']['id'] ?? null) !== $matchday->id || ($state['version'] ?? null) !== LiveScore::version($matchday)) {
            self::publish($matchday);

            return;
        }
        $fresh = ['phase' => LiveScore::phase($matchday), 'clock' => LiveScore::clock($matchday)];
        if (($state['matchday']['phase'] ?? null) !== $fresh['phase'] || ($state['matchday']['clock'] ?? null) !== $fresh['clock']) {
            $state['matchday'] = array_merge((array) $state['matchday'], $fresh, ['phase_label' => LiveScore::phaseLabel($fresh['phase'])]);
            self::writeState($state);
        }
    }

    /**
     * Pełna publikacja kolejki na żywo: pliki rozgrywek, zdarzenia i state.json.
     *
     * @return array<string, mixed> zapisany state.json
     */
    public static function publish(Matchday $matchday): array
    {
        return Cache::lock('live.feed.publish.'.$matchday->id, 30)->block(25, function () use ($matchday): array {
            $started = microtime(true);
            $matchday->refresh();
            $snapshot = LiveScore::snapshot($matchday);
            $version = LiveScore::version($matchday);
            $tag = $version.'-'.now()->getTimestamp();

            $built = self::build($matchday, $snapshot);
            $events = self::events($matchday, $snapshot, $built);

            $list = [];
            foreach ($built as $id => $competition) {
                $competition['events'] = array_slice(array_filter($events, fn (array $e) => $e['competition'] === $id || $e['competition'] === null), -self::EVENTS_PER_FILE);
                $path = 'm'.$matchday->id.'/'.$tag.'/c'.$id.'.json';
                self::write($path, $competition);
                $list[] = [
                    'id' => $id, 'name' => $competition['name'], 'key' => $competition['key'], 'colors' => $competition['colors'],
                    'top' => $competition['top'], 'table' => $competition['table'] !== null, 'url' => $competition['url'],
                    'file' => '/'.self::DIR.'/'.$path,
                    'last_event' => self::lastId($competition['events']),
                ];
            }

            [$lech, $opponent] = $snapshot['score'];
            $phase = LiveScore::phase($matchday);
            $state = [
                'live' => true,
                'v' => $tag,
                'version' => $version,
                'updated_at' => now()->getTimestamp(),
                'matchday' => [
                    'id' => $matchday->id,
                    'number' => $matchday->number,
                    'opponent' => (string) $matchday->opponent,
                    'is_home' => (bool) $matchday->is_home,
                    'score' => [(int) $lech, (int) $opponent],
                    'line' => $matchday->is_home ? 'Lech '.$lech.':'.$opponent.' '.$matchday->opponent : $matchday->opponent.' '.$opponent.':'.$lech.' Lech',
                    'phase' => $phase,
                    'phase_label' => LiveScore::phaseLabel($phase),
                    'clock' => LiveScore::clock($matchday),
                ],
                'competitions' => $list,
                'last_event' => self::lastId($events),
            ];
            self::writeState($state);
            self::cleanup($matchday->id, $tag);
            // Czas przeliczenia do panelu admina (protokół): przy wielu ligach od razu widać, gdy coś zwalnia.
            Cache::put('live.feed.stats', [
                'ms' => (int) round((microtime(true) - $started) * 1000),
                'competitions' => count($list),
                'at' => now()->getTimestamp(),
                'version' => $version,
                'public' => is_file(public_path(self::DIR.'/state.json')),
            ], self::TTL);

            return $state;
        });
    }

    /**
     * Stan wszystkich rozgrywek z meczami w tej kolejce: tabela na żywo (z miejscem przed kolejką) i pojedynki.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<int, array<string, mixed>>
     */
    public static function build(Matchday $matchday, array $snapshot): array
    {
        $fixturesOf = [];
        foreach ($snapshot['fixtures'] as $fixtureId => $fixture) {
            $fixturesOf[(int) $fixture['competition_id']][(int) $fixtureId] = $fixture;
        }
        if ($fixturesOf === []) {
            return [];
        }
        $competitions = Competition::whereIn('id', array_keys($fixturesOf))->with('season:id,number')->get();
        $entries = CompetitionEntry::whereIn('competition_id', array_keys($fixturesOf))
            ->with(['seasonTeam.user:id,name,team_name', 'seasonTeam.bot:id,name'])
            ->get()
            ->keyBy('id');

        $out = [];
        foreach ($competitions as $competition) {
            $team = function (?int $entryId) use ($entries): array {
                $t = $entryId !== null ? $entries->get($entryId)?->seasonTeam : null;

                return $t instanceof SeasonTeam
                    ? ['team' => $t->id, 'user' => $t->user_id, 'name' => (string) $t->name]
                    : ['team' => null, 'user' => null, 'name' => (string) config('club.name')];
            };

            $byEntry = [];
            $fixtures = [];
            foreach ($fixturesOf[$competition->id] as $fixtureId => $fx) {
                $sides = [];
                foreach (['home', 'away'] as $side) {
                    $entryId = $fx[$side.'_entry_id'];
                    $key = $fx[$side.'_key'];
                    $state = $key !== null ? ($snapshot['sides'][$key] ?? null) : null;
                    $sides[$side] = $team($entryId) + [
                        'entry' => $entryId,
                        'seed' => $entryId !== null ? $entries->get($entryId)?->seed : null,
                        'goals' => (int) $fx[$side]['now'],
                        'min' => (int) $fx[$side]['min'],
                        'max' => (int) $fx[$side]['max'],
                        'attack_lost' => is_array($state) && ($state['qa']['state'] ?? '') === 'lost',
                        'defense_lost' => is_array($state) && ($state['qd']['state'] ?? '') === 'lost',
                        'scorers' => is_array($state) ? self::scorers($state) : [],
                    ];
                }
                $fixtures[] = ['id' => $fixtureId, 'home' => $sides['home'], 'away' => $sides['away'], 'decided' => (bool) $fx['decided']];
                $byEntry[(int) $fx['home_entry_id']] = [(int) $fx['home']['now'], (int) $fx['away']['now']];
                if ($fx['away_entry_id'] !== null) {
                    $byEntry[(int) $fx['away_entry_id']] = [(int) $fx['away']['now'], (int) $fx['home']['now']];
                }
            }

            $table = null;
            if (! $competition->type->isEuropean() && $competition->type !== CompetitionType::Cup) {
                $before = Cache::remember('live.feed.before.'.$matchday->id.'.'.$competition->id, self::TTL,
                    fn () => Standings::for($competition, null, $matchday->number - 1)->pluck('entry_id')->values()->flip()->map(fn ($i) => $i + 1)->all());
                $table = [];
                foreach (Standings::for($competition, null, $matchday->number, LiveScore::tableFixtures($matchday, $competition))->values() as $i => $row) {
                    $table[] = $team((int) $row['entry_id']) + [
                        'entry' => (int) $row['entry_id'],
                        'place' => $i + 1,
                        'before' => $before[$row['entry_id']] ?? null,
                        'played' => (int) $row['played'],
                        'for' => (int) $row['for'],
                        'against' => (int) $row['against'],
                        'points' => (int) $row['points'],
                        'live' => $byEntry[(int) $row['entry_id']] ?? null,
                    ];
                }
            }

            $key = $competition->trophyKey();
            $out[$competition->id] = [
                'id' => $competition->id,
                'name' => $competition->name ?: $competition->type->label(),
                'key' => $key,
                'colors' => CompetitionColors::for($key),
                'top' => self::isTop($competition),
                'round' => $matchday->number,
                'url' => $competition->season instanceof Season ? route('results', ['season_slug' => 'sezon-'.$competition->season->number, 'competition_slug' => $competition->slug(), 'round_slug' => 'kolejka-'.$matchday->number]) : null,
                'table' => $table,
                'fixtures' => $fixtures,
            ];
        }

        return $out;
    }

    /**
     * Strzelcy i asystenci strony (z wystawionych zawodników): nazwisko => [gole, asysty].
     *
     * @param  array<string, mixed>  $side
     * @return array<string, array{0: int, 1: int}>
     */
    private static function scorers(array $side): array
    {
        $out = [];
        foreach ((array) ($side['players']['list'] ?? []) as $player) {
            $goals = (int) ($player['goals'] ?? 0);
            $assists = (int) ($player['assists'] ?? 0);
            if ($goals > 0 || $assists > 0) {
                $out[(string) $player['name']] = [$goals, $assists];
            }
        }

        return $out;
    }

    /**
     * Nowe zdarzenia z porównania z poprzednią publikacją i cała ich lista (rosnące numery).
     *
     * @param  array<string, mixed>  $snapshot
     * @param  array<int, array<string, mixed>>  $built
     * @return list<array<string, mixed>>
     */
    private static function events(Matchday $matchday, array $snapshot, array $built): array
    {
        $eventsKey = 'live.feed.events.'.$matchday->id;
        $prevKey = 'live.feed.prev.'.$matchday->id;
        /** @var list<array<string, mixed>> $events */
        $events = Cache::get($eventsKey, []);
        $prev = Cache::get($prevKey);
        $next = self::lastId($events) + 1;
        $firstNew = $next;
        $now = now()->getTimestamp();
        $add = function (?int $competition, ?int $fixture, string $type, string $title, string $text, array $users) use (&$events, &$next, $now): void {
            $events[] = ['id' => $next++, 'at' => $now, 'competition' => $competition, 'fixture' => $fixture, 'type' => $type,
                'title' => $title, 'text' => $text, 'users' => array_values(array_unique(array_filter($users)))];
        };

        $current = ['score' => $snapshot['score'], 'fixtures' => []];
        foreach ($built as $competitionId => $competition) {
            foreach ($competition['fixtures'] as $fx) {
                $current['fixtures'][$fx['id']] = $fx;
            }
        }

        // Pierwsza publikacja kolejki: punkt odniesienia bez zdarzeń (nie zalewamy ekranu stanem z całego meczu).
        if (is_array($prev)) {
            [$lech, $opponent] = $snapshot['score'];
            [$lechBefore, $opponentBefore] = $prev['score'];
            if ($lech > $lechBefore || $opponent > $opponentBefore) {
                $line = $matchday->is_home ? 'Lech '.$lech.':'.$opponent.' '.$matchday->opponent : $matchday->opponent.' '.$opponent.':'.$lech.' Lech';
                $add(null, null, $lech > $lechBefore ? 'lech_goal' : 'opponent_goal', $lech > $lechBefore ? __('Lech scores!') : __(':team scores', ['team' => $matchday->opponent]), $line, []);
            }

            foreach ($built as $competitionId => $competition) {
                foreach ($competition['fixtures'] as $fx) {
                    $before = $prev['fixtures'][$fx['id']] ?? null;
                    if (! is_array($before)) {
                        continue;
                    }
                    $users = [$fx['home']['user'], $fx['away']['user']];
                    $line = $fx['home']['name'].' '.$fx['home']['goals'].':'.$fx['away']['goals'].' '.$fx['away']['name'];
                    if ($fx['home']['goals'] !== $before['home']['goals'] || $fx['away']['goals'] !== $before['away']['goals']) {
                        $who = [];
                        foreach (['home', 'away'] as $side) {
                            foreach ($fx[$side]['scorers'] as $name => [$goals, $assists]) {
                                [$goalsBefore, $assistsBefore] = $before[$side]['scorers'][$name] ?? [0, 0];
                                if ($goals > $goalsBefore) {
                                    $who[] = __(':player scores for :team', ['player' => $name, 'team' => $fx[$side]['name']]);
                                } elseif ($assists > $assistsBefore) {
                                    $who[] = __(':player assists for :team', ['player' => $name, 'team' => $fx[$side]['name']]);
                                }
                            }
                        }
                        $add($competitionId, $fx['id'], 'goal', $line, implode(' · ', $who), $users);
                    }
                    foreach (['home', 'away'] as $side) {
                        $name = $fx[$side]['name'];
                        if ($fx[$side]['attack_lost'] && ! $before[$side]['attack_lost']) {
                            $add($competitionId, $fx['id'], 'bonus_lost', __(':team loses the attack bonus', ['team' => $name]), $line, $users);
                        }
                        if ($fx[$side]['defense_lost'] && ! $before[$side]['defense_lost']) {
                            $add($competitionId, $fx['id'], 'bonus_lost', __(':team loses the defence bonus', ['team' => $name]), $line, $users);
                        }
                    }
                }
            }
        }

        // Nowe zdarzenia z udziałem graczy: push tylko dla tych, którzy go włączyli (Push::liveEvents).
        $fresh = array_values(array_filter($events, fn (array $e) => $e['id'] >= $firstNew && $e['users'] !== []));
        if ($fresh !== []) {
            try {
                Push::liveEvents($matchday, $fresh);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $events = array_slice($events, -self::EVENTS_KEEP);
        Cache::put($eventsKey, $events, self::TTL);
        Cache::put($prevKey, $current, self::TTL);

        return $events;
    }

    /** @param  array<int, array<string, mixed>>  $events */
    private static function lastId(array $events): int
    {
        $last = $events === [] ? null : $events[array_key_last($events)];

        return is_array($last) ? (int) ($last['id'] ?? 0) : 0;
    }

    /**
     * Ostatnie przeliczenie plików: czas w ms, liczba rozgrywek, chwila, wersja i czy pliki leżą w public/live.
     *
     * @return array{ms: int, competitions: int, at: int, version: int, public: bool}|null
     */
    public static function stats(): ?array
    {
        /** @var array{ms: int, competitions: int, at: int, version: int, public: bool}|null $stats */
        $stats = Cache::get('live.feed.stats');

        return $stats;
    }

    /** @return array<string, mixed> */
    public static function readState(): array
    {
        $state = Cache::get('live.feed.file.state.json');

        return is_array($state) ? $state : [];
    }

    /** @param  array<string, mixed>  $state */
    private static function writeState(array $state): void
    {
        self::write('state.json', $state);
    }

    /**
     * Zapis pliku do public/live (atomowo: plik tymczasowy i zmiana nazwy) oraz do pamięci podręcznej (zapas dla trasy).
     *
     * @param  array<string, mixed>  $data
     */
    private static function write(string $path, array $data): void
    {
        Cache::put('live.feed.file.'.$path, $data, self::TTL);
        try {
            $file = public_path(self::DIR.'/'.$path);
            File::ensureDirectoryExists(dirname($file));
            $tmp = $file.'.'.getmypid().'.tmp';
            File::put($tmp, (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            File::move($tmp, $file);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Usuwa starsze wersje plików kolejki (zostają ostatnie) i katalogi innych kolejek. */
    private static function cleanup(int $matchdayId, string $tag): void
    {
        try {
            $root = public_path(self::DIR);
            foreach (File::directories($root) as $dir) {
                if (basename($dir) !== 'm'.$matchdayId) {
                    File::deleteDirectory($dir);
                }
            }
            $versions = File::directories($root.'/m'.$matchdayId);
            usort($versions, fn (string $a, string $b) => filemtime($b) <=> filemtime($a));
            foreach (array_slice($versions, self::KEEP_VERSIONS) as $dir) {
                if (basename($dir) !== $tag) {
                    File::deleteDirectory($dir);
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
