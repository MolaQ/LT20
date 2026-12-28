<?php

namespace App\Models;

use App\Enums\MatchCompetition;
use App\Enums\MatchdayStatus;
use App\Support\Audit;
use App\Support\Pennant;
use App\Support\Questions;
use App\Support\ScheduleChange;
use App\Support\ScoreLine;
use App\Support\Squad;
use App\Support\SystemFeed;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Kolejka sezonu z jednym rzeczywistym meczem Lecha.
 *
 * @property int $season_id null: mecz odłożony z typami na następny sezon (Season::placeMatch, adoptParkedMatchdays)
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
 * @property array<string, mixed>|null $post_steps kroki po rozliczeniu (App\Support\RecalcSteps)
 * @property int|null $recap_sent do ilu graczy poszedł mail z podsumowaniem
 * @property array{id: int, opponent: string, is_home: bool, competition: ?string, kickoff_at: ?string, at: string}|null $replaced mecz, który był w tej kolejce przed obecnym (grafika „Zmiana w kolejce”)
 * @property array<string, string>|null $whatsapp wpisy na kanał WhatsApp: rodzaj => kiedy udostępniony albo pominięty, notify_rodzaj => push do admina (App\Support\WhatsAppQueue)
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
        // Zmiana w kalendarzu gry (27.12.2026): mecz o Niebieski proporzec najbliższej kolejki losuje się od nowa
        // przy najbliższym odczycie (App\Support\Pennant sprawdza klucz losowania, tu tylko czyścimy zapamiętany stan).
        static::saved(function (Matchday $matchday) {
            if ($matchday->wasRecentlyCreated || $matchday->wasChanged(['lech_match_id', 'number', 'season_id', 'is_draft', 'status'])) {
                Pennant::forget();
            }
        });
        static::deleted(fn () => Pennant::forget());

        static::saved(function (Matchday $matchday) {
            if ($matchday->wasChanged('kickoff_at') && $matchday->status === MatchdayStatus::Planned) {
                Squad::dropResting();

                // Nowa data lub godzina opublikowanego meczu: gracze dostają push i mail (App\Support\ScheduleChange).
                if ($matchday->getOriginal('kickoff_at') !== null) {
                    ScheduleChange::touched($matchday);
                }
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
            'post_steps' => 'array',
            'replaced' => 'array',
            'whatsapp' => 'array',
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
        // Inny mecz w uzupełnionej kolejce (23.12.2026): zapamiętujemy poprzedni do grafiki „Zmiana w kolejce”.
        $before = $wasFilled && $previous !== $match->id && mb_strtolower(trim((string) $this->opponent)) !== mb_strtolower(trim((string) $match->opponent))
            ? $this->snapshot() : null;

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

        if ($before !== null) {
            $this->replaced = $before;
        }

        $this->save();

        // Nowy mecz w kolejce (28.12.2026): pytania najczęściej używane w meczach tego typu, tylko w pustych zestawach.
        if (! $wasFilled && $this->isFilled() && Questions::autoEnabled()) {
            Questions::suggestFill($this);
        }

        if ($previous !== null && $previous !== $match->id) {
            LechMatch::placeholders()->whereKey($previous)->whereDoesntHave('matchday')->delete();
        }
    }

    /**
     * Mecz tej kolejki do zapamiętania jako poprzedni (pole replaced, grafika „Zmiana w kolejce”, 23.12.2026):
     * rywal, u siebie, rozgrywki, termin, id kolejki (żeby znaleźć, dokąd mecz przeszedł) i chwila zmiany.
     *
     * @return array{id: int, opponent: string, is_home: bool, competition: ?string, kickoff_at: ?string, at: string}
     */
    public function snapshot(): array
    {
        return [
            'id' => (int) $this->id,
            'opponent' => (string) $this->opponent,
            'is_home' => (bool) $this->is_home,
            'competition' => $this->competition,
            'kickoff_at' => $this->kickoff_at?->toIso8601String(),
            'at' => now()->toIso8601String(),
        ];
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
