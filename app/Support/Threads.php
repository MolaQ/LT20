<?php

namespace App\Support;

use App\Models\SocialAccount;
use App\Models\SocialPost;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Threads gry (15.12.2026): oficjalne API Threads od Meta, ta sama aplikacja co Facebook, ale osobny Threads App ID.
 *  - admin klika „Połącz z Threads”, loguje się kontem Threads gry i wraca na callback,
 *  - kod wymieniamy na krótki token (1 h), a ten na długi (60 dni); co tydzień odświeżamy go (threads:refresh),
 *  - każdy wpis z kolejki publikacji idzie też tutaj (Facebook::publish/publishMany), dopóki przełącznik jest włączony
 *    i w kolejce nie odznaczono „TH”,
 *  - grafika: JPEG z chwilowego publicznego adresu (ten sam co Instagram, /media/ig/…), kontener IMAGE albo karuzela
 *    (do 20 grafik), po ok. 30 s publikacja (threads_publish); wpis bez grafiki to kontener TEXT.
 * Wpis na Threads ma najwyżej 500 znaków, więc dłuższy opis skracamy (podpis z adresem gry zostaje).
 */
final class Threads
{
    public const PROVIDER = 'threads';

    public const SCOPES = ['threads_basic', 'threads_content_publish'];

    /** Najwięcej grafik w karuzeli Threads. */
    public const CAROUSEL_MAX = 20;

    /** Najwięcej znaków we wpisie. */
    public const TEXT_MAX = 500;

    /** Token odświeżamy, gdy zostało mniej niż tyle dni ważności (pełny token ma 60 dni). */
    private const REFRESH_DAYS = 53;

    private const API = 'https://graph.threads.com/v1.0/';

    public static function configured(): bool
    {
        return filled(config('services.threads.app_id')) && filled(config('services.threads.app_secret'));
    }

    public static function account(): ?SocialAccount
    {
        return SocialAccount::where('provider', self::PROVIDER)->first();
    }

    /** Czy publikować na Threads (klucze, połączone konto, ważny token i włączony przełącznik). */
    public static function enabled(): bool
    {
        $account = self::account();

        return self::configured() && $account !== null && $account->enabled
            && ($account->token_expires_at === null || $account->token_expires_at->isFuture());
    }

    public static function redirectUri(): string
    {
        return route('dashboard.threads.callback');
    }

    public static function loginUrl(string $state): string
    {
        return 'https://threads.com/oauth/authorize?'.http_build_query([
            'client_id' => config('services.threads.app_id'),
            'redirect_uri' => self::redirectUri(),
            'scope' => implode(',', self::SCOPES),
            'response_type' => 'code',
            'state' => $state,
        ]);
    }

    /** Kod z callbacku → długi token i profil Threads zapisane jako konto gry. Rzuca wyjątek z komunikatem Meta. */
    public static function connect(string $code, ?int $userId): SocialAccount
    {
        $short = self::check(Http::asForm()->timeout(20)->post(self::API.'oauth/access_token', [
            'client_id' => config('services.threads.app_id'),
            'client_secret' => config('services.threads.app_secret'),
            'grant_type' => 'authorization_code',
            'redirect_uri' => self::redirectUri(),
            'code' => $code,
        ]));
        if (empty($short['access_token'])) {
            throw new RuntimeException('Threads: no access token');
        }

        $long = self::check(Http::timeout(20)->get(self::API.'access_token', [
            'grant_type' => 'th_exchange_token',
            'client_secret' => config('services.threads.app_secret'),
            'access_token' => $short['access_token'],
        ]));
        $token = (string) ($long['access_token'] ?? $short['access_token']);

        $me = self::check(Http::timeout(20)->get(self::API.'me', ['fields' => 'id,username', 'access_token' => $token]));

        $account = SocialAccount::updateOrCreate(['provider' => self::PROVIDER], [
            'account_id' => (string) ($me['id'] ?? $short['user_id'] ?? ''),
            'name' => '@'.ltrim((string) ($me['username'] ?? $me['id'] ?? 'threads'), '@'),
            'token' => $token,
            'token_expires_at' => now()->addSeconds((int) ($long['expires_in'] ?? 3600)),
            'connected_by' => $userId,
        ]);
        Audit::log('social.connected', null, [], ['page' => $account->name], 'Threads');

        return $account;
    }

