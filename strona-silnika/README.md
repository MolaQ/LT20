# Strona silnika FanTyper (fantyper.pl)

Statyczna strona z ofertą dla klubów: jeden plik `index.html`, bez zależności i bez budowania.

Jak opublikować:

1. Kup domenę (np. `fantyper.pl`, na razie jej nie ma) i podepnij ją do dowolnego hostingu (wystarczy zwykły hosting na pliki).
2. Wgraj `index.html` do katalogu głównego domeny (`public_html`).
3. Załóż skrzynkę `kontakt@fantyper.pl` albo zmień adres w sekcji „kontakt” na inny.

Po zakupie domeny wpisz jej adres w `App\Support\Engine::URL`: dopiero wtedy „Napędzane przez FanTyper” w stopce gry stanie się linkiem. Do tego czasu nazwa jest bez linku.
