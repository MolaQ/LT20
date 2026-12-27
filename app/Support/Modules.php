<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Once;
use Throwable;

/**
 * Moduły gry włączane i wyłączane w panelu admina (Ustawienia gry → Moduły, 28.11.2026). Wyłączony moduł znika
 * graczom (strony, linki, kafelki, powiadomienia) i nie jest liczony przy rozliczaniu kolejki, ale jego dane zostają,
 * więc po ponownym włączeniu wszystko wraca. Stan w tabeli modules (brak wiersza = DEFAULTS), w pamięci podręcznej.
 */
final class Modules
{
    /** Sparingi (App\Support\Friendlies). */
    public const FRIENDLIES = 'friendlies';

    /** Podsumowanie kolejki e-mailem (App\Support\RecapMail). */
    public const RECAP_MAIL = 'recap_mail';

    /** Zapowiedź kolejki jako news na stronie (App\Support\MatchPreview). */
    public const MATCH_PREVIEWS = 'match_previews';

    /** Podsumowanie kolejki jako news na stronie (App\Support\MatchRecap). */
    public const MATCH_RECAPS = 'match_recaps';

    /** Mail „wróć do gry” do tych, którzy porzucili grę (App\Support\Comeback, 09.12.2026). */
    public const COMEBACK_MAIL = 'comeback_mail';

    /** Herby drużyn w tabelach, pojedynkach i profilu (App\Support\Crests, 09.12.2026). Na start wyłączone. */
    public const CRESTS = 'crests';

    /** Wyścig o nagrody indywidualne: strona /nagrody i zakładka na stronie drużyny (etap 4, 10.12.2026). */
    public const AWARDS = 'awards';

    /** Hall of Fame: strona z klasyfikacją wszech czasów (etap 4, 10.12.2026). Punkty liczą się dalej. */
    public const HALL_OF_FAME = 'hall_of_fame';

    /** Studio na żywo w trakcie meczu (etap 4, 10.12.2026). */
    public const LIVE_STUDIO = 'live_studio';

    /**
     * Logowanie i rejestracja przez Google (25.12.2026, App\Support\SocialLogin): bezpłatne, ale na start wyłączone,
     * żeby admin sam zdecydował, kiedy ruszyć. Działa dopiero z kluczami Google w .env.
     */
    public const GOOGLE_LOGIN = 'google_login';

    /**
     * Logowanie i rejestracja przez X (25.12.2026, App\Support\SocialLogin). Każde logowanie to płatny odczyt API X,
     * więc na start wyłączone; działa dopiero z kluczami X w .env. Wyłączone: przycisk X znika z logowania i profilu.
     */
    public const X_LOGIN = 'x_login';

    /** Kolejki w kalendarzu telefonu: link do subskrypcji i plik kolejki (App\Support\MatchdayCalendar, 25.12.2026). */
    public const CALENDAR = 'calendar';

    /** Kanał gry na WhatsAppie: karta, link i kolejka wpisów w panelu (App\Support\WhatsAppQueue, 25.12.2026). */
    public const WHATSAPP = 'whatsapp';

    /**
     * Jak typują kibice dla każdego (25.12.2026, App\Support\RivalPages::crowdFor): karta na stronie głównej, rozkład
     * typów przy typowaniu bez premium i grafika do pobrania. Strona rywala pokazuje procenty niezależnie od modułu.
     */
    public const FAN_TIPS = 'fan_tips';

    /** Twój sezon (25.12.2026): najlepszy typ, ulubiony zawodnik, porównanie i grafiki sezonu z serwera. */
    public const SEASON_CARDS = 'season_cards';

    /**
     * Prywatne ligi znajomych (25.12.2026, App\Support\PrivateLeagues): własna tabela z punktów gry i link z zaproszeniem.
     * Na start wyłączone, admin włączy, gdy dojdzie więcej graczy.
     */
    public const PRIVATE_LEAGUES = 'private_leagues';

    /**
     * Niebieski proporzec (27.12.2026, App\Support\Pennant): fana wędruje między drużynami, posiadacz broni jej
     * w wylosowanym meczu kolejki. Na start wyłączony, historia liczy się w tle i po włączeniu jest od razu gotowa.
     */
    public const PENNANT = 'pennant';

