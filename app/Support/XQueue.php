<?php

namespace App\Support;

use App\Enums\MatchdayStatus;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\Tip;
use App\Models\XQueueItem;
use Carbon\CarbonInterface;

/**
 * Kolejka ręcznej publikacji na X (panel → Publikacja na X, 11.12.2026). Dwa osobne zestawy:
 *  - „Po kolejce” (summary): grafiki do wrzucenia po każdej rozegranej kolejce, plus „Jak typują kibice”
 *    (wraca po nowych typach) i „Odliczanie do meczu” (raz na dobę przed meczem),
 *  - „Promocja” (promo): grafiki promocyjne gry, które krążą: po publikacji znikają na 3 dni i wracają na koniec kolejki.
 * Grafikę wskazuje strona galerii (App\Support\SocialGallery, klucz source) i jej tytuł. Obrazki robi przeglądarka
 * (resources/js/x-queue.js) tym samym kodem co galeria mediów, więc są zawsze aktualne. „Opublikuj na X” kopiuje
 * obrazek do schowka, otwiera nowy post na X w nowej karcie i zdejmuje grafikę z kolejki.
 */
final class XQueue
{
    public const SUMMARY = 'summary';

    public const PROMO = 'promo';

    public const SETS = [self::SUMMARY, self::PROMO];

    /** Tytuł wpisu „cała strona”: wszystkie grafiki strony, ile by ich nie było (np. gwiazdy kolejki). */
    public const ALL = '*';

    /** Po każdej rozegranej kolejce. */
    public const MATCHDAY = 'matchday';

    /** Po nowych typach na najbliższy mecz (co najmniej TIPS_STEP nowych). */
    public const TIPS = 'tips';

    /** Raz na dobę, dopóki najbliższy mecz się nie zacznie. */
    public const DAILY = 'daily';

    /** Co ROTATE_DAYS dni, na końcu kolejki. */
    public const ROTATE = 'rotate';

    public const REPEATS = [self::MATCHDAY, self::TIPS, self::DAILY, self::ROTATE];

    public const ROTATE_DAYS = 3;

    public const DAILY_HOURS = 24;

    public const TIPS_STEP = 10;

    /** @return array<string, string> */
    public static function repeatLabels(): array
    {
        return [
            self::MATCHDAY => __('After every matchday'),
            self::TIPS => __('After new tips'),
            self::DAILY => __('Once a day before the match'),
            self::ROTATE => __('Every :n days', ['n' => self::ROTATE_DAYS]),
        ];
    }

    /** Ostatnia rozegrana kolejka bieżącego sezonu (jej podsumowanie trafia do kolejki). */
    public static function summaryMatchday(): ?Matchday
    {
        $season = Season::current();

        return $season ? Matchday::where('season_id', $season->id)->where('status', MatchdayStatus::Played->value)->orderByDesc('number')->first() : null;
    }

    /** Najbliższa kolejka z meczem w przyszłości (typy kibiców i odliczanie). */
    public static function nextMatchday(): ?Matchday
    {
        $season = Season::current();

        return $season ? Matchday::where('season_id', $season->id)->where('status', '!=', MatchdayStatus::Played->value)
            ->whereNotNull('kickoff_at')->where('kickoff_at', '>', now())->orderBy('kickoff_at')->first() : null;
    }

    /**
     * Stan potrzebny regułom powrotu, liczony raz na wywołanie.
     *
     * @return array{summary: ?Matchday, next: ?Matchday, tips: int}
     */
    public static function context(): array
    {
        $next = self::nextMatchday();

        return [
            'summary' => self::summaryMatchday(),
            'next' => $next,
            'tips' => $next ? Tip::where('matchday_id', $next->id)->count() : 0,
        ];
    }

    /**
     * Kiedy grafika wróci do kolejki: null = jest w kolejce teraz, CarbonInterface = wraca o tej porze,
     * 'next' = wraca po następnej kolejce, po nowych typach albo przed następnym meczem (bez znanej godziny).
     *
     * @param  array{summary: ?Matchday, next: ?Matchday, tips: int}  $context
     */
    public static function returns(XQueueItem $item, array $context): CarbonInterface|string|null
    {
        return match ($item->repeat) {
            self::TIPS => $context['next'] && $context['tips'] > 0
                && ($item->published_matchday_id !== $context['next']->id || $context['tips'] >= (int) $item->published_tips + self::TIPS_STEP) ? null : 'next',
            self::DAILY => ! $context['next'] ? 'next' : (! $item->published_at || $item->published_at->lte(now()->subHours(self::DAILY_HOURS)) ? null : $item->published_at->copy()->addHours(self::DAILY_HOURS)),
            self::ROTATE => ! $item->published_at || $item->published_at->lte(now()->subDays(self::ROTATE_DAYS)) ? null : $item->published_at->copy()->addDays(self::ROTATE_DAYS),
            default => $context['summary'] && $item->published_matchday_id !== $context['summary']->id ? null : 'next',
        };
    }

