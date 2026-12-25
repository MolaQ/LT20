<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Konto w Google albo X połączone z kontem gracza (App\Support\SocialLogin, 25.12.2026). Zapisujemy tylko identyfikator
 * w serwisie, login (@nazwa na X) i adres e-mail, który serwis potwierdził. Bez tokenów, zdjęć i innych danych.
 *
 * @property int $id
 * @property int $user_id
 * @property string $provider google albo x
 * @property string $provider_id
 * @property string|null $nickname
 * @property string|null $email
 * @property Carbon|null $last_login_at
 */
class LoginAccount extends Model
{
    protected $fillable = ['user_id', 'provider', 'provider_id', 'nickname', 'email', 'last_login_at'];

    protected function casts(): array
    {
        return ['last_login_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
