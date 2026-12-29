<?php

namespace App\Support;

use App\Enums\CompetitionType;
use App\Enums\League;
use App\Models\HallOfFameAward;
use App\Models\Season;
use App\Models\TrophyIcon;
use Illuminate\Support\Facades\DB;

/**
 * Hall of Fame (regulamin, punkt 12): punktacja wszech czasów za sukcesy w zakończonych sezonach.
 * Wartości są konfigurowalne w panelu (tabela hall_of_fame_settings), tu są wartości domyślne.
 * Spłaszczenie lig (20.11.2026, po symulacji 30 × 6 sezonów): wszyscy typują ten sam mecz Lecha, więc liga nie może
 * decydować o miejscu w rankingu wszech czasów. Mecze ligowe dają tyle samo w każdej lidze (3 za wygraną, 1 za remis,
 * bez mnożnika), a mnożnik poziomu (od 3 w Ekstraklasie do 1 w podwórkowej) dotyczy tylko miejsc 1-3, awansu
 * i króla strzelców. Mistrz Ekstraklasy: 3 × (100 + 10) + mecze ≈ 350, mistrz podwórkowej: 100 + 15 + 10 + mecze ≈ 150.
 * Pozostałe trofea według ważności: Liga Legend (500 + pojedynki i przetrwane kolejki) > Puchar Polski 450 > MVP 400
 * > Złota Piłka 360 > Złoty But 345 > Złote Rękawice 330 > Liga Mistrzów 300 > Liga Europy 250 > Liga Konferencji 180.
 */
final class HallOfFame
{
    /** @var array<string, int|float> */
    public const DEFAULTS = [
        // Mnożniki poziomów (League 1-11), tylko dla miejsc 1-3, awansu i króla strzelców: różnica najwyżej 3×.
        'multiplier_1' => 3, 'multiplier_2' => 2.6, 'multiplier_3' => 2.3, 'multiplier_4' => 2, 'multiplier_5' => 1.8,
        'multiplier_6' => 1.6, 'multiplier_7' => 1.4, 'multiplier_8' => 1.3, 'multiplier_9' => 1.2, 'multiplier_10' => 1.1,
        'multiplier_11' => 1,
        // Ligi i podwórkowa: miejsca, awans i król strzelców × mnożnik poziomu, mecze bez mnożnika (tyle samo w każdej lidze).
        'league_champion' => 100, 'league_second' => 50, 'league_third' => 30, 'league_promotion' => 15,
        'league_top_scorer' => 10, 'league_win' => 3, 'league_draw' => 1,
        // Puchar Polski (zaraz po Ekstraklasie): za wygraną w każdej rundzie (razem 75), zwycięzca finału osobno (375), łącznie 450.
        'cup_round_1' => 2, 'cup_round_2' => 2, 'cup_round_3' => 3, 'cup_round_4' => 5, 'cup_round_5' => 8,
        'cup_round_6' => 12, 'cup_round_7' => 18, 'cup_round_8' => 25, 'cup_winner' => 375,
        // Puchary europejskie (EuropeanCup): wygrana i remis w fazie grupowej, 1. miejsce w grupie, premie za etapy
        // (narastająco: wyjście z grupy = 1/8 finału, ćwierćfinał, półfinał, finał) i zwycięstwo.
        'champions_win' => 3, 'champions_draw' => 1.5, 'champions_group_first' => 10,
        'champions_round_6' => 10, 'champions_round_7' => 20, 'champions_round_8' => 35, 'champions_round_9' => 55, 'champions_winner' => 300,
        'europa_win' => 2, 'europa_draw' => 1, 'europa_group_first' => 8,
        'europa_round_6' => 8, 'europa_round_7' => 15, 'europa_round_8' => 26, 'europa_round_9' => 42, 'europa_winner' => 250,
        'conference_win' => 1, 'conference_draw' => 0.5, 'conference_group_first' => 6,
        'conference_round_6' => 6, 'conference_round_7' => 10, 'conference_round_8' => 18, 'conference_round_9' => 30, 'conference_winner' => 180,
        // Liga Legend (LegendsLeague): wygrany i zremisowany pojedynek, każda przetrwana kolejka oraz miejsca 1-3 tabeli
        // końcowej (wstępnie, do przemyślenia; wszystko w panelu).
        'legends_win' => 2, 'legends_draw' => 1, 'legends_survived' => 10,
        'legends_champion' => 500, 'legends_second' => 250, 'legends_third' => 150,
        // Nagrody indywidualne sezonu (gracze i boty, przy remisie wyższe miejsce w lidze).
        'mvp' => 400, 'golden_ball' => 360, 'golden_boot' => 345, 'golden_gloves' => 330,
    ];

