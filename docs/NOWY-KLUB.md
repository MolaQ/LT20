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
   **Nie kopiuj `.env`**: zapisze go instalator.
2. Dodaj cron z `narzedzia/README.md` (krok 5). Po minucie domena wskazuje na folder `public` gry.
3. Wejdź na **`https://DOMENA/instaluj.php`** (krok 1 z 2): adres strony, dane bazy MySQL (instalator sprawdza połączenie)
   i opcjonalnie skrzynka pocztowa. Instalator zapisuje `.env` z nowym kluczem aplikacji i `CLUB_NEW_INSTALL=true`,
   a cron w ciągu minuty tworzy tabele i dane startowe (role, boty, ikony trofeów: bez konta admina, kadry Lecha i newsów).
   Strona sama się odświeża i pokazuje przycisk do kroku 2. Gdy `.env` już istnieje, `instaluj.php` nie przyjmuje danych.
4. **`https://DOMENA/instalacja`** (krok 2 z 2), trzy kroki, wszystkie pola puste, nic nie jest narzucone:
   1. **Klub**: pełna i krótka nazwa z odmianą (dopełniacz: „meczu Legii”), przydomek.
   2. **Marka i barwy**: dowolna nazwa gry w dwóch częściach (druga wyróżniona, może być pusta), np. `Widzew` + `Tip`
      albo `Legia` + `Bet`, **adres strony**, hasło, hashtag, barwa klubu, ciemne tło i wyróżnienie.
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
Karta twórcy gry i linijka „Napędzane przez FanTyper” w stopce (`App\Support\Engine`) są częścią kodu, a nie ustawień, i są takie same we wszystkich instalacjach.

## Znane ograniczenia
- Nazwy botów są kibicowskie, z poznańskim klimatem (`App\Support\BotNames`). Dla innego klubu warto je podmienić w kodzie.
- Rozgrywki (liga z awansami, Puchar Polski, puchary europejskie, Liga Legend) są takie same dla wszystkich klubów.
