<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Podłączony profil społecznościowy gry (App\Support\Facebook): na razie strona na Facebooku z tokenem strony
 * (zaszyfrowany w bazie) i przełącznikami automatycznych wpisów.
 *
 * @property string $provider
 * @property string $account_id
 * @property string $name
 * @property string $token
 * @property bool $auto_open
 * @property bool $auto_results
 */
class SocialAccount extends Model
{
    protected $fillable = ['provider', 'account_id', 'name', 'token', 'auto_open', 'auto_results', 'connected_by'];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return [
            'token' => 'encrypted',
            'auto_open' => 'boolean',
            'auto_results' => 'boolean',
        ];
    }
}
