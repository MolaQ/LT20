<?php

namespace App\Models;

use App\Enums\MatchCompetition;
use App\Enums\MatchdayStatus;
use App\Enums\SeasonStatus;
use App\Support\Audit;
use App\Support\PageCache;
use App\Support\Questions;
use App\Support\Roman;
use App\Support\ScheduleChange;
use App\Support\Squad;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Sezon rozgrywek. Do sezonu należą kolejki (mecze Lecha), a w kolejnych
 * etapach liga, puchar i pozostałe rozgrywki.
 *
 * @property int $number
 * @property string|null $slogan
 * @property string|null $sponsor_name
 * @property string|null $sponsor_label
 * @property string|null $sponsor_logo_path
 * @property string|null $sponsor_banner_path
 * @property string|null $sponsor_url
 * @property SeasonStatus $status
 * @property int $rotated_bots ile najsłabszych botów z każdej ligi ostatniego poziomu rotuje z kolejką oczekujących (0 = bez rotacji)
 * @property Carbon|null $invite_mail_at kiedy wysłano mail „nowy sezon startuje” (App\Support\SeasonLaunch)
 * @property-read string $title nazwa sezonu, np. „IV sezon” (akcesor title())
 * @property-read string $roman_number
 */
class Season extends Model
{
    protected $fillable = [
        'number',
        'slogan',
        'sponsor_name',
        'sponsor_label',
        'sponsor_logo_path',
        'sponsor_banner_path',
        'sponsor_url',
        'status',
        'rotated_bots',
    ];