    /** Trofeum Fair Play: najmniej punktów za kartki na 1000 minut gry (AwardHallOfFame::fairPlay). */
    public const FAIR_PLAY = 'fair_play';

    /** Do klasyfikacji Fair Play trzeba co najmniej tylu minut drużyny, która w sezonie zagrała najwięcej. */
    public const FAIR_PLAY_SHARE = 0.5;

    /** Trofeum Ambasadora: najwięcej zaproszonych graczy w sezonie (AwardHallOfFame::ambassador). */
    public const AMBASSADOR = 'ambassador';

    /** Trofeum za 1. miejsce w tabeli sparingów sezonu. */
    public const FRIENDLIES = 'friendlies';

    /** Klucze nagród indywidualnych (te same w trofeach i w punktacji). */
    public const INDIVIDUAL = ['mvp', 'golden_ball', 'golden_boot', 'golden_gloves'];

    /** @var array<string, float>|null */
    private static ?array $values = null;

    /** @var array<int, array{users: array<int, float>, bots: array<int, float>}> */
    private static array $before = [];

    /** Wartość punktacji (z panelu albo domyślna). */
    public static function value(string $key): float
    {
        return self::values()[$key] ?? 0.0;
    }

    /** @return array<string, float> */
    public static function values(): array
    {
        if (self::$values === null) {
            $saved = Tables::has('hall_of_fame_settings')
                ? DB::table('hall_of_fame_settings')->pluck('value', 'key')->map(fn ($v) => (float) $v)->all()
                : [];

            self::$values = array_map('floatval', array_merge(self::DEFAULTS, array_intersect_key($saved, self::DEFAULTS)));
        }

        return self::$values;
    }

    /** Po zapisie ustawień w panelu. */
    public static function forget(): void
    {
        self::$values = null;
        self::$scales = null;
        self::$before = [];
    }

    /** Punkty do wyświetlenia: „12,5” albo „40” (bez rozszerzenia intl). */
    public static function format(float $points): string
    {
        return rtrim(rtrim(number_format($points, 1, ',', ' '), '0'), ',');
    }

    /** Mnożnik poziomu ligi (1-10, 11 = podwórkowa). */
    public static function multiplier(int $tier): float
    {
        return self::value('multiplier_'.$tier);
    }

    /**
     * Grupy ustawień do formularza w panelu: nagłówek => [klucz => etykieta].
     *
     * @return array<string, array<string, string>>
     */
    public static function groups(): array
    {
        $multipliers = [];
        foreach (League::cases() as $league) {
            $multipliers['multiplier_'.$league->value] = $league->label();
        }

        $cup = [];
        foreach (range(1, CupBracket::ROUNDS - 1) as $round) {
            $cup['cup_round_'.$round] = __('Win in round :round', ['round' => $round]);
        }
        $cup['cup_winner'] = __('Cup winner');

        return [
            __('League multipliers') => $multipliers,
            __('Leagues (× multiplier)') => [
                'league_champion' => __('Champion'),
                'league_second' => __('Second place'),
                'league_third' => __('Third place'),
                'league_promotion' => __('Promotion'),
                'league_top_scorer' => __('Top scorer'),
            ],
            __('League matches (the same in every league)') => [
                'league_win' => __('Match won'),
                'league_draw' => __('Match drawn'),
            ],
            CompetitionType::Cup->label() => $cup,
            ...collect([CompetitionType::Champions, CompetitionType::Europa, CompetitionType::Conference])
                ->mapWithKeys(fn (CompetitionType $type) => [$type->label() => [
                    $type->value.'_win' => __('Group stage: match won'),
                    $type->value.'_draw' => __('Group stage: match drawn'),
                    $type->value.'_group_first' => __('Group winner'),
                    $type->value.'_round_6' => __('Through to the round of 16'),
                    $type->value.'_round_7' => __('Through to the quarter-final'),
                    $type->value.'_round_8' => __('Through to the semi-final'),
                    $type->value.'_round_9' => __('Through to the final'),
                    $type->value.'_winner' => __('Winner'),
                ]])
                ->all(),
            CompetitionType::Legends->label() => [
                'legends_win' => __('Match won'),
                'legends_draw' => __('Match drawn'),
                'legends_survived' => __('Each survived matchday'),
                'legends_champion' => __('Winner'),
                'legends_second' => __('Second place'),
                'legends_third' => __('Third place'),
            ],
            __('Individual awards') => [
                'mvp' => __('Season MVP'),
                'golden_ball' => __('Golden Ball'),
                'golden_boot' => __('Golden Boot'),
                'golden_gloves' => __('Golden Gloves'),
            ],
        ];
    }

