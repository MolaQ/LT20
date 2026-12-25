<?php

namespace App\Support;

use App\Enums\MatchdayStatus;
use App\Enums\RoleName;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\User;
use App\Notifications\PushMessage;
use Throwable;

/**
 * Kanał gry na WhatsAppie (25.12.2026, pomysł MolaQ). WhatsApp nie daje oficjalnego API do publikacji na kanale
 * (Cloud API obsługuje tylko rozmowy), więc wpisy publikuje admin ręcznie, jak na X (App\Support\XQueue):
 * gra sama układa wpis o właściwej porze, wysyła adminowi push, a w panelu (Grafiki → Publikacja na WhatsApp)
 * „Udostępnij” otwiera okno udostępniania telefonu z grafiką i gotowym tekstem (resources/js/wa-queue.js).
 *
 * Trzy wpisy na kolejkę:
 *  - eve: dzień przed meczem (od EVE_HOURS do REMINDER_MINUTES przed gwizdkiem), grafika „Odliczanie do meczu”,
 *  - reminder: ostatnie REMINDER_MINUTES przed gwizdkiem (koniec typowania), ta sama grafika z aktualnym czasem,
 *  - results: po rozliczeniu kolejki (komplet wyników w najwyższej lidze, SocialAutoPost::resultsCandidate),
 *    grafika „Po kolejce”.
 * Stan wpisu (udostępniony albo pominięty, push do admina) jest w matchdays.whatsapp. Wszystko działa dopiero
 * po wpisaniu adresu kanału w panelu „Klub i marka” (config club.socials.whatsapp).
 */
final class WhatsAppQueue
{
    public const EVE = 'eve';

    public const REMINDER = 'reminder';

    public const RESULTS = 'results';

    public const KINDS = [self::EVE, self::REMINDER, self::RESULTS];

    /** Moduł „Kanał WhatsApp” (panel → Moduły). */
    public static function on(): bool
    {
        return Modules::enabled(Modules::WHATSAPP);
    }

    /** Adres kanału z panelu „Klub i marka” albo null (także przy wyłączonym module). */
    public static function channelUrl(): ?string
    {
        if (! self::on()) {
            return null;
        }
        $url = trim((string) config('club.socials.whatsapp'));

        return str_starts_with($url, 'https://') ? $url : null;
    }

    public static function enabled(): bool
    {
        return self::channelUrl() !== null;
    }

    /** Najbliższa opublikowana kolejka z rywalem i terminem w przyszłości. */
    public static function nextMatchday(): ?Matchday
    {
        $season = Season::current();

        return $season ? Matchday::where('season_id', $season->id)
            ->where('status', MatchdayStatus::Planned->value)
            ->where('is_draft', false)
            ->whereNotNull('opponent')
            ->whereNotNull('kickoff_at')
            ->where('kickoff_at', '>', now())
            ->orderBy('kickoff_at')
            ->first() : null;
    }

    /**
     * Wpisy do udostępnienia teraz, w kolejności: przypomnienie przed końcem typowania, dzień przed, po kolejce.
     *
     * @return list<array{kind: string, matchday: Matchday, title: string, source: string, url: string, graphic: string, text: string}>
     */
    public static function due(): array
    {
        $items = [];
        $next = self::nextMatchday();
        if ($next) {
            $minutes = now()->diffInMinutes($next->kickoff_at, true);
            if ($minutes <= Push::REMINDER_MINUTES && ! self::done($next, self::REMINDER)) {
                $items[] = self::item(self::REMINDER, $next);
            } elseif ($minutes > Push::REMINDER_MINUTES && $minutes <= Push::EVE_HOURS * 60 && ! self::done($next, self::EVE)) {
                $items[] = self::item(self::EVE, $next);
            }
        }

        $season = Season::current();
        $played = $season ? SocialAutoPost::resultsCandidate($season) : null;
        if ($played && ! self::done($played, self::RESULTS)) {
            $items[] = self::item(self::RESULTS, $played);
        }

        return $items;
    }

    /**
     * Ostatnio udostępnione i pominięte wpisy (do cofnięcia).
     *
     * @return list<array{kind: string, matchday: Matchday, at: string, title: string}>
     */
    public static function recent(int $limit = 6): array
    {
        $season = Season::current();
        if (! $season) {
            return [];
        }
        $out = [];
        foreach (Matchday::where('season_id', $season->id)->whereNotNull('whatsapp')->orderByDesc('number')->limit(4)->get() as $matchday) {
            foreach (self::KINDS as $kind) {
                $at = $matchday->whatsapp[$kind] ?? null;
                if (is_string($at)) {
                    $out[] = ['kind' => $kind, 'matchday' => $matchday, 'at' => $at, 'title' => self::title($kind, $matchday)];
                }
            }
        }
        usort($out, fn (array $a, array $b) => strcmp($b['at'], $a['at']));

        return array_slice($out, 0, $limit);
    }

