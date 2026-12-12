<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;

/**
 * Odpowiedź po zalogowaniu: strona główna, bez powrotu do adresu sprzed logowania.
 * Wyjątek: gość, który otworzył link zaproszenia do ligi prywatnej, wraca na to zaproszenie.
 */
class LoginResponse implements LoginResponseContract
{
    public function toResponse($request)
    {
        // Ignorujemy adres, który użytkownik próbował otworzyć przed logowaniem.
        $request->session()->forget('url.intended');

        if ($request->wantsJson()) {
            return new JsonResponse(['two_factor' => false]);
        }

        $leagueCode = $request->session()->get('private_league_code');

        return is_string($leagueCode) && preg_match('/^[A-Za-z0-9]{8}$/', $leagueCode)
            ? redirect()->route('private-leagues.invite', $leagueCode)
            : redirect()->route('home');
    }
}
