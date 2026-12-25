<?php

namespace App\Support;

use App\Models\LoginAccount;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Contracts\User as RemoteUser;
use Laravel\Socialite\Facades\Socialite;

/**
 * Logowanie i rejestracja przez Google i X (25.12.2026, Laravel Socialite). Przycisk serwisu pokazuje się, gdy w .env
 * są jego klucze (config/services.php) i włączony jest jego moduł w panelu (Modules::GOOGLE_LOGIN, Modules::X_LOGIN,
 * oba na start wyłączone; każde logowanie przez X to płatny odczyt API X). Z serwisu zapisujemy tylko identyfikator, @login i potwierdzony e-mail (LoginAccount).
 *
 * Po powrocie z serwisu (App\Http\Controllers\SocialLoginController):
 * - konto już połączone: logowanie,
 * - serwis potwierdził e-mail, który ma już drużyna: połączenie z nią i logowanie,
 * - w innym wypadku strona „Ostatni krok” (pages::auth.social-finish) z nazwą drużyny, a gdy adres należy do drużyny,
 *   ale serwis go nie potwierdził: hasło do tej drużyny.
 * Login z X od razu trafia do App\Support\XAccounts jako zweryfikowany (oznaczanie graczy w postach na X).
 * Gracz z X może grać bez e-maila (decyzja z 25.12.2026): nie dostaje maili, a zaproszenie go nie liczy się do nagrody.
 */
final class SocialLogin
{
    public const GOOGLE = 'google';

    public const X = 'x';

    public const PROVIDERS = [self::GOOGLE, self::X];

    /** Dane z serwisu nowego gracza, który jeszcze nie nazwał drużyny (sesja). */
    public const PENDING = 'social.pending';

    /** Zalogowany gracz łączy konto w ustawieniach (sesja). */
    public const CONNECT = 'social.connect';

    /** Czy w .env są klucze serwisu. */
    public static function configured(string $provider): bool
    {
        return in_array($provider, self::PROVIDERS, true)
            && filled(config("services.$provider.client_id"))
            && filled(config("services.$provider.client_secret"));
    }

    /** Czy przycisk serwisu jest widoczny: klucze i włączony moduł (Modules::GOOGLE_LOGIN, Modules::X_LOGIN). */
    public static function enabled(string $provider): bool
    {
        return self::configured($provider)
            && Modules::enabled($provider === self::X ? Modules::X_LOGIN : Modules::GOOGLE_LOGIN);
    }

    /** @return list<string> */
    public static function available(): array
    {
        return array_values(array_filter(self::PROVIDERS, fn (string $provider) => self::enabled($provider)));
    }

    public static function label(string $provider): string
    {
        return $provider === self::X ? 'X' : 'Google';
    }

    public static function driver(string $provider): Provider
    {
        $driver = Socialite::driver($provider);

        // Bez zakresu users.email, gdy aplikacja w X nie ma włączonego pobierania e-maila (inaczej X odrzuca logowanie).
        if ($provider === self::X && ! config('services.x.email', true) && method_exists($driver, 'setScopes')) {
            $driver->setScopes(['users.read', 'tweet.read']);
        }

        return $driver;
    }

    public static function account(string $provider, string $id): ?LoginAccount
    {
        return LoginAccount::where('provider', $provider)->where('provider_id', $id)->first();
    }

    /** E-mail, który serwis potwierdził (Google: email_verified, X podaje tylko potwierdzony adres), małymi literami. */
    public static function verifiedEmail(string $provider, RemoteUser $remote): ?string
    {
        $email = trim((string) $remote->getEmail());
        if ($email === '') {
            return null;
        }

        if ($provider === self::GOOGLE) {
            $raw = method_exists($remote, 'getRaw') ? (array) $remote->getRaw() : [];
            $verified = $raw['email_verified'] ?? $raw['verified_email'] ?? false;
            if ($verified !== true && $verified !== 'true') {
                return null;
            }
        }

        return mb_strtolower($email);
    }