    /**
     * Zestaw w kolejności: grafiki do publikacji teraz (due) i czekające na powrót (waiting, z terminem).
     *
     * @return array{due: list<XQueueItem>, waiting: list<array{item: XQueueItem, returns: CarbonInterface|string}>}
     */
    public static function set(string $set): array
    {
        $context = self::context();
        $due = [];
        $waiting = [];
        foreach (XQueueItem::where('set', $set)->orderBy('position')->orderBy('id')->get() as $item) {
            $returns = self::returns($item, $context);
            if ($returns === null) {
                $due[] = $item;
            } else {
                $waiting[] = ['item' => $item, 'returns' => $returns];
            }
        }

        return ['due' => $due, 'waiting' => $waiting];
    }

    /** Domyślna reguła powrotu dla nowej grafiki w zestawie. */
    public static function defaultRepeat(string $set, string $title): string
    {
        return match (true) {
            $set === self::PROMO => self::ROTATE,
            $title === __('How the fans tip') => self::TIPS,
            $title === __('Countdown to the match') => self::DAILY,
            default => self::MATCHDAY,
        };
    }

    /** Dodanie grafiki do zestawu (na koniec); już dodana zostaje, gdzie była. */
    public static function add(string $set, string $source, string $title): XQueueItem
    {
        abort_unless(in_array($set, self::SETS, true), 404);
        $title = trim($title);

        return XQueueItem::firstOrCreate(
            ['set' => $set, 'source' => mb_substr($source, 0, 64), 'title' => mb_substr($title, 0, 191)],
            ['repeat' => self::defaultRepeat($set, $title), 'position' => (int) XQueueItem::where('set', $set)->max('position') + 1],
        );
    }

    /** Grafika opublikowana (albo pominięta): znika z kolejki do powrotu; promocja wraca na koniec. */
    public static function published(XQueueItem $item): void
    {
        $context = self::context();
        $item->published_at = now();
        $item->published_matchday_id = match ($item->repeat) {
            self::TIPS, self::DAILY => $context['next']?->id,
            default => $context['summary']?->id,
        };
        $item->published_tips = $item->repeat === self::TIPS ? $context['tips'] : null;
        if ($item->repeat === self::ROTATE) {
            $item->position = (int) XQueueItem::where('set', $item->set)->max('position') + 1;
        }
        $item->save();
    }

    /** Powrót do kolejki od razu (cofnięcie publikacji). */
    public static function restore(XQueueItem $item): void
    {
        $item->forceFill(['published_at' => null, 'published_matchday_id' => null, 'published_tips' => null])->save();
    }

    /** @param  list<int|string>  $ids  nowa kolejność grafik zestawu (pozostałe na końcu, jak były) */
    public static function reorder(string $set, array $ids): void
    {
        $items = XQueueItem::where('set', $set)->orderBy('position')->orderBy('id')->get()->keyBy('id');
        $order = array_values(array_unique(array_merge(
            array_values(array_filter(array_map('intval', $ids), fn (int $id) => $items->has($id))),
            $items->keys()->map(fn ($id) => (int) $id)->all(),
        )));
        foreach ($order as $i => $id) {
            $item = $items->get($id);
            if ($item && $item->position !== $i + 1) {
                $item->forceFill(['position' => $i + 1])->save();
            }
        }
    }

    /**
     * Zestawy na start (pierwsze otwarcie strony): grafiki podsumowania kolejki, typy kibiców, odliczanie
     * i grafiki promocyjne (bez slajdów karuzeli „Jak grać”).
     */
    public static function seed(): void
    {
        if (XQueueItem::query()->exists()) {
            return;
        }
        $summary = [
            ['summary', __('After the matchday')],
            ['summary', __('Fans vs reality')],
            ['summary', __('Against the tide')],
            ['summary', __('Wet rags')],
            ['summary', __('Badges of the matchday')],
            ['summary', __('Race for the awards')],
            ['summary', __('Friendly results')],
            ['summary', __('Out of the Legends League')],
            ['matchday-graphics', __('How the fans tip')],
            ['matchday-graphics', __('Countdown to the match')],
        ];
        foreach ($summary as [$source, $title]) {
            self::add(self::SUMMARY, $source, $title);
        }
        $promo = [
            __('One tip. Five matches.'),
            __('From the backyard to Ekstraklasa'),
            __('Where do the goals come from?'),
            __('Wet rags'),
            __('Live studio'),
            __('The season is on'),
            __('New: friendlies'),
            __('Your team is waiting for a tip'),
            __('Friendly pool'),
        ];
        foreach ($promo as $title) {
            self::add(self::PROMO, 'promo', $title);
        }
    }
}
