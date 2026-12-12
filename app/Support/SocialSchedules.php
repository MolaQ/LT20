<?php

namespace App\Support;

use App\Enums\CompetitionType;
use App\Models\Competition;
use App\Models\Fixture;
use App\Models\Season;
use App\Models\SocialPost;
use App\Models\SocialSchedule;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Planowanie wpisów na Facebooku (02.12.2026):
 *  - grafika z podglądu udostępniania („Zaplanuj”) albo z pliku w panelu: PNG zapisany od razu w storage/app/social,
 *  - tabela rozgrywek (liga, Liga podwórkowa, Liga Legend): rysowana w chwili publikacji po ostatniej rozegranej kolejce,
 *    więc wpis zaplanowany na poniedziałek pokaże tabelę po weekendzie.
 * Harmonogram (social:publish co 5 minut) publikuje wpisy, których termin minął. Podpis #LechTYPER i adres strony
 * dokleja zawsze App\Support\Facebook::publish.
 */
final class SocialSchedules
{
    public const DISK = 'local';

    public static function image(string $png, string $message, Carbon $at, ?int $userId = null): SocialSchedule
    {
        return self::images([$png], $message, $at, $userId);
    }

    /**
     * Wpis z kilkoma grafikami naraz (np. wszystkie grupy Ligi Mistrzów): album na Facebooku i karuzela na Instagramie.
     * Pierwsza grafika jest też podglądem w kalendarzu.
     *
     * @param  list<string>  $pngs
     */
    public static function images(array $pngs, string $message, Carbon $at, ?int $userId = null): SocialSchedule
    {
        $paths = [];
        foreach (array_slice($pngs, 0, Instagram::CAROUSEL_MAX) as $png) {
            $path = 'social/'.now()->format('Ymd-His').'-'.Str::random(8).'.png';
            Storage::disk(self::DISK)->put($path, $png);
            $paths[] = $path;
        }

        return SocialSchedule::create([
            'source' => SocialSchedule::IMAGE,
            'image_path' => $paths[0] ?? null,
            'images' => count($paths) > 1 ? $paths : null,
            'message' => trim($message),
            'publish_at' => $at,
            'user_id' => $userId,
        ]);
    }

    /**
     * Najbliższy wolny termin w kolejce publikacji („+ Kolejka” bez daty): pół godziny po ostatnim czekającym wpisie,
     * a przy pustej kolejce najbliższa pełna godzina albo wpół do; zawsze w oknie serii 8:00–22:00 (SocialRecap).
     */
    public static function nextFree(): Carbon
    {
        $last = SocialSchedule::where('status', SocialSchedule::PENDING)->where('publish_at', '>', now())->max('publish_at');

        return $last ? SocialRecap::nextSlot(Carbon::parse($last)) : SocialRecap::firstSlot(Carbon::now()->addMinutes(5));
    }

    public static function table(Competition $competition, string $message, Carbon $at, ?int $userId = null): SocialSchedule
    {
        return SocialSchedule::create([
            'source' => SocialSchedule::TABLE,
            'competition_id' => $competition->id,
            'message' => trim($message),
            'publish_at' => $at,
            'user_id' => $userId,
        ]);
    }

    /**
     * Rozgrywki bieżącego sezonu z tabelą (bez pucharu i pucharów europejskich).
     *
     * @return Collection<int, Competition>
     */
    public static function tableCompetitions(?Season $season = null): Collection
    {
        $season ??= Season::current();

        return Competition::where('season_id', $season->id ?? 0)
            ->whereIn('type', [CompetitionType::League->value, CompetitionType::Swiss->value, CompetitionType::Legends->value])
            ->orderByRaw('case type when ? then 0 when ? then 1 else 2 end', [CompetitionType::League->value, CompetitionType::Legends->value])
            ->orderBy('tier')->orderBy('division')
            ->get();
    }

    /** Ostatnia kolejka rozgrywek z wynikiem (0, gdy jeszcze żadnej). */
    public static function lastRound(Competition $competition): int
    {
        return (int) Fixture::where('competition_id', $competition->id)->whereNotNull('home_goals')->max('round');
    }

    /** Domyślny tekst wpisu z tabelą. */
    public static function tableMessage(Competition $competition): string
    {
        return __('The :competition table. Where is your team?', ['competition' => $competition->name ?: $competition->type->label()]);
    }

    /** Publikuje wpisy, których termin minął. */
    public static function due(): int
    {
        $sent = 0;
        foreach (SocialSchedule::where('status', SocialSchedule::PENDING)->where('publish_at', '<=', now())->orderBy('publish_at')->limit(5)->get() as $schedule) {
            $sent += (int) (self::publish($schedule)->status === SocialSchedule::PUBLISHED);
        }

        return $sent;
    }

