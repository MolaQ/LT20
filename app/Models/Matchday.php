<?php

namespace App\Models;

use App\Enums\MatchCompetition;
use App\Enums\MatchdayStatus;
use App\Support\Audit;
use App\Support\PageCache;
use App\Support\Questions;
use App\Support\ScoreLine;
use App\Support\Squad;
use App\Support\SystemFeed;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Kolejka sezonu z jednym rzeczywistym meczem Lecha.
 *
 * @property int $season_id
 * @property int|null $lech_match_id mecz z kalendarza Lecha (dane są kopiowane do kolejki)
 * @property int $number
 * @property string|null $opponent
 * @property bool $is_home
 * @property string|null $competition
 * @property Carbon|null $kickoff_at
 * @property MatchdayStatus $status
 * @property string|null $live_phase etap meczu na żywo (App\Support\LiveScore::PHASES), ustawia admin w protokole
 * @property bool $live_disabled kolejka bez relacji na żywo (admin nie wpisuje zdarzeń w trakcie meczu)
 * @property array<array-key, mixed>|null $live_phase_times chwile kliknięcia etapów w protokole (etap => znacznik czasu)
 * @property Carbon|null $push_open_at powiadomienie „typowanie otwarte” wysłane
 * @property Carbon|null $push_eve_at przypomnienie dzień przed meczem wysłane
 * @property Carbon|null $push_reminder_at przypomnienie przed końcem typowania wysłane
 * @property Carbon|null $push_results_at powiadomienie z wynikiem i punktami wysłane
 * @property Carbon|null $recap_email_at mail z podsumowaniem kolejki wysłany
 * @property int|null $recap_sent do ilu graczy poszedł mail z podsumowaniem
 * @property-read string $fixture "Lech Poznań – rywal" albo "rywal – Lech Poznań" (akcesor fixture)
 */
class Matchday extends Model
{
    /** Liczba kolejek w sezonie (regulamin: 9). */
    public const PER_SEASON = 9;

    protected $fillable = [
        'season_id',
        'lech_match_id',
        'number',
        'opponent',
        'is_home',
        'competition',
        'kickoff_at',
        'status',
        'is_draft',
        'lech_goals',
        'opponent_goals',
        'live_phase',
        'live_phase_times',
        'live_disabled',
    ];

    protected $attributes = [
        'status' => 'planned',
        'is_draft' => false,
        'is_home' => true,
    ];