    public static function done(Matchday $matchday, string $kind): bool
    {
        return filled($matchday->whatsapp[$kind] ?? null);
    }

    /** Wpis udostępniony albo pominięty: znika z kolejki. */
    public static function mark(Matchday $matchday, string $kind): void
    {
        abort_unless(in_array($kind, self::KINDS, true), 422);
        $matchday->forceFill(['whatsapp' => array_merge((array) $matchday->whatsapp, [$kind => now()->toIso8601String()])])->save();
    }

    /** Cofnięcie: wpis wraca do kolejki, jeśli wciąż jest na niego pora. */
    public static function restore(Matchday $matchday, string $kind): void
    {
        abort_unless(in_array($kind, self::KINDS, true), 422);
        $state = (array) $matchday->whatsapp;
        unset($state[$kind]);
        $matchday->forceFill(['whatsapp' => $state === [] ? null : $state])->save();
    }

    public static function title(string $kind, Matchday $matchday): string
    {
        return match ($kind) {
            self::EVE => __('Day before: matchday :number', ['number' => $matchday->number]),
            self::REMINDER => __('Reminder: matchday :number', ['number' => $matchday->number]),
            default => __('After matchday :number', ['number' => $matchday->number]),
        };
    }

    /**
     * @return array{kind: string, matchday: Matchday, title: string, source: string, url: string, graphic: string, text: string}
     */
    private static function item(string $kind, Matchday $matchday): array
    {
        $results = $kind === self::RESULTS;

        return [
            'kind' => $kind,
            'matchday' => $matchday,
            'title' => self::title($kind, $matchday),
            // Grafika ze strony grafik kolejki (ta sama, co w galerii i kolejce X), robiona w przeglądarce admina.
            'source' => $results ? 'summary' : 'matchday-graphics',
            'url' => route($results ? 'dashboard.matchday-summary' : 'dashboard.matchday-graphics', ['matchday' => $matchday->id]),
            'graphic' => $results ? __('After the matchday') : __('Countdown to the match'),
            'text' => self::text($kind, $matchday),
        ];
    }

    /** Gotowy tekst wpisu z linkiem (utm_source=whatsapp: wejścia z kanału w statystykach, App\Support\Referrals). */
    public static function text(string $kind, Matchday $matchday): string
    {
        $time = $matchday->kickoff_at?->format('H:i') ?? '';
        $tips = route('tips', ['matchday_slug' => 'kolejka-'.$matchday->number, 'utm_source' => 'whatsapp']);

        return match ($kind) {
            self::EVE => '📅 '.__('Matchday :number tomorrow!', ['number' => $matchday->number])."\n"
                .__(':fixture, :day, kick-off at :time. You tip until the first whistle: score, questions and squad.', ['fixture' => $matchday->fixture, 'day' => $matchday->kickoff_at?->translatedFormat('l') ?? '', 'time' => $time])."\n"
                .'👉 '.$tips,
            self::REMINDER => '⏰ '.__('Tipping closes soon!')."\n"
                .__(':fixture, kick-off at :time. Last chance for your tip and squad.', ['fixture' => $matchday->fixture, 'time' => $time])."\n"
                .'👉 '.$tips,
            default => '🏁 '.__('Matchday :number settled: :score.', ['number' => $matchday->number, 'score' => $matchday->resultLine(club: (string) (config('club.short_name') ?: config('club.name')))])."\n"
                .__('Tables, your points and the stars of the matchday:')."\n"
                .'👉 '.route('results', ['utm_source' => 'whatsapp']),
        };
    }

    /**
     * Harmonogram (co 5 minut): admin z włączonymi powiadomieniami dostaje push o nowym wpisie do udostępnienia,
     * raz na wpis (matchdays.whatsapp.notify_rodzaj).
     */
    public static function tick(): int
    {
        if (! self::enabled() || ! Push::enabled()) {
            return 0;
        }
        $sent = 0;
        foreach (self::due() as $item) {
            $matchday = $item['matchday'];
            $flag = 'notify_'.$item['kind'];
            if (filled($matchday->whatsapp[$flag] ?? null)) {
                continue;
            }
            $matchday->forceFill(['whatsapp' => array_merge((array) $matchday->whatsapp, [$flag => now()->toIso8601String()])])->save();
            $admins = User::role(RoleName::Admin->value)->whereHas('pushSubscriptions')->get();
            foreach ($admins as $admin) {
                try {
                    $admin->notify((new PushMessage(
                        'A post for WhatsApp is waiting',
                        ':title: share it on the channel.',
                        route('dashboard.whatsapp'),
                        'whatsapp-'.$item['kind'],
                        [],
                        ['title' => $item['title']],
                    ))->locale($admin->locale ?: config('app.locale')));
                    $sent++;
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }

        return $sent;
    }
}
