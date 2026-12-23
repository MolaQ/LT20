<?php

namespace App\Support;

use App\Models\News;
use Illuminate\Support\Facades\App;
use Throwable;

/**
 * Artykuły „Nowości w grze” (19.12.2026, pomysł MolaQ): zmiany z sezonu zebrane i pogrupowane w kilka newsów,
 * każdy z okładką rysowaną na serwerze (OgImage::updateCover), która jest też obrazkiem do udostępniania.
 * Powstają jako szkice (bez daty publikacji, rodzaj News::UPDATES), a gracz z panelu newsów je poprawia i publikuje.
 * Liczby kondycji biorą się z ustawień desygnowania w chwili tworzenia szkicu.
 */
final class GameUpdates
{
    /**
     * Tworzy brakujące szkice (ten sam tytuł z rodzajem News::UPDATES jest pomijany). Zwraca liczbę nowych szkiców.
     */
    public static function draft(): int
    {
        // Migracja i konsola nie mają żądania z językiem: szkice w głównym języku serwisu (jak MatchRecap).
        $previous = App::getLocale();
        App::setLocale((string) (array_key_first(config('club.locales', [])) ?: 'pl'));
        try {
            return self::create();
        } finally {
            App::setLocale($previous);
        }
    }

    private static function create(): int
    {
        $articles = self::articles();
        $created = 0;
        foreach ($articles as $i => $article) {
            if (News::where('kind', News::UPDATES)->where('title', $article['title'])->exists()) {
                continue;
            }
            News::create([
                'kind' => News::UPDATES,
                'title' => $article['title'],
                'lead' => $article['lead'],
                'cover' => self::cover($article, $i + 1, count($articles)),
                'body' => $article['body'],
                'published_at' => null,
            ]);
            $created++;
        }

        return $created;
    }

    /** Słownictwo kondycji (23.12.2026, MolaQ): zawodnicy się regenerują, a nie ładują. Zamiany w zapisanym artykule. */
    public const BATTERY_WORDING = [
        'Kto zagrał, musi się naładować' => 'Kto zagrał, musi się zregenerować',
        'ładuje baterię w Twoim klubie' => 'regeneruje się w Twoim klubie',
        'nie potrzebuje ładowania.' => 'nie potrzebuje regeneracji.',
        'zawodnik w pełni naładowany.' => 'optymalna kondycja, zawodnik w pełni zregenerowany.',
        ' h ładowania' => ' h regeneracji',
        'jego następne ładowanie trwa dłużej' => 'jego następna regeneracja trwa dłużej',
        'ładowanie trwa ×' => 'regeneracja trwa ×',
        'pod każdym zawodnikiem jest płomień (forma w Twoim klubie), gwiazdka (doświadczenie) i bateria.' => 'pod każdym zawodnikiem jest gwiazdka (doświadczenie w Twoim klubie) i bateria.',
        'i kiedy będzie w pełni naładowany.' => 'i kiedy będzie w pełni zregenerowany.',
        'nie zdąży się naładować, gra sama zdejmie go ze składu, żeby nie zajmował miejsca.' => 'nie zdąży się zregenerować, gra sama zdejmie go ze składu, żeby nie zajmował miejsca, i wyśle Ci powiadomienie, żebyś zdążył wybrać zmiennika.',
    ];

    /**
     * Poprawia słownictwo w zapisanym artykule o kondycji (szkic albo opublikowany, także po zmianach w panelu: tylko
     * zamiany zdań z BATTERY_WORDING) i rysuje okładkę z nowym podtytułem. Zwraca liczbę poprawionych artykułów.
     */
    public static function fixBatteryWording(): int
    {
        $articles = self::articles();
        $index = array_search('battery', array_column($articles, 'theme'), true);
        if ($index === false) {
            return 0;
        }
        $article = $articles[$index];
        $fixed = 0;
        foreach (News::where('kind', News::UPDATES)->where('title', $article['title'])->get() as $news) {
            $news->lead = strtr((string) $news->lead, self::BATTERY_WORDING);
            $news->body = strtr((string) $news->body, self::BATTERY_WORDING);
            $news->cover = self::cover($article, (int) $index + 1, count($articles)) ?? $news->cover;
            if ($news->isDirty()) {
                $news->save();
                $fixed++;
            }
        }

        return $fixed;
    }

