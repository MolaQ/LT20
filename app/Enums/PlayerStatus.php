<?php

namespace App\Enums;

/**
 * Status zawodnika z kadry Lecha (19.12.2026):
 *  - dostępny: do wyboru przy ustalaniu składu,
 *  - niedostępny: dalej zawodnik Lecha, ale chwilowo nie do wyboru (kontuzja, wypożyczenie), z powodem i datą powrotu,
 *  - odszedł: sprzedany, koniec kariery itd. Doświadczenie zebrane w klubach graczy trafia do Hall of Fame
 *    („Weterani”, Support\Departures), a po ewentualnym powrocie zawodnik zbiera je od zera.
 */
enum PlayerStatus: string
{
    case Available = 'available';
    case Unavailable = 'unavailable';
    case Departed = 'departed';

    public function label(): string
    {
        return match ($this) {
            self::Available => __('Available for the line-up'),
            self::Unavailable => __('Unavailable'),
            self::Departed => __('Left the club'),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Available => 'green',
            self::Unavailable => 'amber',
            self::Departed => 'zinc',
        };
    }

    /** Czy zawodnik jest w kadrze Lecha (dostępny albo chwilowo niedostępny)? */
    public function inClub(): bool
    {
        return $this !== self::Departed;
    }
}