    /** Nowy sezon domyślnie jest szkicem (także zanim zapisze się do bazy). */
    protected $attributes = [
        'status' => 'draft',
        'rotated_bots' => 3,
    ];

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'status' => SeasonStatus::class,
            'rotated_bots' => 'integer',
            'invite_mail_at' => 'datetime',
        ];
    }

    /* ------------------------------------------------------------------
     | Relacje
     * ----------------------------------------------------------------*/

    /** $season->matchdays  ->  kolejki 1-9 posortowane po numerze. */
    public function matchdays(): HasMany
    {
        return $this->hasMany(Matchday::class)->orderBy('number');
    }

    /** $season->teams  ->  lista przedsezonowa posortowana po pozycji. */
    public function teams(): HasMany
    {
        return $this->hasMany(SeasonTeam::class)->orderBy('position');
    }

    /** $season->competitions  ->  rozgrywki sezonu (po zatwierdzeniu: 10 lig). */
    public function competitions(): HasMany
    {
        return $this->hasMany(Competition::class)->orderBy('tier')->orderBy('division')->orderBy('id');
    }

    /**
     * Tworzy brakujące puste kolejki 1-9 (istniejących nie rusza).
     * Wywoływane przy tworzeniu sezonu; admin uzupełnia rywala i termin w "Kolejkach".
     *
     * @return int ile kolejek utworzono
     */
    public function createMissingMatchdays(): int
    {
        $existing = $this->matchdays()->pluck('number')->all();
        $created = 0;

        for ($n = 1; $n <= Matchday::PER_SEASON; $n++) {
            if (! in_array($n, $existing, true)) {
                $this->matchdays()->create(['number' => $n]);
                $created++;
            }
        }

        return $created;
    }

    /**
     * Każda nierozegrana kolejka bez meczu dostaje „mecz bez nazwy” w kalendarzu Lecha (bez rywala i terminu).
     * Admin uzupełnia go później w „Kolejkach” albo w kalendarzu, a zmiana od razu trafia do kolejki.
     *
     * @return int ile meczów utworzono
     */
    public function createPlaceholderMatches(): int
    {
        $created = 0;

        foreach (Matchday::where('season_id', $this->id)->whereNull('lech_match_id')->where('status', '!=', MatchdayStatus::Played->value)->get() as $matchday) {
            $matchday->assignMatch(LechMatch::create([
                'opponent' => '',
                'is_home' => true,
                'competition' => MatchCompetition::DEFAULT->value,
                'kickoff_at' => null,
                'postponed' => false,
            ]));
            $created++;
        }

        return $created;
    }

    /* ------------------------------------------------------------------
     | Kolejka meczów (19.12.2026)
     * ----------------------------------------------------------------*/

    /**
     * Nierozegrane kolejki układają się według daty meczu: najpierw mecze z terminem (od najwcześniejszego),
     * potem bez terminu, na końcu puste kolejki. Przesuwamy całe kolejki, więc typy, składy, odpowiedzi,
     * pytania i publikacja zostają przy swoim meczu. Terminarze rozgrywek (rundy) zostają przy numerach.
     * Po zmianie: sprawdzenie kondycji (zawodnicy bez kreski w chwili gwizdka wypadają ze składów) i powiadomienie graczy.
     *
     * @return array<int, array{0: int, 1: int}> id kolejki => [stary numer, nowy numer]
     */
    public function reorderMatchdays(): array
    {
        $moved = DB::transaction(function (): array {
            $rows = Matchday::where('season_id', $this->id)->where('status', '!=', MatchdayStatus::Played->value)
                ->orderBy('number')->lockForUpdate()->get();
            $slots = $rows->pluck('number')->map(fn ($n) => (int) $n)->values()->all();
            $key = fn (Matchday $m) => [$m->isEmptySlot() ? 1 : 0, $m->kickoff_at?->getTimestamp() ?? PHP_INT_MAX, $m->number];
            $sorted = $rows->sort(fn (Matchday $a, Matchday $b) => $key($a) <=> $key($b))->values();

            $moved = [];
            foreach ($sorted as $i => $matchday) {
                if ($matchday->number !== $slots[$i]) {
                    $moved[$matchday->id] = [$matchday->number, $slots[$i]];
                }
            }

            // Unikalny klucz (season_id, number): najpierw numery tymczasowe, potem docelowe.
            foreach ($moved as $id => [$old]) {
                Matchday::whereKey($id)->update(['number' => $old + 100]);
            }
            foreach ($moved as $id => [, $new]) {
                Matchday::whereKey($id)->update(['number' => $new]);
            }

            return $moved;
        });

        if ($moved !== []) {
            PageCache::flush();
            Squad::dropResting();
            Audit::log('matchday.reordered', null, [], ['moved' => array_values(array_map(fn ($pair) => $pair[0].' → '.$pair[1], $moved))], $this->title);

            foreach (Matchday::whereKey(array_keys($moved))->get() as $matchday) {
                ScheduleChange::touched($matchday);
            }
        }

        return $moved;
    }

    /**
     * Dodaje mecz z kalendarza do kolejki meczów sezonu we właściwe miejsce według daty (np. sparing ogłoszony później).
     * Trafia do pustej kolejki, a potem kolejki układają się według dat. Gdy pustej kolejki nie ma:
     *  - mecz późniejszy niż wszystkie w sezonie to „10. mecz”: zostaje w kalendarzu jako 1. kolejka następnego sezonu,
     *  - inaczej z sezonu wypada mecz ostatni według daty. Wraca do kalendarza bez przydziału, a typy, składy
     *    i odpowiedzi do niego przepadają (okno potwierdzenia w panelu mówi o tym wcześniej).
     *
     * @return array{matchday: ?Matchday, dropped: ?string, lost_tips: int}
     */
    public function placeMatch(LechMatch $match): array
    {
        $rows = Matchday::where('season_id', $this->id)->where('status', '!=', MatchdayStatus::Played->value)->orderBy('number')->get();
        $free = $rows->first(fn (Matchday $m) => $m->isEmptySlot());
        $dropped = null;
        $lostTips = 0;

        if ($free === null) {
            $last = $rows->last();

            if ($last === null || $match->kickoff_at === null || ($last->kickoff_at !== null && $match->kickoff_at->gte($last->kickoff_at))) {
                return ['matchday' => null, 'dropped' => null, 'lost_tips' => 0];
            }

            $free = DB::transaction(function () use ($last, &$dropped, &$lostTips): Matchday {
                $dropped = $last->fixture;
                $lostTips = Tip::where('matchday_id', $last->id)->count();
                $number = $last->number;
                // Usunięcie kolejki kasuje jej typy, składy i odpowiedzi; mecz zostaje w kalendarzu bez przydziału.
                $last->delete();

                return Matchday::create(['season_id' => $this->id, 'number' => $number]);
            });

            foreach (Questions::sets() as $set) {
                Questions::autoFill($free, $set);
            }

            Audit::log('matchday.dropped', null, ['fixture' => $dropped, 'tips' => $lostTips], [], $this->title);
        }

        $free->assignMatch($match);
        $this->reorderMatchdays();

        return ['matchday' => $free->fresh(), 'dropped' => $dropped, 'lost_tips' => $lostTips];
    }

    /**
     * Który mecz wypadnie z sezonu, gdy dodamy mecz z tym terminem (null: jest pusta kolejka albo mecz będzie 10.).
     */
    public function placeDrops(?\DateTimeInterface $kickoff): ?Matchday
    {
        $rows = Matchday::where('season_id', $this->id)->where('status', '!=', MatchdayStatus::Played->value)->orderBy('number')->get();

        if ($kickoff === null || $rows->contains(fn (Matchday $m) => $m->isEmptySlot())) {
            return null;
        }

        $last = $rows->last();

        return $last !== null && $last->kickoff_at !== null && $kickoff < $last->kickoff_at ? $last : null;
    }

    /* ------------------------------------------------------------------
     | Atrybuty wyliczane
     * ----------------------------------------------------------------*/

    /** $season->roman_number  ->  "IV" */
    protected function romanNumber(): Attribute
    {
        return Attribute::get(fn () => Roman::toRoman((int) $this->number));
    }

    /** $season->title  ->  "IV sezon" (tekst z pliku tłumaczeń) */
    protected function title(): Attribute
    {
        return Attribute::get(fn () => __(':roman season', ['roman' => $this->roman_number]));
    }

    /**
     * $season->sponsor_logo_url  ->  adres obrazka albo null.
     * Wymaga: php artisan storage:link oraz poprawnego APP_URL w .env.
     */
    protected function sponsorLogoUrl(): Attribute
    {
        return Attribute::get(fn () => $this->sponsor_logo_path
            ? asset('storage/'.$this->sponsor_logo_path)
            : null);
    }

    /**
     * $season->sponsor_banner_url  ->  adres szerokiego baneru sponsora (tło paska sezonu) albo null.
     *
     * @return Attribute<string|null, never>
     */
    protected function sponsorBannerUrl(): Attribute
    {
        return Attribute::get(fn () => $this->sponsor_banner_path
            ? asset('storage/'.$this->sponsor_banner_path)
            : null);
    }

    /* ------------------------------------------------------------------
     | Zapytania pomocnicze
     * ----------------------------------------------------------------*/

    /** Season::active()->get() */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', SeasonStatus::Active->value);
    }

    /** Bieżący (aktywny) sezon albo null. Użyjemy go na stronie głównej. */
    public static function current(): ?self
    {
        return static::active()->latest('number')->first();
    }
}
