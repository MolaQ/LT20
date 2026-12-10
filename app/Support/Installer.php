<?php

namespace App\Support;

use App\Enums\RoleName;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Kreator pierwszej instalacji (/instalacja, etap 5 projektu „Typer dla każdego klubu”, 10.12.2026): nowy klub ustawia
 * nazwy, markę i barwy oraz zakłada konto administratora bez konsoli i seederów. Działa tylko, dopóki w bazie
 * nie ma żadnego administratora (krok 0, zapis .env, robi public/instaluj.php); potem adres zwraca 404, a wszystko zmienia się w panelu („Klub i marka”, „Kolory strony”).
 */
final class Installer
{
    /** ready = można instalować, migrate = brak tabel (najpierw php artisan migrate), done = jest już administrator. */
    public static function state(): string
    {
        try {
            if (! Schema::hasTable('users') || ! Schema::hasTable('club_settings') || ! Schema::hasTable('roles')) {
                return 'migrate';
            }

            $hasAdmin = DB::table('model_has_roles')
                ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->where('roles.name', RoleName::Admin->value)
                ->exists();

            return $hasAdmin ? 'done' : 'ready';
        } catch (Throwable) {
            return 'migrate';
        }
    }

    /**
     * Zapis kreatora: role i uprawnienia, ustawienia klubu, barwy i konto administratora (od razu zweryfikowane).
     *
     * @param  array<string, string>  $club  pola App\Support\ClubSettings::FIELDS
     * @param  array<string, string>  $colors  primary, deep, accent
     * @param  array{name: string, email: string, password: string, team_name: string}  $admin
     */
    public static function install(array $club, array $colors, array $admin): User
    {
        return DB::transaction(function () use ($club, $colors, $admin) {
            (new RolesAndPermissionsSeeder)->run();

            ClubSettings::save($club);
            SiteColors::save(array_merge(SiteColors::all(), array_filter($colors, fn ($c) => SiteColors::isColor($c))));

            $user = new User;
            $user->forceFill([
                'name' => $admin['name'],
                'email' => mb_strtolower($admin['email']),
                'password' => Hash::make($admin['password']),
                'team_name' => $admin['team_name'] !== '' ? $admin['team_name'] : null,
                'email_verified_at' => now(),
            ])->save();
            $user->assignRole(RoleName::Admin->value);

            return $user;
        });
    }
}