    /**
     * Dane do zapamiętania w sesji przed stroną „Ostatni krok”.
     *
     * @return array{provider: string, id: string, name: string, nickname: ?string, email: ?string, email_verified: bool, link_user_id: ?int}
     */
    public static function pending(string $provider, RemoteUser $remote): array
    {
        $verified = self::verifiedEmail($provider, $remote);
        $email = $verified ?? (filled($remote->getEmail()) ? mb_strtolower(trim((string) $remote->getEmail())) : null);

        $linkUserId = $email ? User::whereRaw('lower(email) = ?', [$email])->value('id') : null;

        return [
            'provider' => $provider,
            'id' => (string) $remote->getId(),
            'name' => mb_substr(trim((string) ($remote->getName() ?: $remote->getNickname())), 0, 255),
            'nickname' => $remote->getNickname() ? mb_substr((string) $remote->getNickname(), 0, 100) : null,
            'email' => $email,
            'email_verified' => $verified !== null,
            // Adres należy do drużyny, ale serwis go nie potwierdził: najpierw hasło do tej drużyny.
            'link_user_id' => $linkUserId !== null ? (int) $linkUserId : null,
        ];
    }

    /** Łączy konto z serwisu z drużyną; login z X zapisuje jako zweryfikowany. */
    public static function link(User $user, string $provider, string $id, ?string $nickname, ?string $email): LoginAccount
    {
        $account = LoginAccount::updateOrCreate(
            ['user_id' => $user->id, 'provider' => $provider],
            ['provider_id' => $id, 'nickname' => $nickname, 'email' => $email, 'last_login_at' => now()],
        );

        if ($provider === self::X) {
            self::applyXHandle($user, $nickname);
        }

        return $account;
    }

    /** Po każdym logowaniu: świeży @login (gracz mógł go zmienić w X) i czas logowania. */
    public static function touch(LoginAccount $account, ?string $nickname): void
    {
        $account->forceFill(['nickname' => $nickname ?? $account->nickname, 'last_login_at' => now()])->save();

        if ($account->provider === self::X && $account->user) {
            self::applyXHandle($account->user, $nickname);
        }
    }

    /**
     * Login z X jako zweryfikowany (App\Support\XAccounts): logowanie przez X dowodzi, że konto należy do gracza.
     * Ten sam login wpisany wcześniej ręcznie innej drużynie zostaje jej odebrany.
     */
    public static function applyXHandle(User $user, ?string $nickname): void
    {
        $handle = XAccounts::normalize($nickname);
        if ($handle === '' || ! preg_match(XAccounts::PATTERN, $handle) || $user->x_handle === $handle) {
            return;
        }

        User::where('x_handle', $handle)->whereKeyNot($user->id)
            ->update(['x_handle' => null, 'x_verified_at' => null, 'x_verified_by' => null]);

        $user->forceFill(['x_handle' => $handle, 'x_verified_at' => now(), 'x_verified_by' => null])->save();
    }

    /**
     * Nowa drużyna ze strony „Ostatni krok”. Adres potwierdzony przez serwis albo brak adresu (gracz z X): konto od razu
     * gra (zdarzenie Verified: rola, lista sezonu, premium na start, mail powitalny). Adres wpisany ręcznie: kod jak
     * przy zwykłej rejestracji.
     *
     * @param  array{provider: string, id: string, nickname: ?string, email: ?string, email_verified: bool}  $pending
     */
    public static function register(array $pending, string $name, string $teamName, ?string $email, bool $xMentions): User
    {
        $email = filled($email) ? mb_strtolower(trim((string) $email)) : null;
        $verified = $email === null || ($pending['email_verified'] && $email === $pending['email']);

        $user = DB::transaction(function () use ($pending, $name, $teamName, $email, $xMentions): User {
            $user = User::create(['name' => $name, 'email' => $email, 'password' => null, 'team_name' => $teamName]);

            // Jak przy zwykłej rejestracji: od razu w puli sparingów, źródło konta i zaproszenie.
            $user->forceFill(['friendly_pool' => true])->save();
            Referrals::attach($user);

            if ($pending['provider'] === self::X) {
                $user->forceFill(['x_mentions' => $xMentions, 'x_notice_seen_at' => now()])->save();
            }

            self::link($user, $pending['provider'], $pending['id'], $pending['nickname'], $pending['email_verified'] ? $pending['email'] : null);

            return $user;
        });

        if ($verified) {
            $user->markEmailAsVerified();
            event(new Registered($user));
            event(new Verified($user));
        } else {
            // Wysyła kod potwierdzający (User::sendEmailVerificationNotification).
            event(new Registered($user));
        }

        return $user;
    }

    /** Czy gracz może odłączyć konto: musi zostać hasło albo inne połączone konto. */
    public static function canDisconnect(User $user, string $provider): bool
    {
        return filled($user->password) || $user->loginAccounts()->where('provider', '!=', $provider)->exists();
    }
}