    public static function disconnect(): void
    {
        if ($account = self::account()) {
            $account->delete();
            Audit::log('social.disconnected', null, ['page' => $account->name], [], 'Threads');
        }
    }

    /**
     * Odświeżenie długiego tokenu (raz dziennie z harmonogramu, działa najwcześniej dobę po poprzednim).
     * Zwraca true, gdy token odświeżono. Nie rzuca wyjątków.
     */
    public static function refresh(): bool
    {
        $account = self::account();
        if (! $account || ! self::configured() || ! $account->token_expires_at) {
            return false;
        }
        if ($account->token_expires_at->isPast() || $account->token_expires_at->gt(now()->addDays(self::REFRESH_DAYS))) {
            return false;
        }

        try {
            $data = self::check(Http::timeout(20)->get(self::API.'refresh_access_token', [
                'grant_type' => 'th_refresh_token',
                'access_token' => $account->token,
            ]));
        } catch (Throwable $e) {
            report($e);

            return false;
        }
        if (empty($data['access_token'])) {
            return false;
        }
        $account->forceFill([
            'token' => (string) $data['access_token'],
            'token_expires_at' => now()->addSeconds((int) ($data['expires_in'] ?? 60 * 86400)),
        ])->save();

        return true;
    }

    /**
     * Wpis z grafiką, karuzelą (2–20 grafik) albo sam tekst. Zwraca zapis w dzienniku, nie rzuca wyjątków.
     *
     * @param  list<string>  $pngs
     */
    public static function publishMany(string $text, array $pngs, string $kind = SocialPost::MANUAL, ?int $matchdayId = null, ?int $userId = null): SocialPost
    {
        $text = self::fit(Facebook::signed($text));
        $post = new SocialPost(['provider' => self::PROVIDER, 'kind' => $kind, 'matchday_id' => $matchdayId, 'user_id' => $userId, 'message' => $text]);
        $files = [];

        try {
            $account = self::account();
            if (! $account || ! self::configured()) {
                throw new RuntimeException(__('Threads is not connected.'));
            }
            if ($account->token_expires_at && $account->token_expires_at->isPast()) {
                throw new RuntimeException(__('The Threads login expired. Reconnect Threads in the panel.'));
            }

            $pngs = array_slice($pngs, 0, self::CAROUSEL_MAX);
            $carousel = count($pngs) > 1;
            $children = [];
            foreach ($pngs as $png) {
                $name = Str::random(40).'.jpg';
                $files[] = $file = Instagram::DIR.'/'.$name;
                Storage::disk('local')->put($file, self::jpeg($png));
                $data = ['media_type' => 'IMAGE', 'image_url' => route('instagram.image', ['name' => $name]), 'access_token' => $account->token];
                $data += $carousel ? ['is_carousel_item' => 'true'] : ['text' => $text];
                $children[] = self::container($account, $data);
            }

            $container = match (true) {
                $carousel => self::container($account, ['media_type' => 'CAROUSEL', 'children' => implode(',', $children), 'text' => $text, 'access_token' => $account->token]),
                $children !== [] => $children[0],
                default => self::container($account, ['media_type' => 'TEXT', 'text' => $text, 'access_token' => $account->token]),
            };

            $id = self::check(Http::asForm()->timeout(60)->post(self::API.$account->account_id.'/threads_publish', [
                'creation_id' => $container,
                'access_token' => $account->token,
            ]))['id'] ?? null;
            if (! $id) {
                throw new RuntimeException('Threads: not published');
            }

            $permalink = null;
            try {
                $permalink = self::check(Http::timeout(20)->get(self::API.$id, ['fields' => 'permalink', 'access_token' => $account->token]))['permalink'] ?? null;
            } catch (Throwable) {
                // Bez adresu wpis i tak jest opublikowany.
            }

            $post->forceFill(['status' => SocialPost::PUBLISHED, 'external_id' => $permalink ?: (string) $id]);
        } catch (Throwable $e) {
            $post->forceFill(['status' => SocialPost::FAILED, 'error' => mb_substr($e->getMessage(), 0, 500)]);
        } finally {
            foreach ($files as $file) {
                Storage::disk('local')->delete($file);
            }
        }

        $post->save();

        return $post;
    }

