<?php

namespace App\Support;

use App\Enums\MatchCompetition;
use App\Enums\MatchdayStatus;
use App\Models\LechMatch;
use App\Models\LechPlayer;
use Carbon\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * Import kadry i terminarza z wklejonego tekstu (etap 4 projektu „Typer dla każdego klubu”, 10.12.2026): nowy klub
 * nie wpisuje zawodników i meczów po jednym. Jeden wiersz = jeden zawodnik albo mecz, pola rozdziela średnik,
 * tabulator (kopia z arkusza), przecinek albo kreska „|”.
 *
 * Kadra:     numer; imię i nazwisko; pozycja; wychowanek     np. „1; Bartosz Mrozek; BR”, „43; Antoni Kozubal; POM; tak”
 * Terminarz: data i godzina; rywal; D/W; rozgrywki            np. „14.12.2026 18:00; Legia Warszawa; D; liga”
 *
 * Najpierw parse*() (podgląd z błędami w wierszach), potem import*() zapisuje poprawne wiersze. Kadra: ten sam
 * zawodnik (nazwisko bez wielkości liter) jest aktualizowany. Terminarz: mecz z tym samym rywalem tego samego dnia
 * jest aktualizowany, mecze rozegranych kolejek zostają bez zmian. Nic nie jest usuwane.
 */
final class RosterImport
{
    public const MAX_LINES = 200;

    private const POSITIONS = [
        'goalkeeper' => ['br', 'bramkarz', 'gk', 'g', 'goalkeeper', 'b'],
        'defender' => ['obr', 'obrońca', 'obronca', 'o', 'df', 'd', 'def', 'defender'],
        'midfielder' => ['pom', 'pomocnik', 'p', 'mf', 'm', 'mid', 'midfielder'],
        'forward' => ['nap', 'napastnik', 'n', 'fw', 'f', 'st', 'forward', 'striker'],
    ];

    private const COMPETITIONS = [
        'league' => ['liga', 'ekstraklasa', 'league', 'l', 'ligowy'],
        'champions_league' => ['lm', 'cl', 'ucl', 'liga mistrzów', 'liga mistrzow', 'champions league'],
        'europa_league' => ['le', 'el', 'uel', 'liga europy', 'europa league'],
        'conference_league' => ['lk', 'lke', 'uecl', 'liga konferencji', 'conference league'],
        'polish_cup' => ['pp', 'puchar', 'puchar polski', 'polish cup', 'cup'],
        'friendly' => ['sparing', 'towarzyski', 'friendly', 'mecz towarzyski'],
    ];

    private const YES = ['tak', 't', 'yes', 'y', '1', 'x', 'w', 'wychowanek', 'academy', 'a'];

    private const HOME = ['d', 'dom', 'h', 'home', 'u siebie', 'gospodarz'];

    private const AWAY = ['w', 'wyjazd', 'a', 'away', 'na wyjeździe', 'gość', 'gosc'];

    /**
     * @return list<array{line: int, text: string, error: ?string, data: array{name: string, number: ?int, position: string, is_academy: bool}|null}>
     */
    public static function parseSquad(string $text): array
    {
        $rows = [];
        foreach (self::lines($text) as $line => $raw) {
            $fields = self::fields($raw);
            $number = null;
            if ($fields !== [] && preg_match('/^\d{1,2}$/', $fields[0])) {
                $number = (int) array_shift($fields);
            }
            $name = Str::squish((string) array_shift($fields));
            $position = self::match($fields[0] ?? '', self::POSITIONS);
            $academy = in_array(mb_strtolower(trim($fields[1] ?? '')), self::YES, true);

            $error = match (true) {
                $name === '' || mb_strlen($name) > 80 => (string) __('Missing name or longer than 80 characters.'),
                $number !== null && ($number < 1 || $number > 99) => (string) __('The number must be from 1 to 99.'),
                $position === null => (string) __('Unknown position: use BR, OBR, POM or NAP.'),
                default => null,
            };

            $rows[] = ['line' => $line, 'text' => $raw, 'error' => $error,
                'data' => $error === null ? ['name' => $name, 'number' => $number, 'position' => (string) $position, 'is_academy' => $academy] : null];
        }

        return $rows;
    }