    /**
     * Zmiana daty meczu (18.12.2026): zawodnik, który w nowej chwili gwizdka nie ma choćby jednej kreski baterii,
     * wypada ze składów zaplanowanych kolejek (Squad::dropResting), także ze składów automatów.
     */
    protected static function booted(): void
    {
        static::saved(function (Matchday $matchday) {
            if ($matchday->wasChanged('kickoff_at') && $matchday->status === MatchdayStatus::Planned) {
                Squad::dropResting();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'is_home' => 'boolean',
            'kickoff_at' => 'datetime',
            'live_phase_times' => 'array',
            'push_open_at' => 'datetime',
            'push_eve_at' => 'datetime',
            'push_reminder_at' => 'datetime',
            'push_results_at' => 'datetime',
            'recap_email_at' => 'datetime',
            'recap_sent' => 'integer',
            'status' => MatchdayStatus::class,
            'is_draft' => 'boolean',
            'live_disabled' => 'boolean',
            'lech_goals' => 'integer',
            'opponent_goals' => 'integer',
        ];
    }

    /** @return BelongsTo<LechMatch, $this> */
    public function lechMatch(): BelongsTo
    {
        return $this->belongsTo(LechMatch::class);
    }

    /**
     * Przypisuje mecz z kalendarza: kolejka dostaje kopię danych i status „zaplanowana”.
     * Typy graczy zostają (np. po przełożeniu meczu i wyborze nowego), gracze mogą je zmienić do nowego gwizdka.
     * Przełożona jest tylko kolejka z meczem oznaczonym jako przełożony. Mecz bez terminu (np. „mecz bez nazwy”
     * utworzony z sezonem) zostawia kolejkę zaplanowaną, a typowanie i tak otwiera się dopiero z terminem.
     * Poprzedni „mecz bez nazwy” tej kolejki, który nie jest już nigdzie przypisany, jest usuwany z kalendarza.
     */
    public function assignMatch(LechMatch $match): void
    {
        $previous = $this->lech_match_id;
        $wasFilled = $this->isFilled();

        $this->fill([
            'lech_match_id' => $match->id,
            'opponent' => $match->opponent,
            'is_home' => $match->is_home,
            'competition' => $match->competition,
            'kickoff_at' => $match->kickoff_at,
            'status' => $match->postponed ? MatchdayStatus::Postponed : MatchdayStatus::Planned,
        ]);

        // Nowy mecz w pustej kolejce: szkic, dopóki admin nie ułoży pytań i nie opublikuje kolejki.
        // Zmiana meczu w już uzupełnionej kolejce (np. nowa godzina) nie cofa publikacji.
        if (! $wasFilled && $this->isFilled() && ! $this->hasTips()) {
            $this->is_draft = true;
        }

        $this->save();

        if ($previous !== null && $previous !== $match->id) {
            LechMatch::placeholders()->whereKey($previous)->whereDoesntHave('matchday')->delete();
        }
    }

    /**
     * Czy termin mieści się między sąsiednimi zaplanowanymi kolejkami (kolejka 3 nie może być przed kolejką 2)?
     * Zwraca opis błędu albo null, gdy termin jest dobry.
     */
    public function kickoffOrderError(\DateTimeInterface $kickoff): ?string
    {
        $neighbours = self::where('season_id', $this->season_id)->where('status', MatchdayStatus::Planned->value)->whereNotNull('kickoff_at');

        $previous = (clone $neighbours)->where('number', '<', $this->number)->orderByDesc('number')->first();
        $next = (clone $neighbours)->where('number', '>', $this->number)->orderBy('number')->first();

        if ($previous && $previous->kickoff_at && $kickoff <= $previous->kickoff_at) {
            return __('The kickoff must be later than matchday :n (:date).', ['n' => $previous->number, 'date' => $previous->kickoff_at->format('d.m.Y H:i')]);
        }

        if ($next && $next->kickoff_at && $kickoff >= $next->kickoff_at) {
            return __('The kickoff must be earlier than matchday :n (:date).', ['n' => $next->number, 'date' => $next->kickoff_at->format('d.m.Y H:i')]);
        }

        return null;
    }

    /**
     * Wstawia pustą kolejkę przed tę kolejkę, np. sparing Lecha dopisany przed otwartymi już meczami Ligi Europy.
     * Ta kolejka i kolejne przesuwają się o jeden numer dalej, a ich typy, pytania, składy, sparingi graczy
     * i publikacja jadą razem z meczem (są przypięte do matchday_id). Terminarze rozgrywek (rundy) zostają przy numerach.
     *
     * Miejsce: najbliższa pusta kolejka za tą (bez rywala, terminu i typów) dostaje numer tej kolejki.
     * Gdy pustej nie ma, ostatnia kolejka sezonu wypada z sezonu (insertDrops): jej mecz wraca do kalendarza Lecha
     * bez przydziału (np. na 1. kolejkę następnego sezonu), a typy, składy i odpowiedzi graczy do niej przepadają.
     * Numer tej kolejki dostaje wtedy nowa pusta kolejka z „meczem bez nazwy” i wylosowanymi pytaniami.
     *
     * @return array{slot: self, dropped: ?string, lost_tips: int} pusta kolejka do uzupełnienia i mecz, który wypadł z sezonu
     *
     * @throws \DomainException gdy po drodze jest kolejka rozegrana
     */
    public function insertBefore(): array
    {
        $number = $this->number;

        $result = DB::transaction(function () use ($number): array {
            $later = self::where('season_id', $this->season_id)->where('number', '>=', $number)->orderBy('number')->lockForUpdate()->get();

            if ($later->contains(fn (self $m) => $m->status === MatchdayStatus::Played)) {
                throw new \DomainException(__('A played matchday cannot be moved.'));
            }

            $free = $later->first(fn (self $m) => $m->number > $number && $m->isEmptySlot());
            $dropped = null;
            $lostTips = 0;

            if ($free === null) {
                // Brak pustej kolejki: ostatnia wypada z sezonu (usunięcie kolejki kasuje jej typy, składy i odpowiedzi).
                $last = $later->last() ?? $this;
                $dropped = $last->isFilled() || filled($last->opponent) ? $last->fixture : null;
                $lostTips = Tip::where('matchday_id', $last->id)->count();
                $lastNumber = $last->number;
                $last->delete();
                $moving = $later->filter(fn (self $m) => $m->number < $lastNumber);
            } else {
                $moving = $later->filter(fn (self $m) => $m->number < $free->number);
            }

            // Unikalny klucz (season_id, number): najpierw numery tymczasowe, potem docelowe.
            foreach ($moving as $m) {
                self::whereKey($m->id)->update(['number' => $m->number + 100]);
            }

            if ($free !== null) {
                self::whereKey($free->id)->update(['number' => $number]);
            } else {
                $free = self::create(['season_id' => $this->season_id, 'number' => $number]);
            }

            foreach ($moving as $m) {
                self::whereKey($m->id)->update(['number' => $m->number + 1]);
            }

            return ['slot' => $free, 'dropped' => $dropped, 'lost_tips' => $lostTips, 'moved' => $moving->count()];
        });

        $slot = self::findOrFail($result['slot']->id);

        if ($slot->lech_match_id === null) {
            // Nowa kolejka w miejsce tej, która wypadła: „mecz bez nazwy” i pytania jak przy tworzeniu sezonu.
            Season::findOrFail($slot->season_id)->createPlaceholderMatches();

            foreach (Questions::sets() as $set) {
                Questions::autoFill($slot, $set);
            }

            $slot->refresh();
        }

        PageCache::flush();
        Audit::log(
            'matchday.inserted',
            null,
            $result['dropped'] !== null ? ['dropped' => $result['dropped'], 'lost_tips' => $result['lost_tips']] : [],
            ['number' => $number, 'moved' => $result['moved']],
            Season::find($this->season_id)?->title,
        );

        return ['slot' => $slot, 'dropped' => $result['dropped'], 'lost_tips' => $result['lost_tips']];
    }

    /**
     * Która kolejka wypadnie z sezonu przy „Wstaw mecz przed” tej kolejki (null, gdy za nią jest pusta kolejka).
     */
    public function insertDrops(): ?self
    {
        $later = self::where('season_id', $this->season_id)->where('number', '>', $this->number)->orderBy('number')->get();

        return $later->contains(fn (self $m) => $m->isEmptySlot()) ? null : ($later->last() ?? $this);
    }

    /** Pusta kolejka: bez rywala i terminu (co najwyżej „mecz bez nazwy”), nierozegrana i bez typów. */
    public function isEmptySlot(): bool
    {
        return blank($this->opponent)
            && $this->kickoff_at === null
            && $this->status !== MatchdayStatus::Played
            && ! $this->hasTips();
    }

    public function season(): BelongsTo
    {
        return $this->belongsTo(Season::class);
    }

    /** Kolejka jest uzupełniona, gdy ma rywala i termin. */
    public function isFilled(): bool
    {
        return filled($this->opponent) && $this->kickoff_at !== null;
    }

    /**
     * Czy użytkownicy mogą jeszcze typować?
     * Typowanie jest otwarte do godziny pierwszego gwizdka (regulamin, punkt 3).
     * Wykorzystamy to w etapie 10 (formularz typowania).
     */
    public function isOpenForTips(): bool
    {
        return ! $this->is_draft && $this->isUpcoming();
    }

    /** Zaplanowana i przed pierwszym gwizdkiem, także jako szkic (panel admina: pytania, grafiki, kreator). */
    public function isUpcoming(): bool
    {
        return $this->status === MatchdayStatus::Planned
            && $this->kickoff_at !== null
            && now()->lt($this->kickoff_at);
    }

    /** Kolejka gotowa dla graczy: uzupełniona (rywal i termin) i opublikowana. */
    public function isReady(): bool
    {
        return $this->isFilled() && ! $this->is_draft;
    }

    /**
     * Publikacja szkicu: kolejka trafia do graczy i otwiera się typowanie (do pierwszego gwizdka).
     * Wpis w informacjach systemowych „Dodano mecz” pojawia się dopiero teraz, nie przy szkicu.
     */
    public function publish(): void
    {
        if (! $this->is_draft) {
            return;
        }

        $this->update(['is_draft' => false]);
        Audit::log('matchday.published', null, [], ['number' => $this->number], $this->fixture);

        if ($this->isFilled()) {
            SystemFeed::record(
                'matches',
                'Match added: :fixture (matchday :number, :date)',
                ['fixture' => $this->fixture, 'number' => $this->number, 'date' => $this->kickoff_at?->format('d.m.Y H:i')],
                'results',
                ['round' => $this->number],
            );
        }
    }

    /** Czy ktoś już typował tę kolejkę (wtedy nie robimy z niej szkicu). */
    private function hasTips(): bool
    {
        return $this->exists && Tip::where('matchday_id', $this->id)->exists();
    }

    /**
     * Nazwa rozgrywek meczu do wyświetlenia: etykieta enuma MatchCompetition (np. „Liga Mistrzów”),
     * a dla starszych wpisów z dowolnym tekstem ten tekst bez zmian. Pusta wartość -> null.
     */
    public function competitionLabel(): ?string
    {
        if (blank($this->competition)) {
            return null;
        }

        return MatchCompetition::tryFrom($this->competition)?->label() ?? $this->competition;
    }

    /** Wynik kolejki "2:1" w kolejności gospodarz:gość (null przed wpisaniem wyniku). */
    public function scoreLine(): ?string
    {
        return $this->lech_goals === null ? null : ScoreLine::format($this->is_home, $this->lech_goals, $this->opponent_goals);
    }

    /** Dowolny wynik (typ, gole) podany z perspektywy Lecha, pokazany jako gospodarz:gość tej kolejki. */
    public function orderScore(int|string|null $lech, int|string|null $opponent, string $separator = ':'): string
    {
        return ScoreLine::format((bool) $this->is_home, $lech, $opponent, $separator);
    }

    /**
     * Krótki opis meczu z wynikiem (albo innym wynikiem podanym z perspektywy Lecha, np. typem):
     * "Lech 2:1 Legia" u siebie, "Legia 1:2 Lech" na wyjeździe.
     */
    public function resultLine(int|string|null $lech = null, int|string|null $opponent = null, string $club = 'Lech'): string
    {
        $lech ??= $this->lech_goals;
        $opponent ??= $this->opponent_goals;

        return $this->is_home
            ? $club.' '.$lech.':'.$opponent.' '.$this->opponent
            : $this->opponent.' '.$opponent.':'.$lech.' '.$club;
    }

    /** $matchday->fixture -> "Lech Poznań – Legia" albo "Legia – Lech Poznań". */
    protected function fixture(): Attribute
    {
        return Attribute::get(function () {
            if (! filled($this->opponent)) {
                return '—';
            }

            return $this->is_home
                ? config('club.name').' – '.$this->opponent
                : $this->opponent.' – '.config('club.name');
        });
    }
}
