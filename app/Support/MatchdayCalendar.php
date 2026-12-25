<?php

namespace App\Support;

use App\Enums\MatchdayStatus;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\Tip;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Kolejki w kalendarzu telefonu (25.12.2026, pomysł MolaQ): osobisty link do subskrypcji (iCalendar, .ics) z meczami
 * bieżącego sezonu. Wydarzenie zaczyna się o pierwszym gwizdku, bo wtedy zamyka się typowanie (regulamin, punkt 3),
 * ma przypomnienie ustawione przez gracza (users.calendar_prefs.alarm, minuty przed gwizdkiem) i link do typowania.
 * Kolejka z typem gracza dostaje w tytule ✅ (prefs.done), po meczu tytuł pokazuje wynik. Na życzenie (prefs.extra)
 * opis wylicza rozgrywki gracza w tej kolejce, sparingi też, z liczbą zawodników w składzie (App\Support\MySquads).
 * Kalendarz pobiera link co jakiś czas (REFRESH-INTERVAL), więc przełożony mecz przesuwa się sam.
 * Link zawiera losowy token (users.calendar_token): nowy link unieważnia stary. Jedna kolejka bez konta: event().
 */
final class MatchdayCalendar
{
    /** Przypomnienie: minuty przed gwizdkiem (0 = bez przypomnienia). */
    public const ALARMS = [30, 120, 1440, 0];

    /** Domyślnie 2 godziny przed gwizdkiem, tak jak push „ostatni dzwonek” (Push::REMINDER_MINUTES). */
    public const DEFAULT_ALARM = 120;

    /** Długość wydarzenia: mecz z przerwą. */
    public const MATCH_MINUTES = 110;

    /** Jak często kalendarz ma pobierać link (podpowiedź; Google i tak robi to rzadziej). */
    public const REFRESH = 'PT1H';

    /** Początek liczenia numeru wersji wydarzenia (1.01.2026). */
    private const EPOCH = 1767225600;

    /** Moduł „Kolejki w kalendarzu telefonu” (panel → Moduły). */
    public static function on(): bool
    {
        return Modules::enabled(Modules::CALENDAR);
    }

    /**
     * @return array{alarm: int, done: bool, extra: bool}
     */
    public static function prefs(User $user): array
    {
        $saved = (array) $user->calendar_prefs;
        $alarm = (int) ($saved['alarm'] ?? self::DEFAULT_ALARM);

        return [
            'alarm' => in_array($alarm, self::ALARMS, true) ? $alarm : self::DEFAULT_ALARM,
            'done' => (bool) ($saved['done'] ?? true),
            'extra' => (bool) ($saved['extra'] ?? false),
        ];
    }

    /** @param  array{alarm?: int, done?: bool, extra?: bool}  $prefs */
    public static function savePrefs(User $user, array $prefs): void
    {
        $user->forceFill(['calendar_prefs' => array_merge(self::prefs($user), array_intersect_key($prefs, array_flip(['alarm', 'done', 'extra'])))])->save();
    }

    /** Token osobistego linku: tworzony przy pierwszym użyciu. */
    public static function token(User $user): string
    {
        if (blank($user->calendar_token)) {
            $user->forceFill(['calendar_token' => Str::random(40)])->save();
        }

        return (string) $user->calendar_token;
    }

    /** Nowy link: stary przestaje działać (np. gdy gracz udostępnił go przez pomyłkę). */
    public static function resetToken(User $user): string
    {
        $user->forceFill(['calendar_token' => Str::random(40)])->save();

        return (string) $user->calendar_token;
    }

    public static function userFor(string $token): ?User
    {
        return self::on() && strlen($token) === 40 ? User::where('calendar_token', $token)->first() : null;
    }

    /**
     * Adresy do dodania kalendarza: zwykły (https), webcal (iPhone, Mac, Outlook na komputerze), Google i Outlook w sieci.
     *
     * @return array{https: string, webcal: string, google: string, outlook: string}
     */
    public static function links(User $user): array
    {
        $https = route('calendar.feed', ['token' => self::token($user)]);
        $webcal = (string) preg_replace('#^https?://#', 'webcal://', $https);

        return [
            'https' => $https,
            'webcal' => $webcal,
            'google' => 'https://calendar.google.com/calendar/render?cid='.rawurlencode($webcal),
            'outlook' => 'https://outlook.live.com/calendar/0/addfromweb?url='.rawurlencode($https).'&name='.rawurlencode(self::name()),
        ];
    }

