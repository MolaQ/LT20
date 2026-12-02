<?php

namespace App\Support;

use App\Enums\RoleName;
use App\Models\User;

/**
 * Zdjęcie roli blokującej (Banned albo Inactive): przyjęte odwołanie w Wiadomościach (App\Support\Messages)
 * i akcja grupowa w panelu Użytkownicy. Do 02.12.2026 część Biura skarg i wniosków (App\Support\Office).
 */
final class BlockingRoles
{
    /**
     * Zdjęcie roli blokującej (Banned albo Inactive) z konta: konto bez ról dostaje User, gracz wraca na listę
     * sezonu (Roster::syncUser). Zwraca liczbę miejsc dodanych na listach sezonów.
     */
    public static function lift(?User $user, string $role, string $note): int
    {
        if (! $user || ! in_array($role, Players::BLOCKING_ROLES, true) || ! $user->hasRole($role)) {
            return 0;
        }

        $wasPlayer = Players::canPlay($user);

        $user->removeRole($role);
        $user->unsetRelation('roles');
        // Przywrócony nieaktywny gracz zaczyna serię kolejek bez typu od zera.
        if ($role === RoleName::Inactive->value) {
            $user->forceFill(['inactivity_reset_at' => now()])->save();
        }
        if (! $user->roles()->exists()) {
            $user->assignRole(RoleName::User->value);
            $user->unsetRelation('roles');
        }

        if (! $wasPlayer && Players::canPlay($user)) {
            SystemFeed::record('players', ':name joined the game', ['name' => $user->team_name ?: $user->name], 'team.show', ['user' => $user->id], $user->id);
        }

        Audit::log('user.role_removed', $user, ['roles' => [$role]], ['roles' => $user->roles->pluck('name')->all()], $note);

        return Roster::syncUser($user)['added'];
    }
}
