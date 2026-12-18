<?php

namespace App\Support;

use GdImage;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Lżejsze wersje wgranych grafik (banery sezonu i partnerów) dla szybkiej strony na telefonie (PageSpeed, LCP).
 * Z pliku w storage/app/public robi kopie WebP w kilku szerokościach (storage/app/public/responsive/…) i podaje
 * je jako srcset, a przeglądarka bierze najmniejszą wystarczającą dla ekranu. Kopie robią się raz, przy pierwszym
 * wyświetleniu; nazwa zawiera skrót ścieżki, rozmiaru i daty pliku, więc podmiana grafiki robi nowe kopie,
 * a stare adresy mogą leżeć w pamięci przeglądarki rok (public/.htaccess).
 * Bez GD z WebP, przy obcym adresie albo braku pliku wszystko zostaje po staremu (tylko oryginał).
 */
final class ResponsiveImage
{
    /** Szerokości kopii (px); szersze od oryginału są pomijane, a oryginał (do 1920) dostaje kopię w pełnym rozmiarze. */
    public const WIDTHS = [480, 800, 1200, 1600];

    public const MAX_WIDTH = 1920;

    private const DIR = 'responsive';

    private const QUALITY = 78;

    private const MAX_PIXELS = 20_000_000;

    /**
     * Atrybuty <img> dla adresu z asset('storage/…'): srcset (albo null) i wymiary oryginału (do width/height).
     * $widths i $max zmienia się dla małych grafik (np. logo sponsora 80 px: [96, 160], 240).
     *
     * @param  list<int>  $widths
     * @return array{srcset: string|null, width: int|null, height: int|null}
     */
    public static function forUrl(?string $url, array $widths = self::WIDTHS, int $max = self::MAX_WIDTH): array
    {
        $none = ['srcset' => null, 'width' => null, 'height' => null];
        if (blank($url)) {
            return $none;
        }

        $prefix = rtrim(asset('storage'), '/').'/';
        if (! str_starts_with($url, $prefix)) {
            return $none;
        }

        $path = ltrim(rawurldecode(substr($url, strlen($prefix))), '/');
        if ($path === '' || str_contains($path, '..') || str_starts_with($path, self::DIR.'/')) {
            return $none;
        }

        return self::build($path, $widths, $max);
    }

    /**
     * Jeden lżejszy adres zamiast oryginału (18.12.2026): kopia WebP o szerokości $width (np. ikony trofeów z ChatGPT
     * wgrywane jako PNG 512 px, a pokazywane najwyżej w ~110 px). Bez kopii zostaje oryginalny adres.
     */
    public static function webp(?string $url, int $width): ?string
    {
        $srcset = self::forUrl($url, [$width], $width)['srcset'];

        return $srcset === null ? $url : explode(' ', $srcset, 2)[0];
    }

    /**
     * @param  list<int>  $sizes
     * @return array{srcset: string|null, width: int|null, height: int|null}
     */
    private static function build(string $path, array $sizes, int $max): array
    {
        $none = ['srcset' => null, 'width' => null, 'height' => null];

        try {
            $disk = Storage::disk('public');
            $absolute = $disk->path($path);
            if (! is_file($absolute)) {
                return $none;
            }

            $info = @getimagesize($absolute);
            if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
                return $none;
            }

            [$width, $height] = [(int) $info[0], (int) $info[1]];
            $sized = ['srcset' => null, 'width' => $width, 'height' => $height];
            // Bardzo duże zdjęcia pomijamy: GD trzyma je w pamięci bez kompresji i mógłby przekroczyć memory_limit.
            if (! function_exists('imagewebp') || ! function_exists('imagecreatefromstring') || $width < 1 || $height < 1 || $width * $height > self::MAX_PIXELS) {
                return $sized;
            }

            $widths = array_values(array_filter($sizes, fn (int $w) => $w < min($width, $max)));
            $widths[] = min($width, $max);
            $widths = array_values(array_unique($widths));

            $hash = substr(sha1($path.'|'.filesize($absolute).'|'.filemtime($absolute)), 0, 16);
            $base = pathinfo($path, PATHINFO_FILENAME);
            $base = preg_replace('/[^A-Za-z0-9_-]+/', '-', $base) ?: 'img';

            $source = null;
            $entries = [];
            foreach ($widths as $w) {
                $variant = self::DIR.'/'.substr($base, 0, 40).'-'.$hash.'-'.$w.'.webp';
                if (! is_file($disk->path($variant))) {
                    $source ??= @imagecreatefromstring((string) file_get_contents($absolute));
                    if (! $source || ! self::write($source, $width, $height, $w, $disk->path($variant))) {
                        continue;
                    }
                }
                $entries[] = asset('storage/'.$variant).' '.$w.'w';
            }

            return ['srcset' => $entries === [] ? null : implode(', ', $entries), 'width' => $width, 'height' => $height];
        } catch (Throwable $e) {
            report($e);

            return $none;
        }
    }

    /** Zmniejsza obraz do szerokości $w i zapisuje jako WebP (przez plik tymczasowy, żeby nikt nie dostał połowy pliku). */
    private static function write(GdImage $source, int $width, int $height, int $w, string $target): bool
    {
        $h = max(1, (int) round($height * $w / $width));
        $image = imagecreatetruecolor(max(1, $w), $h);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagecopyresampled($image, $source, 0, 0, 0, 0, $w, $h, $width, $height);

        $dir = dirname($target);
        if (! is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $temp = $target.'.'.bin2hex(random_bytes(4)).'.tmp';
        $ok = @imagewebp($image, $temp, self::QUALITY) && @rename($temp, $target);
        if (! $ok) {
            @unlink($temp);
        }

        return $ok;
    }
}
