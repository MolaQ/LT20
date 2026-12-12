<?php

namespace App\Support;

use App\Models\SocialAccount;
use App\Models\SocialPost;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Instagram gry (03.12.2026): konto firmowe połączone z fanpage'em, publikowane przez tę samą aplikację Meta.
 *  - po podłączeniu strony (Facebook::connect) szukamy jej instagram_business_account i zapisujemy go z tokenem strony,
 *  - każdy wpis z grafiką na Facebooku idzie też tutaj (Facebook::publish), dopóki przełącznik w panelu jest włączony,
 *  - Instagram przyjmuje tylko JPEG z publicznego adresu: PNG zamieniamy na JPEG, kładziemy na chwilę pod
 *    /media/ig/{losowa nazwa}.jpg, tworzymy kontener (POST /{ig}/media), czekamy na FINISHED i publikujemy
 *    (POST /{ig}/media_publish); plik znika zaraz potem.
 */
final class Instagram
{
    public const PROVIDER = 'instagram';

    /** Katalog plików JPEG dla Instagrama (storage/app/social-ig). */
    public const DIR = 'social-ig';

    /** Najwięcej grafik w karuzeli Instagrama. */
    public const CAROUSEL_MAX = 10;

    /** Kody błędów Meta oznaczające limit zapytań (aplikacji, użytkownika, konta Instagram). */
    private const LIMIT_CODES = [4, 17, 32, 613, 80002];

    /** Przerwa po limicie: tyle minut nie wysyłamy nic na Instagram, potem kolejna próba. */
    public const PAUSE_MINUTES = 60;

    private const PAUSE_KEY = 'instagram:paused-until';

    /**
     * Utrata dostępu do konta Instagram (12.12.2026): token strony unieważniony, odebrane uprawnienie
     * instagram_content_publish, konto odłączone od strony albo zablokowane przez Meta. Meta odpowiada wtedy np.
     * „Unsupported post request. Object with ID … does not exist” (kod 100, podkod 33) albo kodem 190/10/2xx.
     * Kolejne próby nic nie dadzą, więc przez ten czas nie wysyłamy nic na Instagram (każdy wpis od razu dostaje
     * czytelny błąd), a ponowne połączenie strony (linkFromPage) zdejmuje blokadę.
     */
    public const DENIED_HOURS = 6;

    private const DENIED_KEY = 'instagram:denied';

    /** Czy ostatnia próba publikacji skończyła się limitem albo trwającą przerwą (wtedy wpis wraca do kolejki). */
    public static bool $limited = false;

    public static function limited(): bool
    {
        return self::$limited;
    }

    /** Koniec przerwy po limicie zapytań albo null, gdy Instagram przyjmuje wpisy. */
    public static function pausedUntil(): ?Carbon
    {
        $until = Cache::get(self::PAUSE_KEY);

        return $until && Carbon::parse($until)->isFuture() ? Carbon::parse($until) : null;
    }

    /** Komunikat Meta z chwili utraty dostępu do konta albo null, gdy dostęp jest. */
    public static function denied(): ?string
    {
        $message = Cache::get(self::DENIED_KEY);

        return is_string($message) && $message !== '' ? $message : null;
    }

    public static function account(): ?SocialAccount
    {
        return SocialAccount::where('provider', self::PROVIDER)->first();
    }

    /** Czy publikować na Instagramie (klucze, połączone konto i włączony przełącznik). */
    public static function enabled(): bool
    {
        $account = self::account();

        return Facebook::configured() && $account !== null && $account->enabled;
    }

    /** Konto Instagram połączone ze stroną: zapis albo usunięcie, gdy strona go nie ma. Nie rzuca wyjątków. */
    public static function linkFromPage(SocialAccount $page): ?SocialAccount
    {
        try {
            $data = Facebook::get($page->account_id, ['fields' => 'instagram_business_account{id,username}', 'access_token' => $page->token]);
        } catch (Throwable $e) {
            report($e);

            return self::account();
        }

        $ig = $data['instagram_business_account'] ?? null;
        if (! is_array($ig) || empty($ig['id'])) {
            self::account()?->delete();

            return null;
        }

        Cache::forget(self::DENIED_KEY);

        return SocialAccount::updateOrCreate(['provider' => self::PROVIDER], [
            'account_id' => (string) $ig['id'],
            'name' => '@'.ltrim((string) ($ig['username'] ?? $ig['id']), '@'),
            'token' => $page->token,
            'connected_by' => $page->connected_by,
        ]);
    }

    public static function publish(string $caption, string $png, string $kind = SocialPost::MANUAL, ?int $matchdayId = null, ?int $userId = null): SocialPost
    {
        return self::publishMany($caption, [$png], $kind, $matchdayId, $userId);
    }

