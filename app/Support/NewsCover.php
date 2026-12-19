<?php

namespace App\Support;

use App\Models\Matchday;
use App\Models\News;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Okładka newsa (09.12.2026): jeden obrazek 1200×630 (strona newsa i podgląd linku na Facebooku i X) oraz miniatura
 * 600×315 na kartę na stronie głównej, oba w storage/app/public/news/covers. Zdjęcie z panelu jest przycinane
 * od środka do tych proporcji (GD). Zapowiedzi i podsumowania kolejek dostają okładkę rysowaną na serwerze
 * (OgImage::newsCover). Bez GD zdjęcie zostaje oryginalne, a miniatura to ten sam plik.
 */
final class NewsCover
{
    public const WIDTH = 1200;

    public const HEIGHT = 630;

    public const THUMB_WIDTH = 600;

    public const THUMB_HEIGHT = 315;

    private const DIR = 'news/covers';

    /** Okładka z pliku wgranego w panelu. Zwraca ścieżkę na dysku public (news/covers/…). */
    public static function store(UploadedFile $file): ?string
    {
        $path = $file->getRealPath();

        return $path === false ? null : self::fromFile($path, 'cover-'.Str::lower(Str::random(12)), $file->getClientOriginalExtension());
    }

    /** Okładka z obrazka zapisanego już na dysku public (np. pierwszy obrazek starego newsa). */
    public static function fromStored(string $publicPath): ?string
    {
        $disk = Storage::disk('public');
        if (! $disk->exists($publicPath)) {
            return null;
        }

        return self::fromFile($disk->path($publicPath), 'cover-'.Str::lower(Str::random(12)), pathinfo($publicPath, PATHINFO_EXTENSION));
    }

    /** Okładka zapowiedzi albo podsumowania kolejki rysowana na serwerze; null bez GD albo przy błędzie rysowania. */
    public static function forMatchday(Matchday $matchday, string $kind): ?string
    {
        if (! Graphic::available()) {
            return null;
        }
        try {
            $png = OgImage::newsCover($matchday, $kind);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'cover');
        if ($tmp === false) {
            return null;
        }
        try {
            file_put_contents($tmp, $png);

            return self::fromFile($tmp, ($kind === News::RECAP ? 'podsumowanie' : 'zapowiedz').'-kolejka-'.$matchday->id.'-'.Str::lower(Str::random(6)), 'png');
        } finally {
            @unlink($tmp);
        }
    }

    /** Okładka z gotowego PNG narysowanego na serwerze (np. OgImage::updateCover); $name to początek nazwy pliku. */
    public static function fromPng(string $png, string $name): ?string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'cover');
        if ($tmp === false) {
            return null;
        }
        try {
            file_put_contents($tmp, $png);

            return self::fromFile($tmp, $name.'-'.Str::lower(Str::random(6)), 'png');
        } finally {
            @unlink($tmp);
        }
    }

    public static function url(?string $path): ?string
    {
        return $path ? asset('storage/'.$path) : null;
    }

    /** Miniatura na kartę; bez niej (np. bez GD) sama okładka. */
    public static function thumbUrl(?string $path): ?string
    {
        if (! $path) {
            return null;
        }
        $thumb = self::thumbPath($path);

        return Storage::disk('public')->exists($thumb) ? asset('storage/'.$thumb) : self::url($path);
    }

    public static function delete(?string $path): void
    {
        if ($path && str_starts_with($path, self::DIR.'/')) {
            Storage::disk('public')->delete([$path, self::thumbPath($path)]);
        }
    }

    private static function thumbPath(string $path): string
    {
        return (string) preg_replace('/(\.[a-z0-9]+)$/i', '-thumb$1', $path);
    }

    /** Przycięcie od środka do 1200×630 i miniatura 600×315 (JPEG). Bez GD kopia oryginału. */
    private static function fromFile(string $absolute, string $name, string $extension): ?string
    {
        $disk = Storage::disk('public');
        $info = @getimagesize($absolute);
        if (! $info) {
            return null;
        }

        $source = function_exists('imagecreatefromstring') ? @imagecreatefromstring((string) file_get_contents($absolute)) : false;
        if (! $source) {
            $ext = strtolower($extension) ?: 'jpg';
            $path = self::DIR.'/'.$name.'.'.$ext;
            $disk->put($path, (string) file_get_contents($absolute));

            return $path;
        }

        $path = self::DIR.'/'.$name.'.jpg';
        $disk->put($path, self::crop($source, $info[0], $info[1], self::WIDTH, self::HEIGHT));
        $disk->put(self::thumbPath($path), self::crop($source, $info[0], $info[1], self::THUMB_WIDTH, self::THUMB_HEIGHT));

        return $path;
    }

    private static function crop(\GdImage $source, int $w, int $h, int $tw, int $th): string
    {
        $scale = max($tw / max(1, $w), $th / max(1, $h));
        $sw = (int) round($tw / $scale);
        $sh = (int) round($th / $scale);
        $sx = (int) round(($w - $sw) / 2);
        $sy = (int) round(($h - $sh) / 2);

        $target = imagecreatetruecolor(max(1, $tw), max(1, $th));
        if ($target === false) {
            return '';
        }
        imagefill($target, 0, 0, (int) imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled($target, $source, 0, 0, $sx, $sy, $tw, $th, $sw, $sh);
        ob_start();
        imagejpeg($target, null, 86);

        return (string) ob_get_clean();
    }
}
