<?php

namespace App\Support;

use App\Enums\RoleName;
use App\Enums\SeasonStatus;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\User;
use App\Notifications\SeasonInvite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Kampania przed nowym sezonem (15.12.2026): odliczanie na stronie głównej, grafika w Grafikach promocyjnych
 * i jednorazowy mail „nowy sezon startuje” do wszystkich graczy (także tych, którzy przestali grać).
 * Start sezonu to początek jego pierwszej kolejki z ustawioną datą; bez niej nic się nie pokazuje.
 */
final class SeasonLaunch
{
    /** Odliczanie widać na stronie głównej najwcześniej tyle dni przed startem. */
    public const COUNTDOWN_DAYS = 45;

    /** Następny sezon w przygotowaniu (szkic albo zatwierdzony) po bieżącym. */
    public static function next(): ?Season
    {
        $current = Season::current();

        return Season::whereIn('status', [SeasonStatus::Draft->value, SeasonStatus::Approved->value])
            ->when($current, fn ($q) => $q->where('number', '>', $current->number))
            ->orderBy('number')->first();
    }

    /** Początek pierwszej kolejki sezonu albo null, gdy daty jeszcze nie ma. */
    public static function startsAt(?Season $season): ?Carbon
    {
        if (! $season) {
            return null;
        }
        $at = Matchday::where('season_id', $season->id)->whereNotNull('kickoff_at')->min('kickoff_at');

        return $at ? Carbon::parse((string) $at) : null;
    }

    /**
     * Sezon i jego start do odliczania (tylko przyszły start w ciągu COUNTDOWN_DAYS dni), w pamięci na 5 minut.
     *
     * @return array{season: Season, at: Carbon}|null
     */
    public static function countdown(): ?array
    {
        $data = Cache::remember('season-launch:countdown', 300, function () {
            $season = self::next();
            $at = self::startsAt($season);

            return $season && $at ? ['id' => $season->id, 'at' => $at->toIso8601String()] : null;
        });
        if (! is_array($data) || ! ($season = Season::find((int) ($data['id'] ?? 0)))) {
            return null;
        }
        $at = Carbon::parse((string) ($data['at'] ?? ''));

        return $at->isFuture() && $at->lt(now()->addDays(self::COUNTDOWN_DAYS)) ? ['season' => $season, 'at' => $at] : null;
    }

    /**
     * Adresaci maila: konta z rolą (bez bana), z potwierdzonym adresem, które nie wypisały się z przypomnień.
     *
     * @return Builder<User>
     */
    public static function recipients(): Builder
    {
        return User::query()
            ->whereHas('roles')
            ->whereDoesntHave('roles', fn ($q) => $q->where('name', RoleName::Banned->value))
            ->whereNotNull('email_verified_at')
            ->where('email_reminder_hours', '!=', 0);
    }

    /** Wysyłka maila o nowym sezonie (raz na sezon, z panelu). Zwraca liczbę wysłanych. */
    public static function invite(Season $season): int
    {
        if ($season->invite_mail_at !== null) {
            return 0;
        }
        $at = self::startsAt($season);
        $season->forceFill(['invite_mail_at' => now()])->save();
        $sent = 0;
        foreach (self::recipients()->cursor() as $user) {
            try {
                $user->notify(new SeasonInvite($season, $at));
                $sent++;
            } catch (Throwable $e) {
                report($e);
            }
        }
        Audit::log('season.invite', null, [], ['sent' => $sent], $season->title);

        return $sent;
    }
}