    /**
     * @return list<array{line: int, text: string, error: ?string, data: array{opponent: string, is_home: bool, competition: string, kickoff_at: ?Carbon}|null}>
     */
    public static function parseCalendar(string $text): array
    {
        $rows = [];
        foreach (self::lines($text) as $line => $raw) {
            $fields = self::fields($raw);
            $kickoff = self::date($fields[0] ?? '');
            $opponent = Str::squish($fields[1] ?? '');
            $side = mb_strtolower(trim($fields[2] ?? 'd'));
            $home = in_array($side, self::HOME, true) ? true : (in_array($side, self::AWAY, true) ? false : null);
            $competition = ($fields[3] ?? '') === '' ? MatchCompetition::DEFAULT->value : self::match($fields[3], self::COMPETITIONS);

            $error = match (true) {
                $kickoff === false => (string) __('Unknown date: use e.g. 14.12.2026 18:00 or 2026-12-14 18:00.'),
                $opponent === '' || mb_strlen($opponent) > 80 => (string) __('Missing opponent or longer than 80 characters.'),
                $home === null => (string) __('Home or away: use D (home) or W (away).'),
                $competition === null => (string) __('Unknown competition: use liga, PP, LM, LE, LK or sparing.'),
                default => null,
            };

            $rows[] = ['line' => $line, 'text' => $raw, 'error' => $error,
                'data' => $error === null ? ['opponent' => $opponent, 'is_home' => (bool) $home, 'competition' => (string) $competition, 'kickoff_at' => $kickoff ?: null] : null];
        }

        return $rows;
    }

    /** @return array{created: int, updated: int} */
    public static function importSquad(string $text): array
    {
        $created = $updated = 0;
        $existing = LechPlayer::all()->keyBy(fn (LechPlayer $p) => mb_strtolower($p->name));
        foreach (self::parseSquad($text) as $row) {
            if ($row['data'] === null) {
                continue;
            }
            $player = $existing[mb_strtolower($row['data']['name'])] ?? new LechPlayer;
            $player->exists ? $updated++ : $created++;
            // Istniejący zawodnik zachowuje zapis nazwiska z kadry, zmieniają się numer, pozycja i wychowanek.
            $player->fill($player->exists ? array_diff_key($row['data'], ['name' => true]) : $row['data'])->save();
            $existing[mb_strtolower($player->name)] = $player;
        }
        if ($created + $updated > 0) {
            Audit::log('lech_player.imported', null, [], ['created' => $created, 'updated' => $updated], __('Squad import'));
        }

        return ['created' => $created, 'updated' => $updated];
    }

    /** @return array{created: int, updated: int, skipped: int} */
    public static function importCalendar(string $text): array
    {
        $created = $updated = $skipped = 0;
        foreach (self::parseCalendar($text) as $row) {
            $data = $row['data'];
            if ($data === null) {
                continue;
            }
            $match = $data['kickoff_at'] === null ? null : LechMatch::query()
                ->whereRaw('lower(opponent) = ?', [mb_strtolower($data['opponent'])])
                ->whereDate('kickoff_at', $data['kickoff_at']->toDateString())
                ->first();
            if ($match !== null && $match->matchday()->where('status', MatchdayStatus::Played->value)->exists()) {
                $skipped++;

                continue;
            }
            $match ??= new LechMatch;
            $match->exists ? $updated++ : $created++;
            $match->fill($data)->save();
            $match->syncMatchday();
        }
        if ($created + $updated > 0) {
            Audit::log('lech_match.imported', null, [], ['created' => $created, 'updated' => $updated], __('Calendar import'));
        }

        return ['created' => $created, 'updated' => $updated, 'skipped' => $skipped];
    }

    /** @return array<int, string> numer wiersza (od 1) => tekst, bez pustych i nagłówka */
    private static function lines(string $text): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $i => $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || preg_match('/^(nr|numer|no|data|date)\b/iu', $line)) {
                continue;
            }
            $lines[$i + 1] = $line;
            if (count($lines) >= self::MAX_LINES) {
                break;
            }
        }

        return $lines;
    }

    /** @return list<string> */
    private static function fields(string $line): array
    {
        $separator = match (true) {
            str_contains($line, "\t") => "\t",
            str_contains($line, ';') => ';',
            str_contains($line, '|') => '|',
            default => ',',
        };

        return array_map('trim', explode($separator, $line));
    }

    /** @param  array<string, list<string>>  $aliases */
    private static function match(string $value, array $aliases): ?string
    {
        $value = mb_strtolower(Str::squish(rtrim($value, '.')));
        foreach ($aliases as $key => $names) {
            if ($value === $key || in_array($value, $names, true)) {
                return $key;
            }
        }

        return null;
    }

    /** Data z godziną. Sama data dostaje 12:00 (godzinę poprawia się w kalendarzu), pusta albo „?” = mecz bez terminu. */
    private static function date(string $value): Carbon|false|null
    {
        $value = Str::squish($value);
        if ($value === '' || in_array(mb_strtolower($value), ['?', '-', 'tbd', 'brak'], true)) {
            return null;
        }
        foreach (['d.m.Y H:i', 'j.n.Y H:i', 'Y-m-d H:i', 'd.m.Y, H:i', 'd/m/Y H:i', 'Y-m-d\TH:i', 'd.m.Y', 'j.n.Y', 'Y-m-d', 'd/m/Y'] as $format) {
            try {
                $date = Carbon::createFromFormat('!'.$format, $value);
            } catch (Throwable) {
                continue;
            }
            if ($date !== null && $date->format($format) === $value) {
                return str_contains($format, 'H') ? $date : $date->setTime(12, 0);
            }
        }

        return false;
    }
}