    /** Wartości domyślne: moduł => włączony. */
    public const DEFAULTS = [self::FRIENDLIES => true, self::RECAP_MAIL => true, self::MATCH_PREVIEWS => true, self::MATCH_RECAPS => true, self::COMEBACK_MAIL => true, self::CRESTS => false,
        self::AWARDS => true, self::HALL_OF_FAME => true, self::LIVE_STUDIO => true, self::GOOGLE_LOGIN => false, self::X_LOGIN => false,
        self::CALENDAR => true, self::WHATSAPP => true, self::FAN_TIPS => true, self::SEASON_CARDS => true, self::PRIVATE_LEAGUES => false, self::PENNANT => false];

    /** Moduły ze stroną: moduł => nazwa trasy. Wyłączony moduł = 404 i brak linków w menu, stopce i wyszukiwarce. */
    public const PAGES = [self::AWARDS => 'awards', self::HALL_OF_FAME => 'hall-of-fame', self::LIVE_STUDIO => 'live-studio', self::PRIVATE_LEAGUES => 'leagues', self::PENNANT => 'pennant'];

    private const CACHE = 'modules';

    public static function enabled(string $module): bool
    {
        return (bool) (self::all()[$module] ?? false);
    }

    /** @return array<string, bool> */
    public static function all(): array
    {
        // Raz na żądanie (once): menu, stopka, wyszukiwarka i strony pytają o moduły kilkanaście razy (24.12.2026).
        return once(fn (): array => self::load());
    }

    /** @return array<string, bool> */
    private static function load(): array
    {
        try {
            /** @var array<string, bool> $stored */
            $stored = Cache::rememberForever(self::CACHE, fn () => Schema::hasTable('modules')
                ? DB::table('modules')->pluck('enabled', 'key')->map(fn ($v) => (bool) $v)->all()
                : []);
        } catch (Throwable) {
            $stored = [];
        }

        return array_intersect_key($stored, self::DEFAULTS) + self::DEFAULTS;
    }

    /**
     * Linki bez stron wyłączonych modułów (menu „Więcej”, stopka, wyszukiwarka). $at = pozycja adresu w linku.
     *
     * @param  array<int, array<int, mixed>>  $links
     * @return list<array<int, mixed>>
     */
    public static function links(array $links, int $at = 0): array
    {
        $off = [];
        foreach (self::PAGES as $module => $route) {
            if (! self::enabled($module)) {
                $off[] = route($route);
            }
        }

        return array_values(array_filter($links, function (array $link) use ($off, $at): bool {
            $url = is_string($link[$at] ?? null) ? $link[$at] : '';
            foreach ($off as $prefix) {
                if ($url === $prefix || str_starts_with($url, $prefix.'/') || str_starts_with($url, $prefix.'?') || str_starts_with($url, $prefix.'#')) {
                    return false;
                }
            }

            return true;
        }));
    }

    public static function set(string $module, bool $enabled): void
    {
        if (! array_key_exists($module, self::DEFAULTS)) {
            return;
        }

        DB::table('modules')->upsert([['key' => $module, 'enabled' => $enabled, 'created_at' => now(), 'updated_at' => now()]], ['key'], ['enabled', 'updated_at']);
        Cache::forget(self::CACHE);
        Cache::forget('sitemap.xml');
        Once::flush(); // nowa wartość widoczna jeszcze w tym samym żądaniu (panel „Moduły”)
    }