    /**
     * Trofea do gabloty: klucz => nazwa, w kolejności ważności (tak je pokazujemy):
     * Liga Legend, Ekstraklasa, Puchar Polski, MVP, Złota Piłka, Złoty But, Złote Rękawice, Boiskowi chuligani, Liga Mistrzów, Liga Europy,
     * Liga Konferencji, ligi od I ligi do podwórkowej, królowie strzelców lig (od Ekstraklasy).
     *
     * @return array<string, string>
     */
    public static function trophies(): array
    {
        $out = [
            CompetitionType::Legends->value => CompetitionType::Legends->label(),
            'league_1' => __('Champion: :league', ['league' => League::Ekstraklasa->label()]),
            CompetitionType::Cup->value => CompetitionType::Cup->label(),
            'mvp' => __('Season MVP'),
            'golden_ball' => __('Golden Ball'),
            'golden_boot' => __('Golden Boot'),
            'golden_gloves' => __('Golden Gloves'),
            // Puchar do gabloty dla Boiskowych chuliganów (ikona z panelu; nagroda bez punktów Hall of Fame).
            'hooligans' => __('Pitch hooligans'),
            // Fair Play (11.12.2026): przeciwieństwo chuliganów, najmniej kartek; bez punktów Hall of Fame.
            self::FAIR_PLAY => __('Fair Play'),
            // Ambasador (11.12.2026): najwięcej zaproszonych graczy w sezonie; bez punktów Hall of Fame.
            self::AMBASSADOR => __('Ambassador'),
            // Wyrocznia (16.12.2026): najwyższa skuteczność odpowiedzi na pytania kolejek (Oracle); bez punktów Hall of Fame.
            Oracle::KEY => __('Oracle'),
            CompetitionType::Champions->value => CompetitionType::Champions->label(),
            CompetitionType::Europa->value => CompetitionType::Europa->label(),
            CompetitionType::Conference->value => CompetitionType::Conference->label(),
        ];
        foreach (League::cases() as $league) {
            $out['league_'.$league->value] ??= __('Champion: :league', ['league' => $league->label()]);
        }
        foreach (League::cases() as $league) {
            $out['top_scorer_'.$league->value] = __('Top scorer: :league', ['league' => $league->label()]);
        }
        // Król Sparingów (11.12.2026): najlepszy w tabeli sparingów sezonu (Friendlies::ranking), trofeum bez punktów Hall of Fame.
        $out[self::FRIENDLIES] = __('Friendlies champion');
        // Trofea pór roku (25.12.2026): najwięcej punktów z typów w porze roku (YearSeasons), bez punktów Hall of Fame.
        $out += YearSeasons::labels();
        // Niebieski proporzec (27.12.2026, App\Support\Pennant): trofeum przechodnie i pamiątka, liczone na żywo z historii proporca.
        $out[Pennant::TROPHY] = __('Blue pennant record holder');
        $out[Pennant::KEEPSAKE] = __('Blue pennant keepsake');
        // Najskuteczniejszy typer roku (2.4.179): najwięcej punktów z typów w roku kalendarzowym (YearSeasons::YEAR_TROPHY), pamiątka bez punktów Hall of Fame.
        $out[YearSeasons::YEAR_TROPHY] = __('Best tipster of the year');

        return $out;
    }

    /**
     * Części gabloty (2.4.179): klucz => nazwa, w kolejności wyświetlania.
     *
     * @return array<string, string>
     */
    public static function cabinetSections(): array
    {
        return [
            'trophies' => __('Trophies'),
            'awards' => __('Awards and honours'),
            'keepsakes' => __('Keepsakes'),
        ];
    }

