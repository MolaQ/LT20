<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\SocialLogin;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirect;
use Throwable;

/**
 * Logowanie, rejestracja i łączenie konta przez Google i X (App\Support\SocialLogin, 25.12.2026).
 * redirect: wyjście do serwisu (zalogowany gracz łączy konto w ustawieniach), callback: powrót z serwisu.
 */
class SocialLoginController extends Controller
{
    public function redirect(Request $request, string $provider): SymfonyRedirect
    {
        abort_unless(SocialLogin::enabled($provider), 404);

        if (Auth::check()) {
            $request->session()->put(SocialLogin::CONNECT, true);
        } else {
            $request->session()->forget(SocialLogin::CONNECT);
        }

        return SocialLogin::driver($provider)->redirect();
    }

    public function callback(Request $request, string $provider): RedirectResponse
    {
        abort_unless(SocialLogin::enabled($provider), 404);

        $connect = (bool) $request->session()->pull(SocialLogin::CONNECT, false) && Auth::check();
        $back = $connect ? route('security.edit') : route('login');
        $label = SocialLogin::label($provider);

        // Gracz anulował w serwisie (np. „Anuluj” na ekranie zgody Google).
        if ($request->filled('error') || $request->filled('denied')) {
            return redirect($back)->with('warning', __('Logging in with :provider was cancelled.', ['provider' => $label]));
        }

        try {
            $remote = SocialLogin::driver($provider)->user();
        } catch (Throwable $e) {
            report($e);

            return redirect($back)->with('error', __('Logging in with :provider did not work. Try again.', ['provider' => $label]));
        }

        $id = (string) $remote->getId();
        $nickname = $remote->getNickname() ? mb_substr((string) $remote->getNickname(), 0, 100) : null;
        $email = SocialLogin::verifiedEmail($provider, $remote);
        $account = SocialLogin::account($provider, $id);

        // Zalogowany gracz łączy konto w ustawieniach (Bezpieczeństwo → Sposoby logowania).
        if ($connect) {
            $user = $request->user();
            if ($account && $account->user_id !== $user->id) {
                return redirect($back)->with('error', __('This :provider account is already connected to another team.', ['provider' => $label]));
            }
            SocialLogin::link($user, $provider, $id, $nickname, $email);

            return redirect($back)->with('success', __(':provider connected. You can log in with it now.', ['provider' => $label]));
        }

        // Konto już połączone: logowanie.
        if ($account && $account->user) {
            SocialLogin::touch($account, $nickname);

            return $this->login($request, $account->user);
        }

        // Serwis potwierdził adres, który ma już drużyna: łączymy i logujemy, a niepotwierdzony adres drużyny jest odtąd potwierdzony.
        $user = $email ? User::whereRaw('lower(email) = ?', [$email])->first() : null;
        if ($user) {
            SocialLogin::link($user, $provider, $id, $nickname, $email);
            if (! $user->hasVerifiedEmail()) {
                $user->markEmailAsVerified();
                event(new Verified($user));
            }

            return $this->login($request, $user);
        }

        // Nowy gracz (albo adres drużyny bez potwierdzenia serwisu): strona „Ostatni krok”.
        $request->session()->put(SocialLogin::PENDING, SocialLogin::pending($provider, $remote));

        return redirect()->route('social.finish');
    }

    private function login(Request $request, User $user): RedirectResponse
    {
        Auth::login($user, remember: true);
        $request->session()->regenerate();
        $request->session()->forget(SocialLogin::PENDING);

        return redirect()->intended(config('fortify.home', '/'));
    }
}