    /** Nazwa kalendarza w telefonie: nazwa gry. */
    public static function name(): string
    {
        return ClubText::game();
    }

    /**
     * Kolejki do kalendarza: opublikowane, z rywalem i terminem, bez przełożonych (bez pewnej daty), z bieżącego sezonu.
     *
     * @return Collection<int, Matchday>
     */
    public static function matchdays(): Collection
    {
        $season = Season::current();
        if (! $season) {
            return collect();
        }

        return Matchday::where('season_id', $season->id)
            ->where('is_draft', false)
            ->where('status', '!=', MatchdayStatus::Postponed->value)
            ->whereNotNull('kickoff_at')
            ->whereNotNull('opponent')
            ->orderBy('kickoff_at')
            ->get();
    }

    /** Osobisty kalendarz gracza (cały sezon). */
    public static function feed(User $user): string
    {
        $prefs = self::prefs($user);
        $matchdays = self::matchdays();
        $tipped = $prefs['done'] && $matchdays->isNotEmpty()
            ? Tip::where('user_id', $user->id)->whereIn('matchday_id', $matchdays->pluck('id'))->pluck('matchday_id')->flip()
            : collect();

        $events = array_values($matchdays->map(fn (Matchday $matchday) => self::vevent(
            $matchday,
            $prefs['alarm'],
            $prefs['done'] ? $tipped->has($matchday->id) : null,
            $prefs['extra'] && $matchday->isUpcoming() ? self::squads($user, $matchday) : [],
        ))->all());

        return self::calendar($events, true);
    }

    /** Jedna kolejka (plik .ics z karty meczu): bez danych gracza, z domyślnym przypomnieniem. */
    public static function single(Matchday $matchday): string
    {
        return self::calendar([self::vevent($matchday, self::DEFAULT_ALARM, null, [])], false);
    }