    /**
     * Część gabloty dla trofeum (2.4.179): Trofea (puchary za rozgrywki: ligi, Puchar Polski, puchary europejskie, Liga Legend,
     * sparingi), Nagrody i wyróżnienia (MVP, Złota Piłka, Złoty But, Złote Rękawice, królowie strzelców, Fair Play,
     * chuligani, Ambasador, Wyrocznia) i Pamiątki (Niebieski proporzec, trofea pór roku, najskuteczniejszy typer roku).
     */
    public static function cabinetSection(string $key): string
    {
        return match (true) {
            in_array($key, [Pennant::TROPHY, Pennant::KEEPSAKE, YearSeasons::YEAR_TROPHY], true), YearSeasons::isTrophy($key) => 'keepsakes',
            in_array($key, [...self::INDIVIDUAL, 'hooligans', self::FAIR_PLAY, self::AMBASSADOR, Oracle::KEY], true), str_starts_with($key, 'top_scorer_') => 'awards',
            default => 'trophies',
        };
    }

    /**
     * Pozycje gabloty rozdzielone na części (puste części pominięte), kolejność pozycji w części bez zmian.
     *
     * @param  iterable<array<string, mixed>>  $items
     * @return array<string, array{label: string, items: list<array<string, mixed>>}>
     */
    public static function cabinetGroups(iterable $items): array
    {
        $buckets = [];
        foreach ($items as $item) {
            $buckets[self::cabinetSection((string) ($item['key'] ?? ''))][] = $item;
        }

        $out = [];
        foreach (self::cabinetSections() as $section => $label) {
            if (isset($buckets[$section])) {
                $out[$section] = ['label' => $label, 'items' => array_values($buckets[$section])];
            }
        }

        return $out;
    }

    /** Przedrostek klucza pozycji trofeum w gablocie (kolejność z panelu Hall of Fame, 16.12.2026), np. „order:mvp”. */
    public const ORDER_PREFIX = 'order:';

    /** @var list<string>|null */
    private static ?array $order = null;

    /**
     * Kolejność trofeów w gablocie: ułożona przeciąganiem w panelu Hall of Fame, a bez niej kolejność ważności
     * z trophies(). Trofea dodane później (bez zapisanej pozycji) idą na koniec w kolejności ważności.
     *
     * @return list<string>
     */
    public static function trophyOrder(): array
    {
        if (self::$order === null) {
            $saved = Tables::has('hall_of_fame_settings')
                ? DB::table('hall_of_fame_settings')->where('key', 'like', self::ORDER_PREFIX.'%')->pluck('value', 'key')->all()
                : [];
            $keys = array_keys(self::trophies());
            $default = array_flip($keys);
            usort($keys, function (string $a, string $b) use ($saved, $default): int {
                $pa = $saved[self::ORDER_PREFIX.$a] ?? null;
                $pb = $saved[self::ORDER_PREFIX.$b] ?? null;

                return [$pa === null ? 1 : 0, (float) $pa, $default[$a]] <=> [$pb === null ? 1 : 0, (float) $pb, $default[$b]];
            });
            self::$order = $keys;
        }

        return self::$order;
    }

    /**
     * Zapis kolejności trofeów w gablocie (pełna lista kluczy po przeciągnięciu w panelu).
     *
     * @param  list<string>  $keys
     */
    public static function saveTrophyOrder(array $keys): void
    {
        $known = array_keys(self::trophies());
        $position = 0;
        foreach ($keys as $key) {
            if (in_array($key, $known, true)) {
                DB::table('hall_of_fame_settings')->updateOrInsert(['key' => self::ORDER_PREFIX.$key], ['value' => $position++, 'updated_at' => now(), 'created_at' => now()]);
            }
        }
        self::$order = null;
    }

    /** Pozycja trofeum w kolejności gabloty (do sortowania gabloty i ikon w rankingu). */
    public static function trophyRank(string $key): int
    {
        $index = array_search($key, self::trophyOrder(), true);

        return $index === false ? PHP_INT_MAX : $index;
    }

    /** Przedrostek klucza wielkości pucharu w tabeli hall_of_fame_settings (np. „scale:league_1”). */
    public const SCALE_PREFIX = 'scale:';

    /** Dozwolony zakres wielkości pucharu w gablocie (procent wysokości półki). */
    public const SCALE_MIN = 10;

    public const SCALE_MAX = 100;