    /**
     * Wpis z jedną grafiką albo karuzelą (2–10 grafik, np. długa lista podzielona na części):
     * każda grafika to kontener z is_carousel_item, potem kontener CAROUSEL z listą dzieci i podpisem.
     *
     * @param  list<string>  $pngs
     */
    public static function publishMany(string $caption, array $pngs, string $kind = SocialPost::MANUAL, ?int $matchdayId = null, ?int $userId = null): SocialPost
    {
        $post = new SocialPost([
            'provider' => self::PROVIDER,
            'kind' => $kind,
            'matchday_id' => $matchdayId,
            'user_id' => $userId,
            'message' => Facebook::signed($caption),
        ]);
        $files = [];
        self::$limited = false;

        try {
            // Po limicie zapytań Meta nie wysyłamy nic do końca przerwy: każda próba też liczy się do limitu.
            if ($until = self::pausedUntil()) {
                self::$limited = true;
                throw new RuntimeException(__('Instagram request limit reached. Next attempt after :time.', ['time' => $until->format('H:i')]));
            }

            // Po utracie dostępu do konta nie próbujemy dalej: wszystkie wpisy dostałyby ten sam błąd.
            if (self::denied() !== null) {
                throw new RuntimeException(self::deniedMessage((string) self::denied()));
            }

            $account = self::account();
            if (! $account) {
                throw new RuntimeException(__('Instagram is not connected.'));
            }

            $pngs = array_slice($pngs, 0, self::CAROUSEL_MAX);
            $carousel = count($pngs) > 1;
            $children = [];
            foreach ($pngs as $png) {
                $name = Str::random(40).'.jpg';
                $files[] = $file = self::DIR.'/'.$name;
                Storage::disk('local')->put($file, self::jpeg($png));
                $data = ['image_url' => route('instagram.image', ['name' => $name]), 'access_token' => $account->token];
                $data += $carousel ? ['is_carousel_item' => 'true'] : ['caption' => mb_substr($post->message, 0, 2200)];
                $id = self::post($account->account_id.'/media', $data)['id'] ?? null;
                if (! $id) {
                    throw new RuntimeException('Instagram: no media container');
                }
                self::waitFor((string) $id, $account->token);
                $children[] = (string) $id;
            }

            $container = $children[0] ?? null;
            if ($carousel) {
                $container = self::post($account->account_id.'/media', [
                    'media_type' => 'CAROUSEL',
                    'children' => implode(',', $children),
                    'caption' => mb_substr($post->message, 0, 2200),
                    'access_token' => $account->token,
                ])['id'] ?? null;
                if (! $container) {
                    throw new RuntimeException('Instagram: no carousel container');
                }
                self::waitFor((string) $container, $account->token);
            }
            if (! $container) {
                throw new RuntimeException('Instagram: no media container');
            }

            $mediaId = self::post($account->account_id.'/media_publish', ['creation_id' => $container, 'access_token' => $account->token])['id'] ?? null;
            if (! $mediaId) {
                throw new RuntimeException('Instagram: not published');
            }

            $permalink = null;
            try {
                $permalink = Facebook::get((string) $mediaId, ['fields' => 'permalink', 'access_token' => $account->token])['permalink'] ?? null;
            } catch (Throwable) {
                // Bez adresu wpis i tak jest opublikowany.
            }

            $post->forceFill(['status' => SocialPost::PUBLISHED, 'external_id' => $permalink ?: (string) $mediaId]);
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

    /** Instagram pobiera obrazek w tle: czekamy, aż kontener będzie gotowy (zwykle od razu). */
    private static function waitFor(string $container, string $token): void
    {
        for ($i = 0; $i < 10; $i++) {
            $status = self::get($container, ['fields' => 'status_code', 'access_token' => $token])['status_code'] ?? 'FINISHED';
            if ($status === 'FINISHED') {
                return;
            }
            if ($status === 'ERROR' || $status === 'EXPIRED') {
                throw new RuntimeException('Instagram: '.$status);
            }
            sleep(3);
        }
    }

    /**
     * Grafika na Instagram: pion 4:5 (1080×1350), bo Instagram przyjmuje proporcje od 4:5 do 1,91:1, a pion zajmuje
     * w kanale najwięcej miejsca. Cała grafika na środku (nic nie jest ucinane), wokół tło w barwach klubu
     * (gradient deep → primary z config/club.php), na dole logo gry. Wynik w JPEG (Instagram nie przyjmuje PNG).
     */
    public static function jpeg(string $png): string
    {
        if (! function_exists('imagecreatefromstring') || ! ($src = @imagecreatefromstring($png))) {
            return $png;
        }

        // Grafika już w proporcjach 4:5 (np. seria po kolejce, App\Support\RecapImage): tylko zamiana na JPEG.
        if (abs(imagesx($src) / max(1, imagesy($src)) - 0.8) < 0.01) {
            $jpg = imagecreatetruecolor(imagesx($src), imagesy($src));
            imagefill($jpg, 0, 0, (int) imagecolorallocate($jpg, 255, 255, 255));
            imagecopy($jpg, $src, 0, 0, 0, 0, imagesx($src), imagesy($src));
            ob_start();
            imagejpeg($jpg, null, 92);

            return (string) ob_get_clean();
        }

        $width = 1080;
        $height = 1350;
        $margin = 48;
        $logoSize = 96;
        $canvas = imagecreatetruecolor($width, $height);

        // Tło: pionowy gradient z barwy ciemnej do barwy klubu.
        [$r1, $g1, $b1] = self::rgb((string) config('club.colors.deep', '#071228'));
        [$r2, $g2, $b2] = self::rgb((string) config('club.colors.primary', '#0b4ea2'));
        for ($y = 0; $y < $height; $y++) {
            $t = $y / ($height - 1);
            $color = (int) imagecolorallocate($canvas, self::mix($r1, $r2, $t), self::mix($g1, $g2, $t), self::mix($b1, $b2, $t));
            imageline($canvas, 0, $y, $width - 1, $y, $color);
        }

        // Grafika dopasowana do pola nad logo, z zachowaniem proporcji.
        $w = imagesx($src);
        $h = imagesy($src);
        $boxW = $width - 2 * $margin;
        $boxH = $height - 2 * $margin - $logoSize - $margin / 2;
        $scale = min($boxW / $w, $boxH / $h);
        $dw = (int) round($w * $scale);
        $dh = (int) round($h * $scale);
        $dx = (int) round(($width - $dw) / 2);
        $dy = (int) round($margin + ($boxH - $dh) / 2);
        // Przezroczyste fragmenty PNG na białym tle, jak w podglądzie udostępniania.
        imagefilledrectangle($canvas, $dx, $dy, $dx + $dw - 1, $dy + $dh - 1, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $src, $dx, $dy, 0, 0, $dw, $dh, $w, $h);

        $logoPath = public_path((string) config('club.logo', 'images/lechtyper-logo.png'));
        if (is_file($logoPath) && ($logo = @imagecreatefromstring((string) file_get_contents($logoPath)))) {
            imagealphablending($canvas, true);
            imagecopyresampled($canvas, $logo, (int) (($width - $logoSize) / 2), $height - $margin - $logoSize, 0, 0, $logoSize, $logoSize, imagesx($logo), imagesy($logo));
        }

        ob_start();
        imagejpeg($canvas, null, 92);

        return (string) ob_get_clean();
    }

    /**
     * Składowa barwy w punkcie $t gradientu (0–1).
     *
     * @return int<0, 255>
     */
    private static function mix(int $from, int $to, float $t): int
    {
        return max(0, min(255, (int) round($from + ($to - $from) * $t)));
    }

    /** @return array{int, int, int} */
    private static function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }

        return [(int) hexdec(substr($hex, 0, 2)), (int) hexdec(substr($hex, 2, 2)), (int) hexdec(substr($hex, 4, 2))];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function post(string $path, array $data): array
    {
        return self::check(Http::asForm()->timeout(60)->post(Facebook::url($path), $data));
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private static function get(string $path, array $query): array
    {
        return self::check(Http::timeout(20)->get(Facebook::url($path), $query));
    }

    /**
     * Błąd Meta jako wyjątek; limit zapytań włącza przerwę dla Instagrama (PAUSE_MINUTES).
     *
     * @return array<string, mixed>
     */
    private static function check(Response $response): array
    {
        $json = $response->json() ?? [];
        if ($response->failed() || isset($json['error'])) {
            $code = (int) ($json['error']['code'] ?? 0);
            if (in_array($code, self::LIMIT_CODES, true) || $response->status() === 429) {
                self::$limited = true;
                $until = now()->addMinutes(self::PAUSE_MINUTES);
                Cache::put(self::PAUSE_KEY, $until->toIso8601String(), $until);
            }
            $message = (string) ($json['error']['message'] ?? 'HTTP '.$response->status());
            $subcode = (int) ($json['error']['error_subcode'] ?? 0);
            if ($code === 190 || $code === 10 || ($code >= 200 && $code < 300) || ($code === 100 && $subcode === 33)) {
                Cache::put(self::DENIED_KEY, $message, now()->addHours(self::DENIED_HOURS));
                throw new RuntimeException(self::deniedMessage($message));
            }
            throw new RuntimeException($message);
        }

        return $json;
    }

    /** Błąd wpisu po utracie dostępu: co zrobić i oryginalny komunikat Meta. */
    private static function deniedMessage(string $meta): string
    {
        return __('Instagram: no access to the account. Reconnect the Facebook page in the panel (with Instagram ticked) and check the account in Meta Business. Meta: :message', ['message' => $meta]);
    }
}