    /**
     * Rozgrywki gracza w kolejce do opisu: „II liga: skład 4/6”.
     *
     * @return list<string>
     */
    private static function squads(User $user, Matchday $matchday): array
    {
        try {
            return array_map(
                fn (array $squad) => __(':competition: squad :count/:max', ['competition' => $squad['name'], 'count' => count($squad['players']), 'max' => $squad['max']]),
                MySquads::for($user->id, $matchday),
            );
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * @param  bool|null  $tipped  null = bez znacznika (kalendarz bez danych gracza albo znacznik wyłączony)
     * @param  list<string>  $squads
     * @return list<string>
     */
    private static function vevent(Matchday $matchday, int $alarm, ?bool $tipped, array $squads): array
    {
        $kickoff = $matchday->kickoff_at->copy()->utc();
        $played = $matchday->status === MatchdayStatus::Played && $matchday->lech_goals !== null;
        $label = __('Matchday :number', ['number' => $matchday->number]);
        $match = $played
            ? $matchday->resultLine(club: (string) (config('club.short_name') ?: config('club.name')))
            : $matchday->fixture;
        $summary = ($tipped ? '✅ ' : '⚽ ').$label.': '.$match;

        $tipUrl = route('tips', ['matchday_slug' => 'kolejka-'.$matchday->number]);
        $lines = [];
        if ($played) {
            $lines[] = __('Final score: :score.', ['score' => $match]);
        } else {
            $lines[] = __('Tipping closes with the first whistle at :time.', ['time' => $matchday->kickoff_at->format('H:i')]);
            if ($tipped !== null) {
                $lines[] = $tipped ? __('Your tip is in. You can change it until kick-off.') : __('Your tip: not yet.');
            }
            if ($squads !== []) {
                $lines[] = __('Your competitions in this matchday:');
                foreach ($squads as $squad) {
                    $lines[] = '• '.$squad;
                }
            }
        }
        $lines[] = $tipUrl;

        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'typer';
        $event = [
            'BEGIN:VEVENT',
            'UID:matchday-'.$matchday->id.'@'.$host,
            'DTSTAMP:'.now()->utc()->format('Ymd\THis\Z'),
            'LAST-MODIFIED:'.($matchday->updated_at ?? now())->copy()->utc()->format('Ymd\THis\Z'),
            // Każda zmiana kolejki (np. nowa godzina) podnosi numer wersji, żeby kalendarz z pobranym plikiem przyjął nowy termin.
            'SEQUENCE:'.max(0, intdiv(($matchday->updated_at ?? now())->getTimestamp() - self::EPOCH, 60)),
            'DTSTART:'.$kickoff->format('Ymd\THis\Z'),
            'DTEND:'.$kickoff->copy()->addMinutes(self::MATCH_MINUTES)->format('Ymd\THis\Z'),
            'SUMMARY:'.self::escape($summary),
            'DESCRIPTION:'.self::escape(implode("\n", $lines)),
            'URL:'.$tipUrl,
            'TRANSP:TRANSPARENT',
        ];
        if (filled($matchday->competitionLabel())) {
            $event[] = 'CATEGORIES:'.self::escape((string) $matchday->competitionLabel());
        }
        // Przypomnienie tylko przed meczem, który jeszcze się nie zaczął, i tylko, gdy gracz go nie ma już z typem.
        if ($alarm > 0 && ! $played && $tipped !== true) {
            array_push($event,
                'BEGIN:VALARM',
                'ACTION:DISPLAY',
                'DESCRIPTION:'.self::escape(__(':matchday: tipping closes at :time', ['matchday' => $label, 'time' => $matchday->kickoff_at->format('H:i')])),
                'TRIGGER:-PT'.$alarm.'M',
                'END:VALARM',
            );
        }
        $event[] = 'END:VEVENT';

        return $event;
    }

    /** @param  list<list<string>>  $events */
    private static function calendar(array $events, bool $subscription): string
    {
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//'.self::escape(Engine::NAME).'//'.self::escape(self::name()).'//PL',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
        ];
        if ($subscription) {
            array_push($lines,
                'X-WR-CALNAME:'.self::escape(self::name()),
                'X-WR-CALDESC:'.self::escape(__('Matchdays of :game with the end of tipping.', ['game' => self::name()])),
                'X-WR-TIMEZONE:'.config('app.timezone', 'Europe/Warsaw'),
                'REFRESH-INTERVAL;VALUE=DURATION:'.self::REFRESH,
                'X-PUBLISHED-TTL:'.self::REFRESH,
            );
        }
        foreach ($events as $event) {
            array_push($lines, ...$event);
        }
        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map(self::fold(...), $lines))."\r\n";
    }

    /** Tekst w iCalendar: ukośnik, średnik, przecinek i nowa linia poprzedzone ukośnikiem. */
    public static function escape(string $text): string
    {
        return str_replace(['\\', ';', ',', "\r\n", "\n"], ['\\\\', '\;', '\,', '\n', '\n'], $text);
    }

    /** Linie dłuższe niż 75 bajtów łamane spacją na początku następnej (RFC 5545), bez dzielenia znaków UTF-8. */
    public static function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }
        $out = [];
        $current = '';
        foreach (mb_str_split($line) as $char) {
            $limit = $out === [] ? 75 : 74;
            if (strlen($current) + strlen($char) > $limit) {
                $out[] = $current;
                $current = '';
            }
            $current .= $char;
        }
        $out[] = $current;

        return implode("\r\n ", $out);
    }

    /** Nazwa pliku jednej kolejki: kolejka-7.ics. */
    public static function filename(Matchday $matchday): string
    {
        return 'kolejka-'.$matchday->number.'.ics';
    }

    /** Czy kolejkę można dodać do kalendarza (karta meczu). */
    public static function addable(Matchday $matchday): bool
    {
        return self::on() && ! $matchday->is_draft && $matchday->kickoff_at !== null && filled($matchday->opponent)
            && $matchday->status === MatchdayStatus::Planned;
    }
}
