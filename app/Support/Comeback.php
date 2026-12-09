<?php

namespace App\Support;

use App\Enums\MatchdayStatus;
use App\Enums\RoleName;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\Tip;
use App\Models\User;
use App\Notifications\ComebackReminder;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * Mail „wróć do gry” dla tych, którzy porzucili grę (09.12.2026). Automatycznie (moduł Modules::COMEBACK_MAIL, raz dziennie
 * o 18:00, gdy najbliższa kolejka jest otwarta do typowania i zaczyna się w ciągu DAYS_BEFORE dni) albo ręcznie z panelu
 * Użytkownicy (akcja zbiorcza „Przypomnij o grze”, także filtr „Porzucili grę”).
 * Porzucił grę: gracz z rolą (bez bana, także Inactive), z potwierdzonym adresem, bez typu w ostatnich MISSED rozegranych
 * kolejkach sezonu i bez wizyty na stronie od AWAY_DAYS dni. Każdy dostaje taki mail najwyżej raz na REPEAT_DAYS dni
 * (users.comeback_mail_at), a kto wypisał się z przypomnień (email_reminder_hours = 0), nie dostaje go wcale.
 */
final class Comeback
{
    /** Tyle ostatnich rozegranych kolejek bez typu. */
    public const MISSED = 2;

    /** Tyle dni bez wizyty na stronie. */
    public const AWAY_DAYS = 10;

    /** Najwyżej jeden mail na tyle dni. */
    public const REPEAT_DAYS = 14;

    /** Mail automatyczny tylko wtedy, gdy najbliższa kolejka zaczyna się w ciągu tylu dni. */
    public const DAYS_BEFORE = 3;

    /**
     * Gracze, którzy porzucili grę (bez warunku ostatniego maila).
     *
     * @return Builder<User>
     */
    public static function away(): Builder
    {
        $season = Season::current();
        $recent = $season ? Matchday::where('season_id', $season->id)->where('status', MatchdayStatus::Played->value)
            ->orderByDesc('number')->limit(self::MISSED)->pluck('id') : collect();

        return User::query()
            ->whereHas('roles')
            ->whereDoesntHave('roles', fn ($q) => $q->where('name', RoleName::Banned->value))
            ->whereNotNull('email_verified_at')
            ->when($season, fn ($q) => $q->whereIn('id', SeasonTeam::where('season_id', $season->id)->whereNotNull('user_id')->select('user_id')))
            ->where('created_at', '<', now()->subDays(self::AWAY_DAYS))
            ->where(fn ($q) => $q->whereNull('last_seen_at')->orWhere('last_seen_at', '<', now()->subDays(self::AWAY_DAYS)))
            ->when($recent->count() >= self::MISSED, fn ($q) => $q->whereNotIn('id', Tip::whereIn('matchday_id', $recent)->select('user_id')),
                fn ($q) => $q->whereRaw('1 = 0'));
    }

    /** Najbliższa kolejka otwarta do typowania. */
    public static function next(): ?Matchday
    {
        $season = Season::current();

        return $season ? Matchday::where('season_id', $season->id)->where('status', MatchdayStatus::Planned->value)
            ->where('is_draft', false)->whereNotNull('kickoff_at')->where('kickoff_at', '>', now())
            ->orderBy('kickoff_at')->first() : null;
    }

    /** Automat (harmonogram): maile do tych, którzy porzucili grę i dawno nie dostali takiego maila. */
    public static function tick(): int
    {
        $next = self::next();
        if (! Modules::enabled(Modules::COMEBACK_MAIL) || ! $next instanceof Matchday || $next->kickoff_at === null
            || $next->kickoff_at->gt(now()->addDays(self::DAYS_BEFORE))) {
            return 0;
        }

        return self::send(self::away()->get(), $next);
    }

    /**
     * Wysyłka do podanych kont (także ręczna z panelu): tylko potwierdzone adresy, bez wypisanych z przypomnień
     * i bez tych, którzy dostali taki mail w ciągu REPEAT_DAYS dni.
     *
     * @param  iterable<User>  $users
     */
    public static function send(iterable $users, ?Matchday $next = null): int
    {
        $next ??= self::next();
        $sent = 0;
        foreach ($users as $user) {
            if ($user->email_verified_at === null || $user->email_reminder_hours === 0
                || ($user->comeback_mail_at !== null && $user->comeback_mail_at->gt(now()->subDays(self::REPEAT_DAYS)))) {
                continue;
            }
            try {
                $user->notify(new ComebackReminder($next, $user->hasRole(RoleName::Inactive->value)));
                $user->forceFill(['comeback_mail_at' => now()])->save();
                $sent++;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $sent;
    }
}