    public static function publish(SocialSchedule $schedule, ?int $userId = null): SocialSchedule
    {
        Instagram::$limited = false;
        $png = null;
        $link = null;

        if ($schedule->source === SocialSchedule::TABLE) {
            $competition = $schedule->competition;
            $round = $competition ? max(1, self::lastRound($competition)) : 1;
            $png = $competition && Graphic::available() ? OgImage::table($competition, $round) : null;
            $season = $competition ? Season::find($competition->season_id) : null;
            $link = $competition && $season
                ? route('results', ['season_slug' => 'sezon-'.$season->number, 'competition_slug' => $competition->slug(), 'round_slug' => 'kolejka-'.$round])
                : route('results');
        } elseif ($schedule->image_path && Storage::disk(self::DISK)->exists($schedule->image_path)) {
            $png = (string) Storage::disk(self::DISK)->get($schedule->image_path);
        }

        if ($schedule->source === SocialSchedule::IMAGE && count($schedule->images ?? []) > 1) {
            // Kilka grafik z galerii w jednym wpisie.
            $post = Facebook::publishMany($schedule->message, self::load($schedule->images ?? []), null, SocialPost::MANUAL, null, $userId ?? $schedule->user_id, $schedule->networks);
        } elseif ($schedule->source === SocialSchedule::RECAP) {
            // Seria po kolejce: gotowe grafiki (jedna albo kilka: album i karuzela) i link zapisany przy planowaniu.
            $post = Facebook::publishMany($schedule->message, self::load($schedule->images ?? []), $schedule->link, SocialPost::RECAP, $schedule->matchday_id, $userId ?? $schedule->user_id, $schedule->networks);
        } else {
            $post = Facebook::publish($schedule->message, $png, $link, SocialPost::MANUAL, null, $userId ?? $schedule->user_id, $schedule->networks);
        }

        // Limit zapytań Instagrama: wpis tylko na Instagram czeka w kolejce do końca przerwy, a przy wpisie na obie sieci
        // Instagram dostaje osobny wpis w kolejce (Facebook już poszedł).
        if (Instagram::limited() && $schedule->wants('instagram')) {
            $retryAt = (Instagram::pausedUntil() ?? Carbon::now()->addMinutes(Instagram::PAUSE_MINUTES))->copy()->addMinutes(5);
            if (! $schedule->wants('facebook')) {
                $schedule->forceFill(['publish_at' => $retryAt, 'error' => $post->error, 'social_post_id' => $post->id])->save();

                return $schedule;
            }
            self::retryOnInstagram($schedule, $retryAt);
        }

        $schedule->forceFill([
            'status' => $post->status === SocialPost::PUBLISHED ? SocialSchedule::PUBLISHED : SocialSchedule::FAILED,
            'social_post_id' => $post->id,
            'error' => $post->error,
        ])->save();

        if ($schedule->status === SocialSchedule::PUBLISHED) {
            self::deleteFiles($schedule);
        }

        return $schedule;
    }

    /** Kopia wpisu tylko na Instagram (z kopią grafik, bo pliki oryginału znikają po publikacji). */
    private static function retryOnInstagram(SocialSchedule $schedule, Carbon $at): SocialSchedule
    {
        $copy = fn (?string $path) => $path && Storage::disk(self::DISK)->exists($path)
            ? tap('social/'.now()->format('Ymd-His').'-'.Str::random(8).'.png', fn (string $to) => Storage::disk(self::DISK)->copy($path, $to))
            : null;
        $images = $schedule->images ? array_values(array_filter(array_map($copy, $schedule->images))) : null;

        // Kopie po limicie idą co 30 minut, a nie wszystkie naraz po przerwie (wtedy od razu wpadłyby w kolejny limit).
        $last = SocialSchedule::where('status', SocialSchedule::PENDING)->where('publish_at', '>=', $at)->get(['publish_at', 'networks'])
            ->filter(fn (SocialSchedule $s) => $s->networks === ['instagram'])
            ->max('publish_at');
        if ($last) {
            $at = Carbon::parse($last)->addMinutes(30);
        }

        return SocialSchedule::create([
            'source' => $schedule->source,
            'competition_id' => $schedule->competition_id,
            'matchday_id' => $schedule->matchday_id,
            'recap' => $schedule->recap,
            'image_path' => $images[0] ?? $copy($schedule->image_path),
            'images' => $images ?: null,
            'message' => $schedule->message,
            'link' => $schedule->link,
            'networks' => ['instagram'],
            'publish_at' => $at,
            'user_id' => $schedule->user_id,
        ]);
    }

    public static function cancel(SocialSchedule $schedule): void
    {
        self::deleteFiles($schedule);
        $schedule->forceFill(['status' => SocialSchedule::CANCELLED])->save();
    }

    /**
     * Zapisane grafiki wpisu (brakujące pliki pomijamy).
     *
     * @param  list<string>  $paths
     * @return list<string>
     */
    private static function load(array $paths): array
    {
        return array_values(array_filter(array_map(
            fn (string $path) => Storage::disk(self::DISK)->exists($path) ? (string) Storage::disk(self::DISK)->get($path) : null,
            $paths,
        )));
    }

    /** Pliki grafik wpisu (pojedyncza i wszystkie z serii po kolejce). */
    private static function deleteFiles(SocialSchedule $schedule): void
    {
        $paths = array_filter(array_unique(array_merge([$schedule->image_path], $schedule->images ?? [])));
        if ($paths !== []) {
            Storage::disk(self::DISK)->delete(array_values($paths));
        }
    }
}
