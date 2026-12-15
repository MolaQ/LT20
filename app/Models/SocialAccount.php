<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Podłączony profil społecznościowy gry (App\Support\Facebook, Instagram, Threads): strona na Facebooku z tokenem strony
 * (zaszyfrowany w bazie) i przełącznikami automatycznych wpisów.
 *
 * @property string $provider
 * @property string $account_id
 * @property string $name
 * @property string $token
 * @property bool $enabled
 * @property Carbon|null $token_expires_at koniec ważności tokenu (Threads; Facebook ma token bez terminu)
 * @property bool $auto_open
 * @property bool $auto_results
 * @property array{order?: list<string>, off?: list<string>, networks?: array<string, list<string>>}|null $recap ustawienia serii po kolejce (App\Support\SocialRecap)
 */
class SocialAccount extends Model
{
    protected $fillable = ['provider', 'account_id', 'name', 'token', 'token_expires_at', 'enabled', 'auto_open', 'auto_results', 'recap', 'connected_by'];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return [
            'token' => 'encrypted',
            'token_expires_at' => 'datetime',
            'enabled' => 'boolean',
            'auto_open' => 'boolean',
            'auto_results' => 'boolean',
            'recap' => 'array',
        ];
    }
}
