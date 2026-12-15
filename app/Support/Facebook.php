<?php

namespace App\Support;

use App\Models\SocialAccount;
use App\Models\SocialPost;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Strona gry na Facebooku (02.12.2026): podłączenie przez logowanie Facebooka i publikowanie wpisów z grafiką.
 *  - admin klika „Połącz z Facebookiem”, zgadza się na zarządzanie wpisami strony, wraca na callback,
 *  - kod wymieniamy na długi token użytkownika, a z niego bierzemy token strony (taki token nie wygasa),
 *  - wpis z grafiką to POST /{strona}/photos (plik PNG i opis), bez grafiki POST /{strona}/feed z linkiem,
 *  - każda próba trafia do social_posts (opublikowany z adresem albo błąd z komunikatem Facebooka).
 * Aplikacja Meta w trybie deweloperskim wystarczy, gdy admin strony ma też rolę w aplikacji (bez weryfikacji Meta).
 */
final class Facebook
{
    public const PROVIDER = 'facebook';

    /**
     * Uprawnienia potrzebne do listy stron i publikowania na nich oraz na połączonym Instagramie (App\Support\Instagram).
     * business_management: strona należąca do portfolio firmy (Meta Business) pojawia się w /me/accounts dopiero z nim.
     */
    public const SCOPES = ['pages_show_list', 'pages_manage_posts', 'pages_read_engagement', 'instagram_basic', 'instagram_content_publish', 'business_management'];

    /** Czy są klucze aplikacji (bez nich nie da się podłączyć strony). */
    public static function configured(): bool
    {
        return filled(config('services.facebook.app_id')) && filled(config('services.facebook.app_secret'));
    }

    public static function account(): ?SocialAccount
    {
        return SocialAccount::where('provider', self::PROVIDER)->first();
    }

    /** Czy można publikować (klucze i podłączona strona). */
    public static function connected(): bool
    {
        return self::configured() && self::account() !== null;
    }

    public static function redirectUri(): string
    {
        return route('dashboard.facebook.callback');
    }

    /** Adres okna logowania Facebooka. */
    public static function loginUrl(string $state): string
    {
        return 'https://www.facebook.com/'.self::version().'/dialog/oauth?'.http_build_query([
            'client_id' => config('services.facebook.app_id'),
            'redirect_uri' => self::redirectUri(),
            'state' => $state,
            'scope' => implode(',', self::SCOPES),
            'response_type' => 'code',
        ]);
    }

    /**
     * Kod z callbacku → strony, którymi zarządza admin (id, nazwa, token strony).
     *
     * @return list<array{id: string, name: string, access_token: string}>
     */
    public static function pagesForCode(string $code): array
    {
        $short = self::get('oauth/access_token', [
            'client_id' => config('services.facebook.app_id'),
            'client_secret' => config('services.facebook.app_secret'),
            'redirect_uri' => self::redirectUri(),
            'code' => $code,
        ])['access_token'] ?? null;

        // Długi token użytkownika: tokeny stron pobrane z niego nie wygasają.
        $long = self::get('oauth/access_token', [
            'grant_type' => 'fb_exchange_token',
            'client_id' => config('services.facebook.app_id'),
            'client_secret' => config('services.facebook.app_secret'),
            'fb_exchange_token' => $short,
        ])['access_token'] ?? $short;

        $pages = self::get('me/accounts', ['fields' => 'id,name,access_token', 'limit' => 100, 'access_token' => $long])['data'] ?? [];

        return array_values(array_filter(array_map(fn ($p) => [
            'id' => (string) ($p['id'] ?? ''),
            'name' => (string) ($p['name'] ?? ''),
            'access_token' => (string) ($p['access_token'] ?? ''),
        ], $pages), fn ($p) => $p['id'] !== '' && $p['access_token'] !== ''));
    }

    /** @param  array{id: string, name: string, access_token: string}  $page */
    public static function connect(array $page, ?int $userId): SocialAccount
    {
        $account = SocialAccount::updateOrCreate(['provider' => self::PROVIDER], [
            'account_id' => $page['id'],
            'name' => $page['name'],
            'token' => $page['access_token'],
            'connected_by' => $userId,
        ]);
        Audit::log('social.connected', null, [], ['page' => $page['name']], 'Facebook');

        // Instagram połączony z tą stroną (konto firmowe) publikuje razem z nią.
        Instagram::linkFromPage($account);

        return $account;
    }

    public static function disconnect(): void
    {
        if ($account = self::account()) {
            $account->delete();
            Instagram::account()?->delete();
            Audit::log('social.disconnected', null, ['page' => $account->name], [], 'Facebook');
        }
    }

