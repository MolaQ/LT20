# Typer dla nowego klubu

Każdy klub ma **osobną instalację**: własną domenę, bazę danych i pliki. Kod jest jeden (to repozytorium),
więc poprawki i nowe funkcje trafiają do wszystkich klubów tą samą paczką aktualizacji.

## Co jest potrzebne
- Hosting z PHP **8.3+** (rozszerzenia `pdo_mysql`, `mbstring`, `intl`, `gmp` lub `bcmath`), baza MySQL, SSL i skrzynka pocztowa.
- Domena klubu, np. `typer-klubu.pl`.
- Logo gry (kwadrat, najlepiej PNG z przezroczystym tłem), ikona aplikacji 512×512 i obrazek do udostępniania 1200×630.
  Można je dodać później w panelu.

## Instalacja krok po kroku
1. Przygotuj paczkę i wgraj ją na serwer tak jak przy lechtyper.pl: `narzedzia/README.md`, sekcja „Pierwsze wgranie”, kroki 1–3.
2. Skopiuj `narzedzia/env-serwer.txt` jako `.env`, uzupełnij linie `UZUPELNIJ` i ustaw:
   ```
   APP_NAME="#KlubTYPER"
   CLUB_NEW_INSTALL=true
   ```
   Z `CLUB_NEW_INSTALL=true` dane startowe to tylko role, boty i ikony trofeów: bez konta admina z hasłem `password`,
   bez kadry Lecha i bez przykładowych newsów.
3. Dodaj cron z `narzedzia/README.md` (krok 5) i poczekaj, aż w `storage/logs/instalacja.log` pojawi się `=== GOTOWE ===`.
4. Wejdź na **`https://DOMENA/instalacja`**. Kreator ma trzy kroki:
   1. **Klub**: pełna i krótka nazwa z odmianą (dopełniacz: „meczu Legii”), przydomek.
   2. **Marka i barwy**: nazwa gry (np. `#Legia` + `TYPER`), **adres strony** (domena z https), hasło, hashtag,
      barwa klubu, ciemne tło i wyróżnienie. Pola startują puste: nic nie zostaje „po Lechu”.
      Adres strony zapisuje się w bazie i zastępuje `APP_URL` (maile, powiadomienia, mapa strony, grafiki).
   3. **Administrator**: Twoje konto (od razu aktywne).

   Po zakończeniu jesteś zalogowany w panelu „Klub i marka”, a `/instalacja` przestaje działać (404).
5. W panelu uzupełnij:
   - **Klub i marka**: logo, ikona aplikacji, obrazek do udostępniania, profile społecznościowe.
   - **Kolory strony**: pozostałe kolory, jeśli te z kreatora nie wystarczą.
   - **Kadra**: przycisk **Importuj**, wklej listę `numer; imię i nazwisko; pozycja (BR/OBR/POM/NAP); wychowanek (tak)`.
   - **Kalendarz meczów**: przycisk **Importuj**, wklej listę `data godzina; rywal; D/W; rozgrywki (liga, PP, LM, LE, LK, sparing)`.
   - **Rywale**: barwy rywali (pokazują się na tablicy meczu).
   - **Ustawienia gry → Moduły**: wyłącz to, czego klub nie chce (sparingi, wyścig o nagrody, Hall of Fame, studio na żywo, herby, maile).
6. Utwórz sezon w panelu (kreator sezonu) i zaproś kibiców.

## Aktualizacje
Tak samo jak na lechtyper.pl: nowa paczka z tego repozytorium, wgrana w **Panel → Ustawienia gry → Aktualizacja strony**
(`narzedzia/README.md`, sekcja „Aktualizacja z panelu”). Ustawienia klubu są w bazie, więc aktualizacja ich nie zmienia.

## Czego nie zmienia klub
Karta twórcy gry w stopce (`App\Support\Engine`) jest częścią kodu, a nie ustawień, i jest taka sama we wszystkich instalacjach.

## Znane ograniczenia
- Nazwy botów są kibicowskie, z poznańskim klimatem (`App\Support\BotNames`). Dla innego klubu warto je podmienić w kodzie.
- Rozgrywki (liga z awansami, Puchar Polski, puchary europejskie, Liga Legend) są takie same dla wszystkich klubów.