    /** @var array<string, int>|null */
    private static ?array $scales = null;

    /**
     * Domyślna wielkość pucharu w gablocie w procentach (hierarchia trofeów): najważniejsze trofea drużynowe są największe,
     * nagrody indywidualne i królowie strzelców najmniejsze. Wartość z panelu (trophyScale) ma pierwszeństwo.
     */
    public static function defaultTrophyScale(string $key): int
    {
        return match (true) {
            // Król Sparingów (11.12.2026): malutka statuetka, pół wielkości najważniejszych trofeów.
            $key === self::FRIENDLIES => 50,
            $key === Pennant::TROPHY => 85,
            in_array($key, [CompetitionType::Legends->value, 'league_1', CompetitionType::Champions->value], true) => 100,
            in_array($key, [CompetitionType::Cup->value, CompetitionType::Europa->value, 'mvp'], true) => 85,
            $key === CompetitionType::Conference->value, str_starts_with($key, 'league_') => 75,
            default => 62,
        };
    }

    /** Wielkość pucharu w gablocie w procentach: ustawiona w panelu Hall of Fame albo domyślna. */
    public static function trophyScale(string $key): int
    {
        return self::trophyScales()[$key] ?? self::defaultTrophyScale($key);
    }

    /**
     * Wielkości wszystkich trofeów (klucz => procent), z panelu albo domyślne.
     *
     * @return array<string, int>
     */
    public static function trophyScales(): array
    {
        if (self::$scales === null) {
            $saved = Tables::has('hall_of_fame_settings')
                ? DB::table('hall_of_fame_settings')->where('key', 'like', self::SCALE_PREFIX.'%')->pluck('value', 'key')->all()
                : [];

            self::$scales = [];
            foreach (array_keys(self::trophies()) as $key) {
                $value = $saved[self::SCALE_PREFIX.$key] ?? null;
                self::$scales[$key] = $value === null
                    ? self::defaultTrophyScale($key)
                    : max(self::SCALE_MIN, min(self::SCALE_MAX, (int) round((float) $value)));
            }
        }

        return self::$scales;
    }

    /** Szerokość lżejszej kopii WebP ikony trofeum (pokazujemy je najwyżej w ~110 px, więc z zapasem na ekrany 2x). */
    public const ICON_WIDTH = 256;

    /** @return array<string, string> klucz trofeum => adres ikony (lekka kopia WebP, gdy się da) */
    public static function iconUrls(): array
    {
        return TrophyIcon::pluck('path', 'key')
            ->map(fn ($path) => (string) ResponsiveImage::webp(asset('storage/'.$path), self::ICON_WIDTH))
            ->all();
    }

    /**
     * Punkty Hall of Fame ze stanu na początku sezonu (tylko wcześniejsze sezony), żeby nie było zależności
     * kołowej: kryterium tabeli w sezonie nie zależy od wyników tego sezonu (regulamin, punkt 4).
     *
     * @return array{users: array<int, float>, bots: array<int, float>}
     */
    public static function pointsBefore(Season $season): array
    {
        return self::$before[$season->id] ??= [
            'users' => self::sumBefore($season, 'user_id'),
            'bots' => self::sumBefore($season, 'bot_id'),
        ];
    }

    /** Punkty Hall of Fame zespołu przed danym sezonem (gracz albo bot). */
    public static function teamPointsBefore(Season $season, ?int $userId, ?int $botId): float
    {
        $points = self::pointsBefore($season);

        return $userId ? ($points['users'][$userId] ?? 0.0) : ($botId ? ($points['bots'][$botId] ?? 0.0) : 0.0);
    }

    /** @return array<int, float> */
    private static function sumBefore(Season $season, string $column): array
    {
        if (! Tables::has('hall_of_fame_awards')) {
            return [];
        }

        return HallOfFameAward::query()
            ->join('seasons', 'seasons.id', '=', 'hall_of_fame_awards.season_id')
            ->where('seasons.number', '<', $season->number)
            ->whereNotNull('hall_of_fame_awards.'.$column)
            ->groupBy('hall_of_fame_awards.'.$column)
            ->selectRaw('hall_of_fame_awards.'.$column.' as owner, sum(hall_of_fame_awards.points) as total')
            ->pluck('total', 'owner')
            ->map(fn ($v) => round((float) $v, 1))
            ->all();
    }
}