    /**
     * Wpis na stronie: z grafiką PNG (zdjęcie z opisem) albo sam tekst z linkiem. Zwraca zapis w dzienniku
     * (status published albo failed z komunikatem), nie rzuca wyjątków. $networks: wybór sieci z kolejki (null = wszystkie).
     *
     * @param  list<string>|null  $networks
     */
    public static function publish(string $message, ?string $png = null, ?string $link = null, string $kind = SocialPost::MANUAL, ?int $matchdayId = null, ?int $userId = null, ?array $networks = null): SocialPost
    {
        // Tylko Instagram (wybór z kolejki publikacji): bez wpisu na Facebooku.
        if (! self::wants($networks, 'facebook')) {
            return self::onlyInstagram($message, $png !== null ? [$png] : [], $link, $kind, $matchdayId, $userId, $networks);
        }
        $message = self::signed($message);
        $post = new SocialPost([
            'provider' => self::PROVIDER,
            'kind' => $kind,
            'matchday_id' => $matchdayId,
            'user_id' => $userId,
            'message' => $message,
        ]);

        try {
            $account = self::account();
            if (! self::configured() || ! $account) {
                throw new RuntimeException(__('The Facebook page is not connected.'));
            }

            if ($png !== null) {
                // Link w opisie zdjęcia (Facebook pokazuje go jako klikalny).
                $caption = $link ? $message."\n\n".$link : $message;
                $response = Http::asMultipart()->timeout(60)
                    ->attach('source', $png, 'lechtyper.png', ['Content-Type' => 'image/png'])
                    ->post(self::url($account->account_id.'/photos'), ['message' => $caption, 'access_token' => $account->token]);
            } else {
                $response = Http::asForm()->timeout(30)
                    ->post(self::url($account->account_id.'/feed'), array_filter(['message' => $message, 'link' => $link, 'access_token' => $account->token]));
            }

            $data = $response->json() ?? [];
            if ($response->failed() || isset($data['error'])) {
                throw new RuntimeException((string) ($data['error']['message'] ?? 'HTTP '.$response->status()));
            }

            $post->forceFill(['status' => SocialPost::PUBLISHED, 'external_id' => (string) ($data['post_id'] ?? $data['id'] ?? '')]);
        } catch (Throwable $e) {
            $post->forceFill(['status' => SocialPost::FAILED, 'error' => mb_substr($e->getMessage(), 0, 500)]);
        }

        $post->save();

        // Ta sama grafika z tym samym opisem na Instagramie (tylko wpisy z grafiką, gdy Instagram jest włączony).
        if ($png !== null && Instagram::enabled() && self::wants($networks, 'instagram')) {
            Instagram::publish($link ? $message."\n\n".$link : $message, $png, $kind, $matchdayId, $userId);
        }
        // Threads: ten sam wpis, także bez grafiki (sam tekst z linkiem).
        if (Threads::enabled() && self::wants($networks, 'threads')) {
            Threads::publishMany($link ? $message."\n\n".$link : $message, $png !== null ? [$png] : [], $kind, $matchdayId, $userId);
        }

        return $post;
    }

    /**
     * Wpis z kilkoma grafikami (album na stronie, karuzela na Instagramie), np. długa lista podzielona na części:
     * zdjęcia idą najpierw jako nieopublikowane, potem jeden wpis na osi czasu z attached_media.
     * Jedna grafika albo żadna: zwykły publish().
     *
     * @param  list<string>  $pngs
     * @param  list<string>|null  $networks
     */
    public static function publishMany(string $message, array $pngs, ?string $link = null, string $kind = SocialPost::MANUAL, ?int $matchdayId = null, ?int $userId = null, ?array $networks = null): SocialPost
    {
        if (count($pngs) <= 1) {
            return self::publish($message, $pngs[0] ?? null, $link, $kind, $matchdayId, $userId, $networks);
        }
        if (! self::wants($networks, 'facebook')) {
            return self::onlyInstagram($message, $pngs, $link, $kind, $matchdayId, $userId, $networks);
        }

        $message = self::signed($message);
        $caption = $link ? $message."\n\n".$link : $message;
        $post = new SocialPost(['provider' => self::PROVIDER, 'kind' => $kind, 'matchday_id' => $matchdayId, 'user_id' => $userId, 'message' => $message]);

        try {
            $account = self::account();
            if (! self::configured() || ! $account) {
                throw new RuntimeException(__('The Facebook page is not connected.'));
            }

            $media = [];
            foreach ($pngs as $i => $png) {
                $response = Http::asMultipart()->timeout(60)
                    ->attach('source', $png, 'lechtyper-'.($i + 1).'.png', ['Content-Type' => 'image/png'])
                    ->post(self::url($account->account_id.'/photos'), ['published' => 'false', 'access_token' => $account->token]);
                $data = $response->json() ?? [];
                if ($response->failed() || isset($data['error']) || empty($data['id'])) {
                    throw new RuntimeException((string) ($data['error']['message'] ?? 'HTTP '.$response->status()));
                }
                $media['attached_media['.$i.']'] = json_encode(['media_fbid' => (string) $data['id']]);
            }

            $response = Http::asForm()->timeout(30)
                ->post(self::url($account->account_id.'/feed'), ['message' => $caption, 'access_token' => $account->token] + $media);
            $data = $response->json() ?? [];
            if ($response->failed() || isset($data['error'])) {
                throw new RuntimeException((string) ($data['error']['message'] ?? 'HTTP '.$response->status()));
            }

            $post->forceFill(['status' => SocialPost::PUBLISHED, 'external_id' => (string) ($data['id'] ?? '')]);
        } catch (Throwable $e) {
            $post->forceFill(['status' => SocialPost::FAILED, 'error' => mb_substr($e->getMessage(), 0, 500)]);
        }

        $post->save();

        if (Instagram::enabled() && self::wants($networks, 'instagram')) {
            Instagram::publishMany($caption, $pngs, $kind, $matchdayId, $userId);
        }
        if (Threads::enabled() && self::wants($networks, 'threads')) {
            Threads::publishMany($caption, $pngs, $kind, $matchdayId, $userId);
        }

        return $post;
    }

