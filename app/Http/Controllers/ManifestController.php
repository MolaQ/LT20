<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

/** Manifest PWA z konfiguracji klubu: nazwa, barwy i ikony (instalacja serwisu na ekranie telefonu). */
class ManifestController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $name = config('club.brand.prefix').config('club.brand.suffix');

        return response()->json([
            'name' => $name,
            'short_name' => $name,
            'description' => __('Predictor game for :club fans', ['club' => config('club.name')]),
            'lang' => app()->getLocale(),
            'id' => '/',
            'start_url' => '/?source=pwa',
            'scope' => '/',
            'display' => 'standalone',
            'orientation' => 'portrait',
            'background_color' => config('club.colors.deep'),
            'theme_color' => config('club.colors.deep'),
            // Ścieżki względne: ikony zawsze z tej samej domeny i protokołu co strona (www/bez www, http/https z APP_URL
            // nie psują instalacji na telefonie, gdzie Chrome odrzuca manifest z ikoną, której nie może pobrać).
            'icons' => $this->icons(),
            'shortcuts' => [
                ['name' => __('Make a tip'), 'url' => route('tips', absolute: false)],
                ['name' => __('Results'), 'url' => route('results', absolute: false)],
            ],
        ], 200, ['Content-Type' => 'application/manifest+json']);
    }

    /**
     * Ikona z panelu „Klub i marka” (PNG 512×512, telefon sam ją zmniejsza) albo domyślne pliki z public.
     *
     * @return list<array{src: string, sizes: string, type: string, purpose: string}>
     */
    private function icons(): array
    {
        $icon = config('club.icon');
        if (is_string($icon) && $icon !== '') {
            return [['src' => '/'.ltrim($icon, '/'), 'sizes' => '192x192 512x512', 'type' => 'image/png', 'purpose' => 'any']];
        }

        return [
            ['src' => '/images/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
            ['src' => '/images/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
            ['src' => '/images/icon-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
        ];
    }
}
