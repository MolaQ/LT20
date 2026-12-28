<?php

namespace App\Models;

use App\Enums\MatchCompetition;
use App\Enums\MatchdayStatus;
use App\Enums\SeasonStatus;
use App\Support\Audit;
use App\Support\Friendlies;
use App\Support\Pennant;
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
        $this->adoptParkedMatchdays();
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
     * Mecze odłożone z poprzedniego sezonu (season_id = null, Season::placeMatch) zostają pierwszymi kolejkami tego sezonu,
     * według daty, razem z typami, składami i odpowiedziami. Działa tylko w sezonie bez kolejek.
     *
     * @return int ile kolejek przejęto
     */
    public function adoptParkedMatchdays(): int
    {
        if ($this->matchdays()->exists()) {
            return 0;
        }

        $parked = Matchday::whereNull('season_id')->orderByRaw('kickoff_at is null')->orderBy('kickoff_at')->orderBy('id')
            ->limit(Matchday::PER_SEASON)->get();

        foreach ($parked->values() as $i => $matchday) {
            Matchday::whereKey($matchday->id)->update(['season_id' => $this->id, 'number' => $i + 1]);
        }

        if ($parked->isNotEmpty()) {
            Audit::log('matchday.adopted', null, [], ['matchdays' => $parked->count()], $this->title);
        }

        return $parked->count();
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
     * Zmiana w kolejce (23.12.2026): kolejka, która dostała nowy numer, zapamiętuje mecz, który wcześniej miał ten numer
     * (pole replaced, grafika „Zmiana w kolejce”). $before nadpisuje poprzedni mecz numeru (null: kolejka była pusta),
     * gdy przed układaniem numer zajmowała chwilowo nowa kolejka (Season::placeMatch).
     *
     * @param  array<int, array<string, mixed>|null>  $before  numer kolejki => poprzedni mecz (Matchday::snapshot) albo null
     * @return array<int, array{0: int, 1: int}> id kolejki => [stary numer, nowy numer]
     */
    public function reorderMatchdays(array $before = []): array
    {
        $moved = DB::transaction(function () use ($before): array {
            $rows = Matchday::where('season_id', $this->id)->where('status', '!=', MatchdayStatus::Played->value)
                ->orderBy('number')->lockForUpdate()->get();
            $occupants = $rows->mapWithKeys(fn (Matchday $m) => [$m->number => $m->isEmptySlot() ? null : $m->snapshot()])->all();
            $occupants = array_replace($occupants, $before);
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
                $previous = $occupants[$new] ?? null;
                $update = ['number' => $new];
                if ($previous !== null && $previous['id'] !== $id) {
                    $update['replaced'] = json_encode($previous, JSON_UNESCAPED_UNICODE);
                }
                Matchday::whereKey($id)->update($update);
            }

            return $moved;
        });

        if ($moved !== []) {
            // Nowe numery kolejek (28.12.2026): mecz o Niebieski proporzec najbliższej kolejki losuje się od razu od nowa,
            // bez czekania, aż wygaśnie zapamiętany stan (numery zmieniamy zapytaniem, bez zdarzeń modelu).
            Pennant::forget();
            // Sparingi przesuniętych kolejek (28.12.2026): typ rozgrywek sparingu musi być wolny także pod nowym numerem.
            foreach (Matchday::whereKey(array_keys($moved))->get() as $matchday) {
                Friendlies::revalidate($matchday);
            }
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
     *  - inaczej z sezonu wypada mecz ostatni według daty. Czeka razem z typami, składami i odpowiedziami
     *    jako 1. kolejka następnego sezonu (season_id = null, Season::adoptParkedMatchdays).
     *
     * @return array{matchday: ?Matchday, dropped: ?string}
     */
    public function placeMatch(LechMatch $match): array
    {
        $rows = Matchday::where('season_id', $this->id)->where('status', '!=', MatchdayStatus::Played->value)->orderBy('number')->get();
        $free = $rows->first(fn (Matchday $m) => $m->isEmptySlot());
        $dropped = null;
        // Poprzedni mecz numeru, który zajmie nowa kolejka (null: pusta kolejka), do grafiki „Zmiana w kolejce”.
        $before = $free !== null ? [$free->number => null] : [];

        if ($free === null) {
            $last = $rows->last();

            if ($last === null || $match->kickoff_at === null || ($last->kickoff_at !== null && $match->kickoff_at->gte($last->kickoff_at))) {
                return ['matchday' => null, 'dropped' => null];
            }

            $before = [$last->number => $last->snapshot()];
            $dropped = $last->fixture;
            $free = $this->parkMatchday($last);
        }

        $free->replaced = reset($before) ?: null;
        $free->assignMatch($match);
        $this->reorderMatchdays($before);

        return ['matchday' => $free->fresh(), 'dropped' => $dropped];
    }

    /**
     * Inny mecz z kalendarza w miejsce meczu uzupełnionej kolejki (28.12.2026). Typy, składy, pytania i odpowiedzi
     * należą do meczu, nie do numeru kolejki: dotychczasowa kolejka wychodzi z sezonu razem z nimi i czeka
     * jako kolejka następnego sezonu (jak przy Season::placeMatch), a wybrany mecz dostaje nową kolejkę
     * z nowym zestawem pytań (szkic do publikacji). Potem kolejki układają się według dat.
     */
    public function replaceMatch(Matchday $matchday, LechMatch $match): Matchday
    {
        $before = [$matchday->number => $matchday->snapshot()];
        $fresh = $this->parkMatchday($matchday);
        $fresh->replaced = reset($before);
        $fresh->assignMatch($match);
        $this->reorderMatchdays($before);

        return $fresh->fresh();
    }

    /**
     * Odłożenie: kolejka wychodzi z sezonu razem z typami, składami, pytaniami i odpowiedziami i czeka na następny sezon
     * (season_id = null, Season::adoptParkedMatchdays). Jej numer dostaje nowa, pusta kolejka; pytania dobiera Matchday::assignMatch, gdy trafi do niej mecz (Questions::suggestFill).
     */
    private function parkMatchday(Matchday $matchday): Matchday
    {
        $fixture = $matchday->fixture;
        // Sparingi odkładanej kolejki są odwoływane (MolaQ, 28.12.2026): nowy sezon ma inne rozgrywki i wolne miejsca.
        Friendlies::releaseParked($matchday, $this->id, (int) $matchday->number);

        $free = DB::transaction(function () use ($matchday): Matchday {
            $number = $matchday->number;
            Matchday::whereKey($matchday->id)->update(['season_id' => null]);

            return Matchday::create(['season_id' => $this->id, 'number' => $number]);
        });

        Audit::log('matchday.parked', null, ['fixture' => $fixture], [], $this->title);

        return $free;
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