    /**
     * Wybór sieci z kolejki publikacji: null = wszystkie (Instagram dalej tylko, gdy jest włączony).
     *
     * @param  list<string>|null  $networks
     */
    public static function wants(?array $networks, string $network): bool
    {
        return $networks === null || in_array($network, $networks, true);
    }

    /**
     * Wpis bez Facebooka (odznaczony w kolejce): na Instagramie (tylko z grafiką) i/lub na Threads. Zwraca pierwszy
     * zapis w dzienniku. Gdy nie ma gdzie publikować: nieudany wpis z wyjaśnieniem, żeby kolejka pokazała błąd
     * zamiast cicho nic nie zrobić.
     *
     * @param  list<string>  $pngs
     * @param  list<string>|null  $networks
     */
    private static function onlyInstagram(string $message, array $pngs, ?string $link, string $kind, ?int $matchdayId, ?int $userId, ?array $networks): SocialPost
    {
        $caption = $link ? self::signed($message)."\n\n".$link : $message;
        $posts = [];
        if ($pngs !== [] && Instagram::enabled() && self::wants($networks, 'instagram')) {
            $posts[] = Instagram::publishMany($caption, $pngs, $kind, $matchdayId, $userId);
        }
        if (Threads::enabled() && self::wants($networks, 'threads')) {
            $posts[] = Threads::publishMany($caption, $pngs, $kind, $matchdayId, $userId);
        }
        if ($posts !== []) {
            // Wynik dla kolejki: nieudany, jeśli którakolwiek sieć odrzuciła wpis (żeby było widać błąd).
            return collect($posts)->first(fn (SocialPost $p) => $p->status === SocialPost::FAILED) ?? $posts[0];
        }

        $post = new SocialPost(['provider' => Instagram::PROVIDER, 'kind' => $kind, 'matchday_id' => $matchdayId, 'user_id' => $userId, 'message' => self::signed($message)]);
        $post->forceFill(['status' => SocialPost::FAILED, 'error' => __('No network chosen for this post (or Instagram is off).')])->save();

        return $post;
    }

    /** Podpis każdego wpisu: hashtag gry i adres strony (dopisane w ostatniej linii, gdy ich brakuje). */
    public static function signed(string $message): string
    {
        $message = trim($message);
        $hashtag = filled(config('club.hashtag')) ? '#'.config('club.hashtag') : null;
        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: null;

        $missing = array_filter([
            $hashtag && ! str_contains(mb_strtolower($message), mb_strtolower($hashtag)) ? $hashtag : null,
            $host && ! str_contains(mb_strtolower($message), mb_strtolower($host)) ? $host : null,
        ]);

        return $missing === [] ? $message : trim($message."\n\n".implode(' ', $missing));
    }

    private static function version(): string
    {
        return (string) config('services.facebook.graph_version', 'v23.0');
    }

    public static function url(string $path): string
    {
        return 'https://graph.facebook.com/'.self::version().'/'.ltrim($path, '/');
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public static function get(string $path, array $query): array
    {
        $response = Http::timeout(20)->get(self::url($path), $query);
        $data = $response->json() ?? [];
        if ($response->failed() || isset($data['error'])) {
            throw new RuntimeException((string) ($data['error']['message'] ?? 'HTTP '.$response->status()));
        }

        return $data;
    }
}