    /** @param  array{title: string, subtitle: string, theme: string}  $article */
    private static function cover(array $article, int $part, int $parts): ?string
    {
        if (! Graphic::available()) {
            return null;
        }
        try {
            return NewsCover::fromPng(OgImage::updateCover($article['title'], $article['subtitle'], $article['theme'], $part, $parts), 'nowosci-'.$part);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Treść artykułów: tytuł, podtytuł i motyw okładki, lead (do NewsHtml::LEAD_MAX) i rozwinięcie w HTML newsa.
     *
     * @return list<array{title: string, subtitle: string, theme: string, lead: string, body: string}>
     */
    public static function articles(): array
    {
        $h = fn (string $key) => Designation::value($key);
        $f = fn (string $key) => str_replace('.', ',', rtrim(rtrim(number_format(Designation::number($key), 2, '.', ''), '0'), '.'));
        $days = fn (int $hours) => $hours % 24 === 0 ? ($hours / 24).' '.($hours / 24 === 1 ? 'dzień' : 'dni') : $hours.' h';

        return [
            [
                'title' => 'Kondycja zawodników: baterie',
                'subtitle' => 'Każdy zawodnik regeneruje się po meczu. Liczy się stan w chwili gwizdka.',
                'theme' => 'battery',
                'lead' => 'Zawodnicy w Twoim klubie mają teraz kondycję pokazaną jako bateria. Kto zagrał, musi się zregenerować, a o tym, czy zagra w kolejnym meczu, decyduje bateria w chwili gwizdka.',
                'body' => <<<HTML
<h2>Jak w prawdziwej piłce</h2>
<p>Zawodnik, który zagrał w meczu, regeneruje się w Twoim klubie od gwizdka kolejki, w której go wystawiłeś. Im dłużej był na boisku, tym dłużej to trwa: od {$days($h('rest_hours_1'))} za część połowy do {$days($h('rest_hours_8'))} za cały mecz z dogrywką. Rezerwowy, który nie wszedł na boisko, nie potrzebuje regeneracji.</p>
<h2>Cztery kreski</h2>
<ul>
<li><strong>4 kreski (niebieska)</strong>: optymalna kondycja, zawodnik w pełni zregenerowany.</li>
<li><strong>3 kreski (zielona)</strong>: do {$h('battery_bar_3')} h regeneracji.</li>
<li><strong>2 kreski (żółta)</strong>: do {$h('battery_bar_2')} h regeneracji.</li>
<li><strong>1 kreska (pomarańczowa)</strong>: do {$h('battery_bar_1')} h regeneracji. To ostatnia kreska, z którą można wybrać zawodnika.</li>
<li><strong>Pusta bateria</strong>: zawodnik nie zagra w tej kolejce. Jego kafelek jest wyszarzony i nie da się go wybrać.</li>
</ul>
<h2>Zmęczony gra, ale płaci za to później</h2>
<p>Zawodnik z 1–3 kreskami gra i zdobywa punkty normalnie, ale jego następna regeneracja trwa dłużej: ×{$f('battery_factor_3')} przy 3 kreskach, ×{$f('battery_factor_2')} przy 2 i ×{$f('battery_factor_1')} przy 1. Po Lidze Legend, gdzie jeden wybór gra w dwóch pojedynkach, regeneracja trwa ×{$f('battery_legends_factor')}, a po sparingu tylko ×{$f('battery_friendly_factor')}. Kondycja liczy się w Twoim klubie we wszystkich rozgrywkach naraz.</p>
<h2>Gdzie to widać</h2>
<p>Na stronie typowania pod każdym zawodnikiem jest gwiazdka (doświadczenie w Twoim klubie) i bateria. Przytrzymaj zawodnika, a zobaczysz, kiedy dostanie następną kreskę i kiedy będzie w pełni zregenerowany. Jeśli zmieni się data meczu i ktoś z Twojego składu nie zdąży się zregenerować, gra sama zdejmie go ze składu, żeby nie zajmował miejsca, i wyśle Ci powiadomienie, żebyś zdążył wybrać zmiennika.</p>
<p>Wszystkie szczegóły znajdziesz w <a href="/poradnik#recovery">poradniku, w części „Jak działa kondycja”</a>.</p>
HTML,
            ],
            [
                'title' => 'Asystent typowania',
                'subtitle' => 'Jedno kliknięcie uzupełnia składy i pytania we wszystkich rozgrywkach.',
                'theme' => 'assist',
                'lead' => 'Grasz w kilku rozgrywkach naraz i brakuje czasu na wszystkie składy? Asystent typowania jednym kliknięciem uzupełnia wolne miejsca w składach i puste pytania. Twoje wybory zostają.',
                'body' => <<<'HTML'
<h2>Jeden przycisk: „Uzupełnij wszystko”</h2>
<p>Na stronie typowania znajdziesz zwinięty panel asystenta. Przycisk „Uzupełnij wszystko” wypełnia tylko wolne miejsca w składach i pytania bez odpowiedzi. Zawodnicy, których wybrałeś sam, i Twoje odpowiedzi zostają bez zmian, a wszystko możesz potem poprawić ręcznie.</p>
<h2>Strategia dla każdych rozgrywek</h2>
<p>Dla ligi, pucharów, Ligi Legend i sparingów ustawisz osobną strategię składu:</p>
<ul>
<li><strong>Najbardziej doświadczeni</strong> w Twoim klubie (gwiazdka).</li>
<li><strong>Najlepsza forma</strong> z ostatnich kolejek (płomień).</li>
<li><strong>Najmniej doświadczeni</strong>: szansa dla tych, którzy grają u Ciebie rzadziej.</li>
<li><strong>Losowo</strong>: losowanie spośród dostępnych zawodników.</li>
</ul>
<p>Kolejność rozgrywek ustawiasz sam: te na górze listy wybierają zawodników jako pierwsze. Decydujesz też, czy asystent może sięgać po zawodników z niepełną baterią: nigdy, tylko na mecze z botem, gdy brakuje innych, albo jak po pozostałych. Zawodnicy z pustą baterią nie są wybierani nigdy.</p>
<h2>Pytania „Jak poprzednio”</h2>
<p>Puste pytania, na które odpowiadałeś we wcześniejszej kolejce, dostają tę samą odpowiedź i tę samą stronę (atak albo obrona). Możesz też wybrać losowy podział: połowa odpowiedzi trafia do ataku, reszta do obrony. Ustawienia zapisują się po kliknięciu przycisku.</p>
HTML,
            ],
            [
                'title' => 'Sparingi po nowemu',
                'subtitle' => 'Pula, losowanie rywala, tabela sezonu i Król Sparingów.',
                'theme' => 'friendly',
                'lead' => 'Wolne miejsce w kolejce nie musi się marnować. Sparingi umawiasz teraz bez czekania na akceptację, losujesz rywala z bębna, a wyniki trafiają do tabeli sparingów sezonu z trofeum Król Sparingów.',
                'body' => <<<'HTML'
<h2>Umów sparing jednym kliknięciem</h2>
<p>Jeśli w jakichś rozgrywkach nie grasz albo z nich odpadłeś, w typowaniu widzisz wolne miejsce z przyciskiem „Umów sparing”. Kliknięcie dopisuje Cię do puli i od razu możesz ustawić skład, a rywal pojawi się później. Możesz też sam wskazać rywala albo wylosować go z bębna: najpierw trafiają tam drużyny, z którymi jeszcze nie grałeś.</p>
<h2>Bez czekania na odpowiedź</h2>
<p>Wyzwanie od razu jest sparingiem, nikt nie musi go akceptować. Trzy godziny przed meczem gra łączy w pary wszystkich, którzy zostali w puli bez rywala: w kolejności tabeli sparingów, najpierw z drużynami, z którymi jeszcze nie graliście. Ta sama para gra w kolejce najwyżej raz.</p>
<h2>Tabela sparingów i Król Sparingów</h2>
<p>Wszystkie sparingi sezonu trafiają do jednej tabeli (3 punkty za wygraną, 1 za remis), którą znajdziesz w Wynikach w zakładce „Sparingi”. Lider na koniec sezonu dostaje do gabloty trofeum <strong>Król Sparingów</strong>. Sparingi grają się bez pytań, a zawodnik po sparingu ładuje się szybciej niż po innych meczach.</p>
HTML,
            ],
            [
                'title' => 'Nowe nagrody i gablota',
                'subtitle' => 'Fair Play, Wyrocznia, Ambasador i trofea w Twojej gablocie.',
                'theme' => 'awards',
                'lead' => 'Wyścig o nagrody sezonu ma nowe klasyfikacje: Fair Play, Boiskowych chuliganów, Wyrocznię i Ambasadora. Nagrody indywidualne liczą się teraz ze wszystkich rozgrywek, a zdobyte trofea stoją w gablocie w profilu drużyny.',
                'body' => <<<'HTML'
<h2>Kartki mają znaczenie</h2>
<p>Kartki Twoich zawodników dają punkty karne: żółta 1, dwie żółte 3, czerwona 7. <strong>Fair Play</strong> wygrywa drużyna z najmniejszą liczbą punktów za kartki na 1000 minut gry, a <strong>Boiskowi chuligani</strong> to drużyna, która nazbierała ich najwięcej. Obie klasyfikacje mają trofea na koniec sezonu.</p>
<h2>Wyrocznia</h2>
<p>Nagroda za najwyższy odsetek trafnych odpowiedzi na pytania. W klasyfikacji są gracze, którzy odpowiedzieli na co najmniej 15 pytań i co najmniej 60% tego, co najaktywniejszy gracz. Przy remisie wygrywa więcej trafień.</p>
<h2>Ambasador</h2>
<p>Nagroda dla gracza, który zaprosił najwięcej nowych kibiców. Liczą się zaproszeni przez Twój link, z potwierdzonym e-mailem, którzy w tym sezonie pierwszy raz mają zespół.</p>
<h2>Wszystkie rozgrywki się liczą</h2>
<p>MVP, Złote Rękawice i pozostałe nagrody indywidualne liczą się teraz ze wszystkich rozgrywek, nie tylko z ligi. Osobno zostają tylko królowie strzelców lig.</p>
<h2>Gablota</h2>
<p>Zdobyte trofea stoją w gablocie w profilu drużyny, z numerami sezonów, w których je wywalczyłeś. Pusta gablota czeka na pierwszy puchar, a sam stan wyścigu sprawdzisz na <a href="/nagrody">stronie nagród</a>.</p>
HTML,
            ],
            [
                'title' => 'Drobne zmiany, które robią różnicę',
                'subtitle' => 'Na żywo, Twój tydzień, Mój klub, skalpy i nowe pytania.',
                'theme' => 'misc',
                'lead' => 'Poza dużymi nowościami w grze pojawiło się sporo mniejszych zmian: żywsze śledzenie meczu, nowe pytania, „Twój tydzień” na stronie głównej, nowe zakładki w profilu drużyny i ładniejsze tabele.',
                'body' => <<<'HTML'
<h2>Na żywo</h2>
<ul>
<li>Gdy pytanie zostanie rozstrzygnięte w trakcie meczu, wiersz miga na zielono albo czerwono, a przy trafieniu leci krótkie konfetti.</li>
<li>Trafiony dokładny wynik dostaje złotą, pulsującą poświatę.</li>
<li>W banku jest 73 nowych pytań, a większość rozstrzyga się już w trakcie meczu: od składu, przez pierwszą połowę, po przerwę.</li>
</ul>
<h2>Strona główna</h2>
<ul>
<li>„Twój tydzień”: typ na najbliższą kolejkę, punkty z ostatniej kolejki na tle średniej, miejsce w lidze i forma z ostatnich meczów.</li>
<li>„Pierwsze kroki” dla nowych graczy, dostępne też z menu Więcej.</li>
<li>„Pojedynek kolejki” z dużymi herbami drużyn.</li>
</ul>
<h2>Profil drużyny</h2>
<ul>
<li>Nowe zakładki Wyniki i Statystyki: wszystkie mecze sezonu i bezpośredni rywale.</li>
<li>Moje skalpy i Czarna lista z tabelą wszystkich rywali.</li>
<li>Kadra z pełnymi nazwami pozycji i czytelniejszą tabelą zawodników.</li>
</ul>
<h2>Wygląd</h2>
<ul>
<li>Płynne przejścia między stronami, odliczane liczby i wypełniane paski.</li>
<li>Kolejki w typowaniu w barwach rywala.</li>
<li>Przycisk udostępniania przy Twoich składach.</li>
</ul>
HTML,
            ],
        ];
    }
}
