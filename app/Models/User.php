<?php

namespace App\Models;

use App\Notifications\VerificationCode;
use App\Support\PageCache;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use NotificationChannels\WebPush\HasPushSubscriptions;
use Spatie\Permission\Traits\HasRoles;

/**
 * Konto gracza albo admina. Zespół gracza to nazwa (team_name) i miejsca na listach sezonów (season_teams).
 *
 * @property int $id
 * @property string $name
 * @property string|null $team_name
 * @property array<string, mixed>|null $crest herb drużyny (App\Support\Crests)
 * @property string|null $crest_core
 * @property Carbon|null $crest_by_user_at kiedy gracz sam zmienił herb (null: przydzielony albo zmieniony przez administratora)
 * @property bool $friendly_pool_opt_out sam wypisał się z puli sparingów: nie wraca do niej na nowy sezon (17.12.2026)
 * @property bool $friendly_pool w puli sparingów: sam akceptuje wyzwania i dostaje sparing z automatem (App\Support\FriendlyPairing)
 * @property string|null $email null tylko u gracza z X, który nie podał adresu (App\Support\SocialLogin)
 * @property Carbon|null $email_verified_at
 * @property string|null $password null u konta założonego przez Google lub X, dopóki gracz nie ustawi hasła
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $premium_until
 * @property string|null $verification_code
 * @property Carbon|null $verification_code_expires_at
 * @property Carbon|null $verification_reminded_at
 * @property string|null $locale
 * @property array<string, bool>|null $push_prefs
 * @property array<string, mixed>|null $assist_prefs ustawienia asystenta gracza (App\Support\PlayerAssist::prefs)
 * @property array<array-key, mixed>|null $live_studio_picks rozgrywki wybrane w Studiu na żywo (null = domyślne)
 * @property bool $email_recap mail z podsumowaniem po kolejce (App\Support\RecapMail)
 * @property int $email_reminder_hours mail przed kolejką tyle godzin przed meczem, 0 = wyłączony (App\Support\EveMail)
 * @property int $profile_views
 * @property Carbon|null $inactivity_reset_at
 * @property Carbon|null $last_seen_at ostatnia aktywność (App\Http\Middleware\TrackLastSeen)
 * @property string|null $x_handle login na X bez @, wpisany i zweryfikowany przez uprawnioną osobę (App\Support\XAccounts)
 * @property Carbon|null $x_verified_at
 * @property int|null $x_verified_by
 * @property bool $x_mentions zgoda na oznaczanie w postach na X (domyślnie tak, gracz wyłącza w profilu)
 * @property Carbon|null $x_notice_seen_at kiedy gracz zamknął okno z informacją o oznaczeniach (pokazujemy raz)
 * @property Carbon|null $first_steps_hidden_at kiedy gracz ukrył albo skończył listę „Pierwsze kroki”
 * @property Carbon|null $comeback_mail_at ostatni mail „wróć do gry” (App\Support\Comeback)
 * @property bool|null $show_as_supporter pokazuj na ścianie wspierających (domyślnie tak)
 * @property string|null $signup_source skąd przyszło konto: serwis (Facebook…), invite (link zapraszający), host strony albo null (App\Support\Referrals)
 * @property int|null $referred_by kto zaprosił
 * @property int $referral_rewards ile nagród premium za zaproszenia już dostał
 * @property string|null $calendar_token token osobistego linku do kalendarza kolejek (App\Support\MatchdayCalendar)
 * @property array{alarm?: int, done?: bool, extra?: bool}|null $calendar_prefs ustawienia kalendarza kolejek
 */
