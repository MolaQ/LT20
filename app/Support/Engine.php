<?php

namespace App\Support;

/**
 * Silnik gry (10.12.2026, projekt „Typer dla każdego klubu”): dane twórcy i nazwa silnika do stałej karty twórcy
 * w stopce (components/public/footer). Celowo w kodzie, a nie w ustawieniach ani .env: klub nie może ich zmienić
 * ani usunąć z panelu. Pilnuje tego test EngineFooterTest.
 */
final class Engine
{
    /** Imię i nazwisko twórcy gry. */
    public const AUTHOR = 'Marcin Molak';

    /** Inicjały na karcie twórcy (zamiast zdjęcia). */
    public const AUTHOR_INITIALS = 'MM';

    /** Zdjęcie twórcy (public/, kwadratowe); brak pliku = inicjały. */
    public const AUTHOR_PHOTO = 'images/engine/author.jpg';

    /** Profil twórcy na LinkedIn; pusty = karta bez przycisku LinkedIn. */
    public const AUTHOR_LINKEDIN = 'https://www.linkedin.com/in/marcin-molak/';

    /** Nazwa silnika do linijki „Napędzane przez …”; pusta = linijka ukryta (nazwa jeszcze niewybrana). */
    public const NAME = 'FanTyper';

    /**
     * Wersja silnika obok nazwy (2.2, 13.12.2026: sparingi bez pytań, jeden sparing na wolny typ rozgrywek;
     * 2.3, 13.12.2026: sparingi bez akceptacji, losowanie rywala, pewne miejsca w puli). Trzecia cyfra rośnie przy każdej
     * zmianie (13.12.2026), żeby po aktualizacji było widać w stopce, że nowa paczka się wgrała; zapis dwucyfrowy
     * (2.3.06, 14.12.2026), więc wersje układają się po kolei także jako tekst. Kluczowa zmiana podnosi drugą cyfrę
     * i zeruje trzecią (np. 2.4.00).
     * 2.3.1: automaty w puli sparingów, nowy panel sparingów, pasek meczów.
     * 2.4.00 (14.12.2026): oznaczanie graczy w postach na X (konta weryfikowane w panelu, zgoda w profilu).
     */
    public const VERSION = '2.4.137';

    /** Strona silnika z ofertą dla klubów; pusta = nazwa bez linku. */
    public const URL = '';
}
