<?php

namespace App\Support;

use App\Enums\Permission;
use App\Models\User;

/**
 * Grafiki w panelu w jednym miejscu (24.12.2026): jedna pozycja menu „Grafiki” i wspólne zakładki na górze stron
 * z grafikami (galeria z publikacją, kolejka X, grafiki kolejki, zawodników, promocyjne i podsumowanie kolejki).
 * Strony zostają osobnymi adresami, bo galeria wczytuje je w ukrytej ramce (App\Support\SocialGallery).
 */
final class AdminGraphics
{
    /** @return list<array{route: string, label: string, icon: string}> */
    public static function tabs(?User $user = null): array
    {
        $user ??= auth()->user();
        if (! $user) {
            return [];
        }
        $admin = $user->hasRole('Admin');
        $seasons = $user->can(Permission::SeasonList->value);

        return array_values(array_filter([
            $admin ? ['route' => 'dashboard.social', 'label' => __('All graphics'), 'icon' => 'squares-2x2'] : null,
            $admin ? ['route' => 'dashboard.x-queue', 'label' => __('Publishing on X'), 'icon' => 'paper-airplane'] : null,
            $admin && WhatsAppQueue::on() ? ['route' => 'dashboard.whatsapp', 'label' => __('Publishing on WhatsApp'), 'icon' => 'share'] : null,
            $seasons ? ['route' => 'dashboard.matchday-graphics', 'label' => __('Before the match'), 'icon' => 'photo'] : null,
            $seasons ? ['route' => 'dashboard.matchday-summary', 'label' => __('After the match'), 'icon' => 'document-text'] : null,
            $seasons ? ['route' => 'dashboard.player-graphics', 'label' => __('Footballers'), 'icon' => 'star'] : null,
            $seasons ? ['route' => 'dashboard.promo-graphics', 'label' => __('Game promotion'), 'icon' => 'sparkles'] : null,
        ]));
    }

    /** @return list<string> */
    public static function routes(): array
    {
        return ['dashboard.social', 'dashboard.x-queue', 'dashboard.whatsapp', 'dashboard.matchday-graphics', 'dashboard.matchday-summary', 'dashboard.player-graphics', 'dashboard.promo-graphics'];
    }
}