#[Fillable(['name', 'email', 'password', 'team_name', 'locale'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'verification_code'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasPushSubscriptions, HasRoles, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    /** Nowa nazwa zespołu odświeża zapamiętane bloki stron (App\Support\PageCache). */
    protected static function booted(): void
    {
        static::updated(function (self $user): void {
            if ($user->wasChanged(['name', 'team_name'])) {
                PageCache::flush();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'premium_until' => 'datetime',
            'inactivity_reset_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'comeback_mail_at' => 'datetime',
            'crest' => 'array',
            'crest_by_user_at' => 'datetime',
            'friendly_pool' => 'boolean',
            'friendly_pool_opt_out' => 'boolean',
            'hide_stand_in' => 'boolean',
            'verification_code_expires_at' => 'datetime',
            'verification_reminded_at' => 'datetime',
            'push_prefs' => 'array',
            'calendar_prefs' => 'array',
            'assist_prefs' => 'array',
            'live_studio_picks' => 'array',
            'email_reminder_hours' => 'integer',
            'email_recap' => 'boolean',
            'show_as_supporter' => 'boolean',
            'x_verified_at' => 'datetime',
            'x_mentions' => 'boolean',
            'x_notice_seen_at' => 'datetime',
            'first_steps_hidden_at' => 'datetime',
        ];
    }

    /** Czy gracz chce powiadomienie push danego rodzaju (App\Support\Push::KINDS). Domyślnie włączone, poza „live” (tylko po włączeniu). */
    public function wantsPush(string $kind): bool
    {
        return (bool) ($this->push_prefs[$kind] ?? $kind !== 'live');
    }

    /**
     * Get the user's initials
     */
    /**
     * Przyjazny adres profilu zespołu: /teams/12-kolejorz-kaczory (id + nazwa zespołu albo gracza).
     * Jedyna trasa z {user} to profil zespołu (team.show), więc zmiana dotyczy tylko jej.
     */
    public function getRouteKey(): string
    {
        return $this->getKey().'-'.Str::slug($this->team_name ?: $this->name);
    }

    /** Z adresu liczy się tylko id na początku, więc stare linki /teams/12 i linki po zmianie nazwy dalej działają. */
    public function resolveRouteBinding($value, $field = null): ?self
    {
        return $this->newQuery()->whereKey((int) $value)->first();
    }

    public function initials(): string
    {
        $initials = Str::initials($this->name, true);

        return Str::length($initials) > 1
            ? Str::substr($initials, 0, 1).Str::substr($initials, -1)
            : $initials;
    }

    /** Ile minut jest ważny kod potwierdzający e-mail. */
    public const VERIFICATION_CODE_MINUTES = 60;

    /**
     * Zamiast linku wysyłamy 6-cyfrowy kod (Fortify woła tę metodę po rejestracji i przy „Wyślij ponownie”).
     * Kod zapisujemy jawnie, bo admin pokazuje go na stronie Użytkownicy.
     */
    public function sendEmailVerificationNotification(bool $reminder = false): void
    {
        $code = $this->newVerificationCode();

        $this->notify(new VerificationCode($code, self::VERIFICATION_CODE_MINUTES, $reminder));
    }

    /** Nowy kod potwierdzający (bez wysyłki), ważny VERIFICATION_CODE_MINUTES minut. */
    public function newVerificationCode(): string
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $this->forceFill([
            'verification_code' => $code,
            'verification_code_expires_at' => now()->addMinutes(self::VERIFICATION_CODE_MINUTES),
        ])->save();

        return $code;
    }

    /** Czy podany kod pasuje i jest jeszcze ważny? */
    public function verificationCodeMatches(string $code): bool
    {
        return $this->verification_code !== null
            && $this->verification_code_expires_at?->isFuture()
            && hash_equals($this->verification_code, $code);
    }

    /** Potwierdza adres i kasuje kod. */
    public function confirmEmail(): void
    {
        $this->forceFill([
            'email_verified_at' => now(),
            'verification_code' => null,
            'verification_code_expires_at' => null,
        ])->save();
    }

    /** Wpłaty gracza (premium i wsparcie). */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * Prywatne ligi znajomych, do których gracz należy (App\Support\PrivateLeagues).
     *
     * @return BelongsToMany<PrivateLeague, $this>
     */
    public function privateLeagues(): BelongsToMany
    {
        return $this->belongsToMany(PrivateLeague::class, 'private_league_members')->withPivot('joined_at');
    }

    /**
     * Wątki wiadomości z administratorem (App\Support\Messages).
     *
     * @return HasMany<Conversation, $this>
     */
    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    /**
     * Konta Google i X, którymi gracz się loguje (App\Support\SocialLogin).
     *
     * @return HasMany<LoginAccount, $this>
     */
    public function loginAccounts(): HasMany
    {
        return $this->hasMany(LoginAccount::class);
    }
}
