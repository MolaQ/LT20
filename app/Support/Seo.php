<?php

namespace App\Support;

use Carbon\CarbonInterface;

/**
 * Opis i obrazek strony dla wyszukiwarek i podglądu linków (X, Facebook, WhatsApp): partials/head wypisuje
 * meta description, Open Graph i kartę X (summary_large_image). Strona może ustawić własny opis i obrazek
 * (np. news: początek treści i pierwsze zdjęcie); bez tego zostaje opis gry i obrazek domyślny.
 * Do tego dane strukturalne (JSON-LD) dla Google: zawsze serwis i jego wydawca, a strona może dołożyć
 * własny opis (np. news jako artykuł z datą publikacji).
 */
final class Seo
{
    public const DEFAULT_IMAGE = 'images/og-default.jpg';

    private static ?string $description = null;

    private static ?string $image = null;

    private static bool $noindex = false;

    /** Typ Open Graph: website albo article. */
    private static string $type = 'website';

    private static ?CarbonInterface $published = null;

    private static ?CarbonInterface $modified = null;

    /** @var list<array<string, mixed>> węzły JSON-LD dołożone przez stronę */
    private static array $schema = [];

    public static function description(string $text): void
    {
        self::$description = self::clip($text);
    }

    public static function image(?string $url): void
    {
        // Facebook i X wymagają pełnego adresu, a obrazki z treści newsa bywają względne (/storage/news/…).
        self::$image = filled($url) ? url($url) : null;
    }

    /** Strona poza wyszukiwarkami (panel, ustawienia, logowanie). */
    public static function noindex(): void
    {
        self::$noindex = true;
    }

    /** Strona jest artykułem (news): og:type article z datą publikacji i ostatniej zmiany. */
    public static function article(?CarbonInterface $published, ?CarbonInterface $modified = null): void
    {
        self::$type = 'article';
        self::$published = $published;
        self::$modified = $modified;
    }

    /** @param  array<string, mixed>  $node  węzeł JSON-LD (z kluczem @type) */
    public static function schema(array $node): void
    {
        self::$schema[] = $node;
    }

    /** @return array{description: string, image: string, image_default: bool, noindex: bool, type: string, published: ?CarbonInterface, modified: ?CarbonInterface} */
    public static function current(): array
    {
        return [
            'description' => self::$description ?? self::defaultDescription(),
            'image' => self::$image ?? asset(self::DEFAULT_IMAGE),
            'image_default' => self::$image === null,
            'noindex' => self::$noindex,
            'type' => self::$type,
            'published' => self::$published,
            'modified' => self::$modified,
        ];
    }

    public static function defaultDescription(): string
    {
        return __('Tip the score of every Lech Poznań match, build your squad and play in leagues and cups with other fans. Free, a few minutes per matchday.');
    }

    /**
     * Dane strukturalne strony jako JSON-LD: serwis (WebSite), wydawca (Organization) i węzły strony.
     * Gotowe do wstawienia w <script type="application/ld+json"> (znaki < i > zakodowane).
     */
    public static function jsonLd(): string
    {
        $home = route('home');
        $graph = [
            [
                '@type' => 'WebSite',
                '@id' => $home.'#website',
                'url' => $home,
                'name' => (string) config('app.name'),
                'description' => self::defaultDescription(),
                'inLanguage' => str_replace('_', '-', app()->getLocale()),
                'publisher' => ['@id' => $home.'#organization'],
            ],
            [
                '@type' => 'Organization',
                '@id' => $home.'#organization',
                'name' => (string) config('app.name'),
                'url' => $home,
                'logo' => asset((string) config('club.logo')),
            ],
            ...self::$schema,
        ];

        return (string) json_encode(['@context' => 'https://schema.org', '@graph' => $graph],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    }

    /** Opis do ~160 znaków, bez łamania słowa. */
    public static function clip(string $text, int $limit = 160): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags($text)));
        if (mb_strlen($text) <= $limit) {
            return $text;
        }
        $cut = mb_substr($text, 0, $limit - 1);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space > 80 ? mb_substr($cut, 0, $space) : $cut, ' ,.;:-').'…';
    }

    /** Między żądaniami (testy, kolejka) wartości się nie przenoszą. */
    public static function reset(): void
    {
        self::$description = self::$image = null;
        self::$noindex = false;
        self::$type = 'website';
        self::$published = self::$modified = null;
        self::$schema = [];
    }
}