    /**
     * Opis skrócony do limitu Threads: ostatnia linia (hashtag i adres gry) zostaje, środek kończy się wielokropkiem.
     * Zapas 20 znaków, bo Meta liczy emoji po bajtach.
     */
    public static function fit(string $text): string
    {
        $limit = self::TEXT_MAX - 20;
        if (mb_strlen($text) <= $limit) {
            return $text;
        }
        $lines = preg_split('/\R/u', $text) ?: [$text];
        $signature = count($lines) > 1 ? (string) array_pop($lines) : '';
        $body = trim(implode("\n", $lines));
        $room = $limit - mb_strlen($signature) - 3;

        return rtrim(mb_substr($body, 0, max(0, $room))).'…'.($signature !== '' ? "\n\n".$signature : '');
    }

    /**
     * Kontener wpisu; czekamy, aż Threads pobierze grafikę (status FINISHED), najwyżej ok. 60 s.
     *
     * @param  array<string, string>  $data
     */
    private static function container(SocialAccount $account, array $data): string
    {
        $id = (string) (self::check(Http::asForm()->timeout(60)->post(self::API.$account->account_id.'/threads', $data))['id'] ?? '');
        if ($id === '') {
            throw new RuntimeException('Threads: no media container');
        }
        for ($i = 0; $i < 20; $i++) {
            $status = self::check(Http::timeout(20)->get(self::API.$id, ['fields' => 'status,error_message', 'access_token' => $account->token]));
            $state = (string) ($status['status'] ?? 'FINISHED');
            if ($state === 'FINISHED' || $state === 'PUBLISHED') {
                return $id;
            }
            if ($state === 'ERROR' || $state === 'EXPIRED') {
                throw new RuntimeException('Threads: '.($status['error_message'] ?? $state));
            }
            sleep(3);
        }

        return $id;
    }

    /** PNG z gry jako JPEG (mniejszy plik, Threads przyjmuje do 8 MB i szerokość 320–1440 px). */
    private static function jpeg(string $png): string
    {
        if (! function_exists('imagecreatefromstring') || ! ($src = @imagecreatefromstring($png))) {
            return $png;
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $scale = $w > 1440 ? 1440 / $w : 1;
        $dw = max(1, (int) round($w * $scale));
        $dh = max(1, (int) round($h * $scale));
        $jpg = imagecreatetruecolor($dw, $dh);
        imagefill($jpg, 0, 0, (int) imagecolorallocate($jpg, 255, 255, 255));
        imagecopyresampled($jpg, $src, 0, 0, 0, 0, $dw, $dh, $w, $h);
        ob_start();
        imagejpeg($jpg, null, 92);

        return (string) ob_get_clean();
    }

    /**
     * Błąd API Threads jako wyjątek z komunikatem Meta.
     *
     * @return array<string, mixed>
     */
    private static function check(Response $response): array
    {
        $json = $response->json() ?? [];
        if ($response->failed() || isset($json['error']) || isset($json['error_message'])) {
            throw new RuntimeException('Threads: '.(string) ($json['error']['message'] ?? $json['error_message'] ?? 'HTTP '.$response->status()));
        }

        return $json;
    }

    /** Czy token wygasa w ciągu tygodnia (ostrzeżenie w panelu). */
    public static function expiresSoon(): ?Carbon
    {
        $at = self::account()?->token_expires_at;

        return $at && $at->lt(now()->addDays(7)) ? $at : null;
    }
}