    /**
     * Opisy do panelu: moduł => [nazwa, opis].
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function labels(): array
    {
        return [
            self::FRIENDLIES => [__('Friendlies'), __('Players challenge each other to friendlies in a free competition type. Turned off: the page, the links, the tiles on the tips page and the notifications disappear and friendlies are not scored. Results and records stay and come back when you turn it on again.')],
            self::MATCH_PREVIEWS => [__('Matchday previews in the news'), __('When tipping opens, the site publishes a news item about the match: date, Lech form, previous meetings, the questions and a link to tip. It helps people find the game on Google. Turned off: no new previews, the published ones stay.')],
            self::MATCH_RECAPS => [__('Matchday summaries in the news'), __('When the matchday is settled and the top league has all its results, the site publishes the matchday summary as a news item: the score, the fans’ tips, the questions, the best teams, the wet rags and the table. Turned off: no new summaries, you can still create a draft in Promotion → Matchday summary.')],
            self::COMEBACK_MAIL => [__('“Come back to the game” email'), __('Players who have not tipped the last 2 matchdays and have not visited the site for 10 days get an email at 6 PM, up to 3 days before the next match: the fixture, a link to tip and, for Inactive accounts, how to come back. At most once every 14 days, never to those who unsubscribed from reminders. You can also send it by hand in Users (filter “Left the game”). Turned off: only the manual sending stays.')],
            self::CRESTS => [__('Club crests'), __('Every team gets its own crest (shield shape, field pattern, two colours and a border), never repeated, shown next to the team name in tables, duels and on the team profile. All bots share one grey crest. Premium players can design their own crest in the settings. Turned off: crests disappear everywhere, the assigned ones stay.')],
            self::AWARDS => [__('Race for the awards'), __('The live race for the individual awards of the season (MVP, Golden Ball, Golden Boot, Golden Gloves and top scorers): the page, the Awards tab on the team page and the links. Turned off: they disappear, the awards at the end of the season are still given.')],
            self::HALL_OF_FAME => [__('Hall of Fame'), __('The all-time table of teams by trophies and points. Turned off: the page and the links disappear, the points are still counted and come back when you turn it on again.')],
            self::LIVE_STUDIO => [__('Live studio'), __('A full-screen view of the match and all duels changing live, with links from the live bar and notifications. Turned off: the page and its links disappear, live scores on the other pages stay.')],
            self::GOOGLE_LOGIN => [__('Log in with Google'), __('Players can sign up and log in with their Google account in one tap and connect it in the settings. Free of charge. Works only with the Google keys in the server settings. Turned off: the Google button disappears; players who joined with Google log in by setting a password with “Forgot your password?”.')],
            self::X_LOGIN => [__('Log in with X'), __('Players can sign up and log in with their X account and connect it in the settings, which also confirms their @handle for tagging. Every login is a paid X API read (about 0.01 USD), billed to the X developer account. Works only with the X keys in the server settings. Turned off: the X button disappears and players who joined only with X, with no password and no email, cannot log in until you turn it on again.')],
            self::CALENDAR => [__('Matchdays in the phone calendar'), __('Players add the matches of the season to their phone calendar (iPhone, Google, Outlook) with the end of tipping and a reminder, in the notification settings, and a single matchday from the match card. Turned off: the option and the button disappear and calendar links stop working until you turn it on again.')],
            self::WHATSAPP => [__('WhatsApp channel'), __('Works once you enter the channel address in Club and brand. Players see the Follow the channel card and a link in the settings and the footer, you get pushes and the Publishing on WhatsApp page with ready posts. Turned off: all of it disappears, the address stays.')],
            self::FAN_TIPS => [__('How the fans tip'), __('The split of the fans’ tips for everyone: a card on the home page (also for guests), the split on the tips page without premium and an image to download for X, Instagram or WhatsApp. The most common score shows before kick-off only to those who already tipped (and to premium). Turned off: the split on the tips page is premium only again, the card and the image disappear. The rival pages keep the percentages.')],
            self::SEASON_CARDS => [__('Your season'), __('Extra parts of the season summary: the best tip of the season, the favourite player, the comparison with the other players and ready images for X, an Instagram post and a story, with a link that shows the season card in the link preview. Turned off: the summary shows only the numbers it had before.')],
            self::PRIVATE_LEAGUES => [__('Private leagues'), __('Premium players found leagues for friends, work or a fan club and invite others with a link or a code, anyone can join. Each league has its own table from the same points as the game (tips and bonuses of the season), up to :members players, :owned leagues founded and :joined joined per player. Turned off: the pages and the menu link disappear, the leagues and their members stay and come back when you turn it on again.', ['members' => PrivateLeagues::MAX_MEMBERS, 'owned' => PrivateLeagues::MAX_OWNED, 'joined' => PrivateLeagues::MAX_JOINED])],
            self::PENNANT => [__('Blue pennant'), __('A checkered fan flag travels between the teams. The holder defends it in one drawn match of every matchday (never against a bot): a win or a draw keeps it, a defeat hands it to the winner. The holder’s crest gets a waving flag and the match at stake a checkered background. The team with the most matchdays with the pennant in the season holds the challenge trophy. Turned off: the markings disappear, the history is still counted.')],
            self::RECAP_MAIL => [__('Matchday summary by email'), __('The morning after the match players get an email with the score, their results in every competition, the squad players who scored and a reminder about an empty squad. Turned off: nobody gets it and the option disappears from the settings.')],
        ];
    }
}
