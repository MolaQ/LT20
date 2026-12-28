# Typer na cyber_Folks (bez SSH)

Instalacja dla innego klubu (osobna domena i baza, instalator `instaluj.php` zapisuje `.env`, potem kreator `/instalacja`): `docs/NOWY-KLUB.md`.

Wszystko robi jedno zadanie cron i paczka ZIP z komputera. Ścieżki: `LOGIN` to login w DirectAdmin, `DOMENA` to domena strony.

## Pierwsze wgranie
1. **Panel**: wersja PHP **8.3+** dla domeny (rozszerzenia `pdo_mysql`, `mbstring`, `intl`, `gmp` lub `bcmath`), nowa baza MySQL, SSL (Let's Encrypt) i skrzynka pocztowa.
2. **Komputer**: dwuklik `narzedzia\paczka-na-serwer.bat`. Na pulpicie, w folderze `typer-na-serwer`, powstanie paczka z wersją strony w nazwie, np. `typer-2-4-172.zip`.
3. **Menedżer plików**: utwórz folder `domains/DOMENA/typer` (obok `public_html`, nie w nim), wgraj tam tę paczkę i rozpakuj go w tym folderze.
4. Skopiuj `typer/narzedzia/env-serwer.txt` jako `typer/.env` i uzupełnij linie `UZUPELNIJ` (baza, adres strony, poczta).
5. **Cron** (Zadania Cron w DirectAdmin), co minutę `* * * * *`:
   ```
   bash /home/LOGIN/domains/DOMENA/typer/narzedzia/instaluj-na-serwerze.sh
   ```
6. Po 1–2 minutach sprawdź `typer/storage/logs/instalacja.log`. Na końcu powinno być `=== GOTOWE ===`.

Skrypt sam: poprawia uprawnienia (foldery 755, pliki 644), podpina `public_html` pod `typer/public` (stary folder zostaje jako `public_html_stary_…`), tworzy `APP_KEY` i klucze push (VAPID), uruchamia migracje, raz wpisuje dane startowe (role, admin, boty, kadra, ikony trofeów, newsy), robi `storage:link` i `optimize`, zakłada katalog `public/live` (pliki wyników na żywo) z prawem zapisu.

Admin z danych startowych: `marcin.molak@gmail.com`, hasło `password`. **Zmień je od razu po zalogowaniu.**

## Aktualizacja z panelu (najprościej)
1. `git pull`, potem dwuklik `paczka-na-serwer.bat`.
2. Na stronie: **Panel → Ustawienia gry → Aktualizacja strony**, wybierz albo przeciągnij paczkę `typer-X-Y-Z.zip` (np. `typer-2-4-172.zip`). Plik wgrywa się w kawałkach po 1 MB, więc limit wielkości pliku na hostingu nie przeszkadza.
3. Panel sprawdza paczkę (czy to paczka strony, numer wersji, nowe migracje bazy, suma SHA-256) i pokazuje opis. Instalację zatwierdzasz swoim hasłem.
4. Zatwierdzenie zostawia plik `storage/app/aktualizacja/flaga.json` z sumą SHA-256 paczki. Cron w ciągu minuty sprawdza flagę i sumę, rozpakowuje paczkę (bez `.env`, `storage` i `public/storage`), zapisuje poprzednią wersję kodu w `domains/DOMENA/kopie-typer/kod-poprzedni.tar.gz`, na czas podmiany plików włącza przerwę techniczną, potem robi migracje i `optimize`.
5. Przebieg i ostatnie linie logu widać na tym samym ekranie. Gdyby nowa wersja się nie sprawdziła, przycisk **Przywróć poprzednią wersję** (też z hasłem) cofa kod; baza zostaje bez zmian.

Bez flagi z sumą tej samej paczki cron niczego nie rozpakuje, więc niepełna albo podmieniona paczka nie trafi na stronę.

## Aktualizacja przez menedżer plików
1. `git pull`, potem dwuklik `paczka-na-serwer.bat`.
2. Wgraj paczkę `typer-X-Y-Z.zip` do `domains/DOMENA/typer` i rozpakuj z nadpisaniem. Nie importuj `typer.sql`, bo nadpisałby typy i wyniki graczy.
3. Cron w ciągu minuty zauważy nową paczkę (numer w `bootstrap/wersja-paczki.txt`) i sam uruchomi migracje oraz `optimize`.

Ta droga nie włącza przerwy technicznej: gracze wchodzący w trakcie rozpakowywania mogą trafić na błąd 500, a w `laravel.log` zostaje wpis w rodzaju „Target class [translator] does not exist” albo „During class fetch”. To jednorazowe i znika po rozpakowaniu. Aktualizacja z panelu tego nie robi, bo na czas podmiany plików pokazuje gotową planszę przerwy bez uruchamiania Laravela.

Zmiana w `.env` też uruchamia instalację przy następnej minucie, więc nie trzeba już ręcznie czyścić cache.

## Gdy coś nie działa
- Błąd 403 lub 500 zaraz po rozpakowaniu: poczekaj minutę, aż cron poprawi uprawnienia.
- W logu „nie znalazłem PHP 8.3”: ustaw wersję PHP w panelu albo dopisz przed `bash` w cronie `PHP=/ścieżka/do/php83`.
- Inne błędy: wklej `storage/logs/instalacja.log` Claude.
