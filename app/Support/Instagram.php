<?php

namespace App\Support;

use App\Models\SocialAccount;
use App\Models\SocialPost;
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

        return SocialAccount::updateOrCreate(['provider' => self::PROVIDER], [
            'account_id' => (string) $ig['id'],
            'name' => '@'.ltrim((string) ($ig['username'] ?? $ig['id']), '@'),
            'token' => $page->token,
            'connected_by' => $page->connected_by,
        ]);
    }

    public static function publish(string $caption, string $png, string $kind = SocialPost::MANUAL, ?int $matchdayId = null, ?int $userId = null): SocialPost
    {
        $post = new SocialPost([
            'provider' => self::PROVIDER,
            'kind' => $kind,
            'matchday_id' => $matchdayId,
            'user_id' => $userId,
            'message' => Facebook::signed($caption),
        ]);
        $file = null;

        try {
            $account = self::account();
            if (! $account) {
                throw new RuntimeException(__('Instagram is not connected.'));
            }

            $name = Str::random(40).'.jpg';
            $file = self::DIR.'/'.$name;
            Storage::disk('local')->put($file, self::jpeg($png));

            $container = self::post($account->account_id.'/media', [
                'image_url' => route('instagram.image', ['name' => $name]),
                'caption' => mb_substr($post->message, 0, 2200),
                'access_token' => $account->token,
            ])['id'] ?? null;
            if (! $container) {
                throw new RuntimeException('Instagram: no media container');
            }

            // Instagram pobiera obrazek w tle: czekamy, aż kontener będzie gotowy (zwykle od razu).
            for ($i = 0; $i < 10; $i++) {
                $status = Facebook::get((string) $container, ['fields' => 'status_code', 'access_token' => $account->token])['status_code'] ?? 'FINISHED';
                if ($status === 'FINISHED') {
                    break;
                }
                if ($status === 'ERROR' || $status === 'EXPIRED') {
                    throw new RuntimeException('Instagram: '.$status);
                }
                sleep(3);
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
            if ($file) {
                Storage::disk('local')->delete($file);
            }
        }

        $post->save();

        return $post;
    }

    /** PNG (także z przezroczystością) jako JPEG na białym tle; bez GD wysyłamy oryginał. */
    public static function jpeg(string $png): string
    {
        if (! function_exists('imagecreatefromstring') || ! ($src = @imagecreatefromstring($png))) {
            return $png;
        }

        $w = imagesx($src);
        $h = imagesy($src);
        $jpg = imagecreatetruecolor($w, $h);
        imagefill($jpg, 0, 0, (int) imagecolorallocate($jpg, 255, 255, 255));
        imagecopy($jpg, $src, 0, 0, 0, 0, $w, $h);
        ob_start();
        imagejpeg($jpg, null, 92);

        return (string) ob_get_clean();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function post(string $path, array $data): array
    {
        $response = Http::asForm()->timeout(60)->post(Facebook::url($path), $data);
        $json = $response->json() ?? [];
        if ($response->failed() || isset($json['error'])) {
            throw new RuntimeException((string) ($json['error']['message'] ?? 'HTTP '.$response->status()));
        }

        return $json;
    }
}
