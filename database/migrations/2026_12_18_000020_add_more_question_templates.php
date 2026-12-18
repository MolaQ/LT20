<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Więcej pytań w banku (18.12.2026, prośba MolaQ): żeby pytania w kolejkach nie powtarzały się tak często.
 * Przede wszystkim pytania do rozstrzygnięcia już w trakcie meczu (skład, 1. połowa, przerwa, „w trakcie meczu”).
 * Kategoria trafia do istniejącej grupy bez względu na wielkość liter; pytania, które już są w banku, pomijamy.
 */
return new class extends Migration
{
    /** @var array<int, array{0: string, 1: string, 2: string}> treść, kategoria, etap rozstrzygnięcia */
    private const QUESTIONS = [
        // Skład (znany przed pierwszym gwizdkiem)
        ['Czy w wyjściowym składzie Lecha będzie więcej Polaków niż obcokrajowców?', 'Skład', 'pre_match'],
        ['Czy w wyjściowym składzie Lecha zagra przynajmniej 3 Skandynawów?', 'Skład', 'pre_match'],
        ['Czy w wyjściowym składzie Lecha znajdzie się zawodnik, który nie skończył 21 lat?', 'Skład', 'pre_match'],
        ['Czy Lech zacznie mecz z tym samym bramkarzem co w poprzednim meczu?', 'Skład', 'pre_match'],
        ['Czy Lech zacznie mecz z co najmniej dwiema zmianami w składzie względem poprzedniego meczu?', 'Skład', 'pre_match'],
        ['Czy któryś ze Szwedów w Lechu strzeli gola lub zaliczy asystę?', 'Skład', 'in_play'],
        ['Czy obcokrajowiec strzeli gola dla Lecha?', 'Skład', 'in_play'],
        ['Czy Polak strzeli gola dla Lecha?', 'Skład', 'in_play'],

        // Wychowankowie
        ['Czy w wyjściowym składzie Lecha zagra przynajmniej 4 wychowanków?', 'Wychowankowie', 'pre_match'],
        ['Czy wychowanek Lecha wejdzie na boisko z ławki rezerwowych?', 'Wychowankowie', 'in_play'],
        ['Czy wychowanek Lecha odda celny strzał?', 'Wychowankowie', 'in_play'],
        ['Czy wychowanek Lecha dostanie żółtą kartkę?', 'Wychowankowie', 'in_play'],

        // Gole
        ['Czy padnie gol w pierwszych 10 minutach meczu?', 'Gole', 'first_half'],
        ['Czy Lech strzeli gola w pierwszych 15 minutach meczu?', 'Gole', 'first_half'],
        ['Czy pierwszy gol meczu padnie przed 30. minutą?', 'Gole', 'first_half'],
        ['Czy Lech strzeli gola w ostatnich 10 minutach pierwszej połowy?', 'Gole', 'first_half'],
        ['Czy w pierwszej połowie padną co najmniej 2 gole?', 'Gole', 'half_time'],
        ['Czy Lech będzie prowadził do przerwy?', 'Gole', 'half_time'],
        ['Czy rywal strzeli gola w pierwszej połowie?', 'Gole', 'half_time'],
        ['Czy Lech strzeli co najmniej 2 gole w jednej połowie?', 'Gole', 'second_half'],
        ['Czy Lech strzeli więcej goli w drugiej połowie niż w pierwszej?', 'Gole', 'second_half'],
        ['Czy napastnik Lecha strzeli gola?', 'Gole', 'in_play'],
        ['Czy obrońca Lecha strzeli gola?', 'Gole', 'in_play'],
        ['Czy pomocnik Lecha zaliczy asystę?', 'Gole', 'in_play'],
        ['Czy Lech strzeli gola bezpośrednio z rzutu wolnego?', 'Gole', 'in_play'],
        ['Czy Lech odpowie golem w ciągu 10 minut od straconej bramki?', 'Gole', 'in_play'],

        // Strzały
        ['Czy Lech odda celny strzał w pierwszych 5 minutach meczu?', 'Strzały', 'first_half'],
        ['Czy Lech odda przynajmniej 5 celnych strzałów w pierwszej połowie?', 'Strzały', 'half_time'],
        ['Czy Lech trafi w słupek lub poprzeczkę?', 'Strzały', 'in_play'],
        ['Czy Lech odda przynajmniej 20 strzałów w meczu?', 'Strzały', 'in_play'],

        // Bramkarz
        ['Czy bramkarz Lecha zachowa czyste konto do przerwy?', 'Bramkarz', 'half_time'],
        ['Czy bramkarz Lecha obroni przynajmniej 3 strzały w pierwszej połowie?', 'Bramkarz', 'half_time'],
        ['Czy bramkarz rywala obroni przynajmniej 5 strzałów?', 'Bramkarz', 'in_play'],
        ['Czy bramkarz Lecha zaliczy asystę lub kluczowe podanie przy golu?', 'Bramkarz', 'in_play'],

        // Karne
        ['Czy w pierwszej połowie będzie rzut karny?', 'Karne', 'half_time'],
        ['Czy Lech wykorzysta rzut karny?', 'Karne', 'in_play'],
        ['Czy bramkarz Lecha obroni rzut karny?', 'Karne', 'in_play'],
        ['Czy sędzia podyktuje rzut karny po analizie VAR?', 'Karne', 'in_play'],

        // Kartki
        ['Czy zawodnik Lecha dostanie żółtą kartkę w pierwszych 20 minutach?', 'Kartki', 'first_half'],
        ['Czy w pierwszej połowie sędzia pokaże przynajmniej 3 żółte kartki?', 'Kartki', 'half_time'],
        ['Czy zawodnik rywala zobaczy czerwoną kartkę?', 'Kartki', 'in_play'],
        ['Czy rezerwowy Lecha dostanie żółtą kartkę?', 'Kartki', 'in_play'],
        ['Czy któryś z bramkarzy zobaczy żółtą kartkę?', 'Kartki', 'in_play'],
        ['Czy zawodnik Lecha dostanie żółtą kartkę za symulowanie?', 'Kartki', 'in_play'],

        // Faule
        ['Czy Lech popełni więcej niż 5 fauli w pierwszej połowie?', 'Faule', 'half_time'],
        ['Czy rywal popełni przynajmniej 15 fauli?', 'Faule', 'in_play'],

        // Rzuty rożne
        ['Czy Lech wykona rzut rożny w pierwszych 5 minutach meczu?', 'Rzuty rożne', 'first_half'],
        ['Czy Lech będzie miał przynajmniej 5 rzutów rożnych w pierwszej połowie?', 'Rzuty rożne', 'half_time'],
        ['Czy rywal będzie miał więcej niż 5 rzutów rożnych?', 'Rzuty rożne', 'in_play'],
        ['Czy Lech strzeli gola po rzucie rożnym?', 'Rzuty rożne', 'in_play'],

        // Spalone
        ['Czy Lech da się złapać na spalonym w pierwszych 15 minutach?', 'Spalone', 'first_half'],
        ['Czy rywal da się złapać na spalonym przynajmniej 3 razy?', 'Spalone', 'in_play'],
        ['Czy sędzia anuluje gola z powodu spalonego?', 'Spalone', 'in_play'],

        // Zmiany
        ['Czy rywal dokona zmiany jeszcze przed przerwą?', 'Zmiany', 'first_half'],
        ['Czy Lech dokona pierwszej zmiany przed 60. minutą?', 'Zmiany', 'second_half'],
        ['Czy Lech dokona podwójnej zmiany (dwóch zawodników naraz)?', 'Zmiany', 'in_play'],
        ['Czy Lech będzie musiał zmienić zawodnika z powodu kontuzji?', 'Zmiany', 'in_play'],
        ['Czy rezerwowy Lecha zaliczy asystę?', 'Zmiany', 'in_play'],

        // Doliczony czas gry
        ['Czy sędzia doliczy przynajmniej 3 minuty do pierwszej połowy?', 'Doliczony czas gry', 'first_half'],
        ['Czy w doliczonym czasie pierwszej połowy padnie gol?', 'Doliczony czas gry', 'half_time'],
        ['Czy sędzia doliczy przynajmniej 6 minut do drugiej połowy?', 'Doliczony czas gry', 'second_half'],
        ['Czy doliczony czas drugiej połowy będzie dłuższy niż pierwszej?', 'Doliczony czas gry', 'second_half'],

        // Posiadanie piłki, podania, dośrodkowania, odbiory, xG
        ['Czy Lech będzie miał ponad 55% posiadania piłki w pierwszej połowie?', 'Posiadanie piłki', 'half_time'],
        ['Czy Lech wykona więcej niż 200 podań w pierwszej połowie?', 'Podania', 'half_time'],
        ['Czy Lech zaliczy przynajmniej 5 celnych dośrodkowań w pierwszej połowie?', 'Dośrodkowania', 'half_time'],
        ['Czy Lech zaliczy przynajmniej 10 udanych odbiorów w pierwszej połowie?', 'Odbiory', 'half_time'],
        ['Czy Lech przekroczy wskaźnik 1,0 xG w pierwszej połowie?', 'xG', 'half_time'],
        ['Czy rywal przekroczy wskaźnik 1,0 xG?', 'xG', 'in_play'],

        // Inne
        ['Czy w meczu będzie przynajmniej jedna analiza VAR?', 'Inne', 'in_play'],
        ['Czy VAR zmieni decyzję sędziego?', 'Inne', 'in_play'],
        ['Czy Lech odrobi stratę bramki?', 'Inne', 'in_play'],
        ['Czy Lech straci prowadzenie?', 'Inne', 'in_play'],
        ['Czy mecz zostanie przerwany z powodu kontuzji na dłużej niż 3 minuty?', 'Inne', 'in_play'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('question_templates')) {
            return;
        }

        $existingTexts = DB::table('question_templates')->pluck('text')
            ->map(fn ($text) => mb_strtolower(trim((string) $text)))
            ->flip();
        $existingCategories = DB::table('question_templates')->whereNotNull('category')->distinct()->pluck('category')
            ->mapWithKeys(fn ($category) => [mb_strtolower((string) $category) => (string) $category]);

        $now = now();
        $rows = [];
        foreach (self::QUESTIONS as [$text, $category, $stage]) {
            if ($existingTexts->has(mb_strtolower($text))) {
                continue;
            }
            $rows[] = [
                'text' => $text,
                'category' => $existingCategories[mb_strtolower($category)] ?? $category,
                'settles_at' => $stage,
                'is_active' => true,
                'times_used' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows !== []) {
            DB::table('question_templates')->insert($rows);
        }
    }

    public function down(): void
    {
        DB::table('question_templates')
            ->whereIn('text', array_column(self::QUESTIONS, 0))
            ->where('times_used', 0)
            ->delete();
    }
};
