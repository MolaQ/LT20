<?php

namespace App\Support;

/**
 * Herby drużyn (09.12.2026): herb to 7 elementów (kształt tarczy, podział pola, kolor pierwszy i drugi, obramowanie,
 * symbol i jego kolor), rysowany jako SVG w polu 100 × 120. Same dane i rysowanie, bez bazy: przydział bez powtórzeń
 * jest w App\Support\Crests. Herb bota ma stały wzór (zaokrąglony kwadrat z czipem) w kolorach z tej samej palety.
 * W małym rozmiarze (detail = false) bez symbolu, żeby w tabeli został czytelny kształt z barwami.
 */
final class Crest
{
    /** Kolory pola, obramowania i symbolu: klucz => [nazwa, hex]. */
    public const COLORS = [
        'navy' => ['Granat', '#0b2f74'],
        'blue' => ['Niebieski', '#1d4ed8'],
        'sky' => ['Błękit', '#38bdf8'],
        'red' => ['Czerwony', '#dc2626'],
        'maroon' => ['Bordo', '#7f1d1d'],
        'green' => ['Zieleń', '#15803d'],
        'lime' => ['Seledyn', '#84cc16'],
        'yellow' => ['Żółty', '#facc15'],
        'orange' => ['Pomarańcz', '#f97316'],
        'purple' => ['Fiolet', '#6d28d9'],
        'pink' => ['Róż', '#ec4899'],
        'white' => ['Biel', '#ffffff'],
        'black' => ['Czerń', '#111827'],
        'gold' => ['Złoto', '#c9a227'],
        'silver' => ['Srebro', '#9ca3af'],
        'grey' => ['Szary', '#6b7280'],
        'graphite' => ['Grafit', '#374151'],
        'teal' => ['Morski', '#0f766e'],
    ];

    /** Kształty tarczy (ścieżka w polu 100 × 120): tarcze herbowe z różnym wykończeniem góry i dołu. */
    public const SHAPES = [
        'flat-heater' => ['Prosta, klasyczny dół', 'M8 8H92V56C92 86 72 104 50 116C28 104 8 86 8 56Z'],
        'flat-rounded' => ['Prosta, okrągły dół', 'M8 8H92V70C92 96 72 114 50 114C28 114 8 96 8 70Z'],
        'flat-point' => ['Prosta, ostry dół', 'M8 8H92V66L50 116L8 66Z'],
        'flat-ogee' => ['Prosta, wcięty dół', 'M8 8H92V58C92 84 60 94 50 116C40 94 8 84 8 58Z'],
        'dipped-heater' => ['Wcięta, klasyczny dół', 'M8 6Q50 20 92 6V56C92 86 72 104 50 116C28 104 8 86 8 56Z'],
        'dipped-rounded' => ['Wcięta, okrągły dół', 'M8 6Q50 20 92 6V70C92 96 72 114 50 114C28 114 8 96 8 70Z'],
        'dipped-point' => ['Wcięta, ostry dół', 'M8 6Q50 20 92 6V66L50 116L8 66Z'],
        'dipped-ogee' => ['Wcięta, wcięty dół', 'M8 6Q50 20 92 6V58C92 84 60 94 50 116C40 94 8 84 8 58Z'],
        'arched-heater' => ['Łukowa, klasyczny dół', 'M8 16Q50 -4 92 16V56C92 86 72 104 50 116C28 104 8 86 8 56Z'],
        'arched-rounded' => ['Łukowa, okrągły dół', 'M8 16Q50 -4 92 16V70C92 96 72 114 50 114C28 114 8 96 8 70Z'],
        'arched-point' => ['Łukowa, ostry dół', 'M8 16Q50 -4 92 16V66L50 116L8 66Z'],
        'arched-ogee' => ['Łukowa, wcięty dół', 'M8 16Q50 -4 92 16V58C92 84 60 94 50 116C40 94 8 84 8 58Z'],
        'notched-heater' => ['Z wcięciami, klasyczny dół', 'M8 18Q20 18 20 6H80Q80 18 92 18V56C92 86 72 104 50 116C28 104 8 86 8 56Z'],
        'notched-rounded' => ['Z wcięciami, okrągły dół', 'M8 18Q20 18 20 6H80Q80 18 92 18V70C92 96 72 114 50 114C28 114 8 96 8 70Z'],
        'notched-point' => ['Z wcięciami, ostry dół', 'M8 18Q20 18 20 6H80Q80 18 92 18V66L50 116L8 66Z'],
        'notched-ogee' => ['Z wcięciami, wcięty dół', 'M8 18Q20 18 20 6H80Q80 18 92 18V58C92 84 60 94 50 116C40 94 8 84 8 58Z'],
        'peaked-heater' => ['Ze szczytem, klasyczny dół', 'M8 16L50 4L92 16V56C92 86 72 104 50 116C28 104 8 86 8 56Z'],
        'peaked-rounded' => ['Ze szczytem, okrągły dół', 'M8 16L50 4L92 16V70C92 96 72 114 50 114C28 114 8 96 8 70Z'],
        'peaked-point' => ['Ze szczytem, ostry dół', 'M8 16L50 4L92 16V66L50 116L8 66Z'],
        'peaked-ogee' => ['Ze szczytem, wcięty dół', 'M8 16L50 4L92 16V58C92 84 60 94 50 116C40 94 8 84 8 58Z'],
        'eared-heater' => ['Z uszami, klasyczny dół', 'M8 4Q30 16 50 10Q70 16 92 4V56C92 86 72 104 50 116C28 104 8 86 8 56Z'],
        'eared-rounded' => ['Z uszami, okrągły dół', 'M8 4Q30 16 50 10Q70 16 92 4V70C92 96 72 114 50 114C28 114 8 96 8 70Z'],
        'eared-point' => ['Z uszami, ostry dół', 'M8 4Q30 16 50 10Q70 16 92 4V66L50 116L8 66Z'],
        'eared-ogee' => ['Z uszami, wcięty dół', 'M8 4Q30 16 50 10Q70 16 92 4V58C92 84 60 94 50 116C40 94 8 84 8 58Z'],
        'stepped-heater' => ['Schodkowa, klasyczny dół', 'M8 20H22V6H78V20H92V56C92 86 72 104 50 116C28 104 8 86 8 56Z'],
        'stepped-rounded' => ['Schodkowa, okrągły dół', 'M8 20H22V6H78V20H92V70C92 96 72 114 50 114C28 114 8 96 8 70Z'],
        'stepped-point' => ['Schodkowa, ostry dół', 'M8 20H22V6H78V20H92V66L50 116L8 66Z'],
        'stepped-ogee' => ['Schodkowa, wcięty dół', 'M8 20H22V6H78V20H92V58C92 84 60 94 50 116C40 94 8 84 8 58Z'],
        'chamfer-heater' => ['Ścięta, klasyczny dół', 'M8 18L18 6H82L92 18V56C92 86 72 104 50 116C28 104 8 86 8 56Z'],
        'chamfer-rounded' => ['Ścięta, okrągły dół', 'M8 18L18 6H82L92 18V70C92 96 72 114 50 114C28 114 8 96 8 70Z'],
        'chamfer-point' => ['Ścięta, ostry dół', 'M8 18L18 6H82L92 18V66L50 116L8 66Z'],
        'chamfer-ogee' => ['Ścięta, wcięty dół', 'M8 18L18 6H82L92 18V58C92 84 60 94 50 116C40 94 8 84 8 58Z'],
        'round-heater' => ['Zaokrąglona, klasyczny dół', 'M8 20Q8 6 22 6H78Q92 6 92 20V56C92 86 72 104 50 116C28 104 8 86 8 56Z'],
        'round-rounded' => ['Zaokrąglona, okrągły dół', 'M8 20Q8 6 22 6H78Q92 6 92 20V70C92 96 72 114 50 114C28 114 8 96 8 70Z'],
        'round-point' => ['Zaokrąglona, ostry dół', 'M8 20Q8 6 22 6H78Q92 6 92 20V66L50 116L8 66Z'],
        'round-ogee' => ['Zaokrąglona, wcięty dół', 'M8 20Q8 6 22 6H78Q92 6 92 20V58C92 84 60 94 50 116C40 94 8 84 8 58Z'],
        'vnotch-heater' => ['Z klinem, klasyczny dół', 'M8 8H40L50 18L60 8H92V56C92 86 72 104 50 116C28 104 8 86 8 56Z'],
        'vnotch-rounded' => ['Z klinem, okrągły dół', 'M8 8H40L50 18L60 8H92V70C92 96 72 114 50 114C28 114 8 96 8 70Z'],
        'vnotch-point' => ['Z klinem, ostry dół', 'M8 8H40L50 18L60 8H92V66L50 116L8 66Z'],
        'vnotch-ogee' => ['Z klinem, wcięty dół', 'M8 8H40L50 18L60 8H92V58C92 84 60 94 50 116C40 94 8 84 8 58Z'],
        'tab-heater' => ['Z występem, klasyczny dół', 'M8 14H32V4H68V14H92V56C92 86 72 104 50 116C28 104 8 86 8 56Z'],
        'tab-rounded' => ['Z występem, okrągły dół', 'M8 14H32V4H68V14H92V70C92 96 72 114 50 114C28 114 8 96 8 70Z'],
        'tab-point' => ['Z występem, ostry dół', 'M8 14H32V4H68V14H92V66L50 116L8 66Z'],
        'tab-ogee' => ['Z występem, wcięty dół', 'M8 14H32V4H68V14H92V58C92 84 60 94 50 116C40 94 8 84 8 58Z'],
        'scallop-heater' => ['Z łukami w rogach, klasyczny dół', 'M8 22A14 14 0 0 0 22 8H78A14 14 0 0 0 92 22V56C92 86 72 104 50 116C28 104 8 86 8 56Z'],
        'scallop-rounded' => ['Z łukami w rogach, okrągły dół', 'M8 22A14 14 0 0 0 22 8H78A14 14 0 0 0 92 22V70C92 96 72 114 50 114C28 114 8 96 8 70Z'],
        'scallop-point' => ['Z łukami w rogach, ostry dół', 'M8 22A14 14 0 0 0 22 8H78A14 14 0 0 0 92 22V66L50 116L8 66Z'],
        'scallop-ogee' => ['Z łukami w rogach, wcięty dół', 'M8 22A14 14 0 0 0 22 8H78A14 14 0 0 0 92 22V58C92 84 60 94 50 116C40 94 8 84 8 58Z'],
        'bump-heater' => ['Z garbem, klasyczny dół', 'M8 12H32Q34 2 50 2Q66 2 68 12H92V56C92 86 72 104 50 116C28 104 8 86 8 56Z'],
        'bump-rounded' => ['Z garbem, okrągły dół', 'M8 12H32Q34 2 50 2Q66 2 68 12H92V70C92 96 72 114 50 114C28 114 8 96 8 70Z'],
        'bump-point' => ['Z garbem, ostry dół', 'M8 12H32Q34 2 50 2Q66 2 68 12H92V66L50 116L8 66Z'],
        'bump-ogee' => ['Z garbem, wcięty dół', 'M8 12H32Q34 2 50 2Q66 2 68 12H92V58C92 84 60 94 50 116C40 94 8 84 8 58Z'],
        'ogee-heater' => ['Z czubkiem, klasyczny dół', 'M8 12Q34 12 50 2Q66 12 92 12V56C92 86 72 104 50 116C28 104 8 86 8 56Z'],
        'ogee-rounded' => ['Z czubkiem, okrągły dół', 'M8 12Q34 12 50 2Q66 12 92 12V70C92 96 72 114 50 114C28 114 8 96 8 70Z'],
        'ogee-point' => ['Z czubkiem, ostry dół', 'M8 12Q34 12 50 2Q66 12 92 12V66L50 116L8 66Z'],
        'ogee-ogee' => ['Z czubkiem, wcięty dół', 'M8 12Q34 12 50 2Q66 12 92 12V58C92 84 60 94 50 116C40 94 8 84 8 58Z'],
        'crown-heater' => ['Z koroną, klasyczny dół', 'M8 8H34L40 16L50 4L60 16L66 8H92V56C92 86 72 104 50 116C28 104 8 86 8 56Z'],
        'crown-rounded' => ['Z koroną, okrągły dół', 'M8 8H34L40 16L50 4L60 16L66 8H92V70C92 96 72 114 50 114C28 114 8 96 8 70Z'],
        'crown-point' => ['Z koroną, ostry dół', 'M8 8H34L40 16L50 4L60 16L66 8H92V66L50 116L8 66Z'],
        'crown-ogee' => ['Z koroną, wcięty dół', 'M8 8H34L40 16L50 4L60 16L66 8H92V58C92 84 60 94 50 116C40 94 8 84 8 58Z'],
        'french' => ['Francuska', 'M8 8H92V90Q92 104 78 104H62Q52 104 50 116Q48 104 38 104H22Q8 104 8 90Z'],
        'badge' => ['Prostokątna', 'M8 8H92V98Q92 110 80 110H20Q8 110 8 98Z'],
        'spade' => ['Wysmukła', 'M8 6H92C92 44 84 84 50 116C16 84 8 44 8 6Z'],
        'bulged' => ['Wypukła', 'M14 8H86C97 32 96 62 86 84C77 100 64 110 50 116C36 110 23 100 14 84C4 62 3 32 14 8Z'],
        'waist' => ['Z talią', 'M10 8H90C84 30 84 44 92 60C92 88 70 104 50 116C30 104 8 88 8 60C16 44 16 30 10 8Z'],
        'police' => ['Odznaka', 'M14 6Q30 14 50 4Q70 14 86 6L94 20Q86 34 92 50C96 80 74 102 50 116C26 102 4 80 8 50Q14 34 6 20Z'],
        'police-lobed' => ['Odznaka z płatkami', 'M16 8Q32 14 50 6Q68 14 84 8L92 22Q86 34 92 46Q98 64 86 80Q80 92 66 98Q58 102 56 112Q50 108 44 112Q42 102 34 98Q20 92 14 80Q2 64 8 46Q14 34 8 22Z'],
        'taper' => ['Zwężana', 'M8 8H92L84 88L50 116L16 88Z'],
        'taper-tab' => ['Zwężana z występem', 'M30 4H70V10H90L84 90L50 116L16 90L10 10H30Z'],
        'flared' => ['Rozłożysta', 'M4 6H96C90 20 90 40 92 56C92 86 72 104 50 116C28 104 8 86 8 56C10 40 10 20 4 6Z'],
        'shouldered' => ['Z ramionami', 'M50 4L86 16Q96 26 92 40V60C92 86 72 104 50 116C28 104 8 86 8 60V40Q4 26 14 16Z'],
        'lobed' => ['Z płatkami u dołu', 'M8 8H92V70C92 92 80 104 64 104Q54 104 50 114Q46 104 36 104C20 104 8 92 8 70Z'],
        'circle' => ['Koło', 'M50 12A48 48 0 1 1 49.99 12Z'],
        'oval' => ['Owal', 'M50 4C78 4 94 30 94 60C94 90 78 116 50 116C22 116 6 90 6 60C6 30 22 4 50 4Z'],
    ];

    /** Kształt herbu bota: klasyczna tarcza (wszystkie boty mają ten sam, szary herb). */
    public const BOT_SHAPE = 'M8 8H92V56C92 86 72 104 50 116C28 104 8 86 8 56Z';

    /** Podziały pola: fragmenty SVG w kolorze drugim ({c}), przycinane do kształtu tarczy. */
    public const DIVISIONS = [
        'plain' => ['Jednolite', ''],
        'pale' => ['Pół na pół pionowo', '<rect x="50" y="0" width="50" height="120" fill="{c}"/>'],
        'fess' => ['Pół na pół poziomo', '<rect x="0" y="60" width="100" height="60" fill="{c}"/>'],
        'bend' => ['Pół na pół skośnie', '<polygon points="0,0 100,120 0,120" fill="{c}"/>'],
        'quarterly' => ['Ćwiartki', '<rect x="50" y="0" width="50" height="60" fill="{c}"/><rect x="0" y="60" width="50" height="60" fill="{c}"/>'],
        'chief' => ['Głowica', '<rect x="0" y="0" width="100" height="36" fill="{c}"/>'],
        'cross' => ['Krzyż', '<rect x="40" y="0" width="20" height="120" fill="{c}"/><rect x="0" y="44" width="100" height="20" fill="{c}"/>'],
        'saltire' => ['Krzyż ukośny', '<polygon points="0,0 14,0 100,106 100,120 86,120 0,14" fill="{c}"/><polygon points="100,0 100,14 14,120 0,120 0,106 86,0" fill="{c}"/>'],
        'checky' => ['Krata', '<path d="M0.0 24.0h25.0v24.0h-25.0zM0.0 72.0h25.0v24.0h-25.0zM25.0 0.0h25.0v24.0h-25.0zM25.0 48.0h25.0v24.0h-25.0zM25.0 96.0h25.0v24.0h-25.0zM50.0 24.0h25.0v24.0h-25.0zM50.0 72.0h25.0v24.0h-25.0zM75.0 0.0h25.0v24.0h-25.0zM75.0 48.0h25.0v24.0h-25.0zM75.0 96.0h25.0v24.0h-25.0z" fill="{c}"/>'],
        'checky-small' => ['Drobna krata', '<path d="M0.0 12.0h12.5v12.0h-12.5zM0.0 36.0h12.5v12.0h-12.5zM0.0 60.0h12.5v12.0h-12.5zM0.0 84.0h12.5v12.0h-12.5zM0.0 108.0h12.5v12.0h-12.5zM12.5 0.0h12.5v12.0h-12.5zM12.5 24.0h12.5v12.0h-12.5zM12.5 48.0h12.5v12.0h-12.5zM12.5 72.0h12.5v12.0h-12.5zM12.5 96.0h12.5v12.0h-12.5zM25.0 12.0h12.5v12.0h-12.5zM25.0 36.0h12.5v12.0h-12.5zM25.0 60.0h12.5v12.0h-12.5zM25.0 84.0h12.5v12.0h-12.5zM25.0 108.0h12.5v12.0h-12.5zM37.5 0.0h12.5v12.0h-12.5zM37.5 24.0h12.5v12.0h-12.5zM37.5 48.0h12.5v12.0h-12.5zM37.5 72.0h12.5v12.0h-12.5zM37.5 96.0h12.5v12.0h-12.5zM50.0 12.0h12.5v12.0h-12.5zM50.0 36.0h12.5v12.0h-12.5zM50.0 60.0h12.5v12.0h-12.5zM50.0 84.0h12.5v12.0h-12.5zM50.0 108.0h12.5v12.0h-12.5zM62.5 0.0h12.5v12.0h-12.5zM62.5 24.0h12.5v12.0h-12.5zM62.5 48.0h12.5v12.0h-12.5zM62.5 72.0h12.5v12.0h-12.5zM62.5 96.0h12.5v12.0h-12.5zM75.0 12.0h12.5v12.0h-12.5zM75.0 36.0h12.5v12.0h-12.5zM75.0 60.0h12.5v12.0h-12.5zM75.0 84.0h12.5v12.0h-12.5zM75.0 108.0h12.5v12.0h-12.5zM87.5 0.0h12.5v12.0h-12.5zM87.5 24.0h12.5v12.0h-12.5zM87.5 48.0h12.5v12.0h-12.5zM87.5 72.0h12.5v12.0h-12.5zM87.5 96.0h12.5v12.0h-12.5z" fill="{c}"/>'],
        'stripes' => ['Pasy pionowe', '<rect x="20.0" y="0" width="20.0" height="120" fill="{c}"/><rect x="60.0" y="0" width="20.0" height="120" fill="{c}"/>'],
        'stripes-thin' => ['Wąskie pasy pionowe', '<rect x="11.11" y="0" width="11.11" height="120" fill="{c}"/><rect x="33.33" y="0" width="11.11" height="120" fill="{c}"/><rect x="55.56" y="0" width="11.11" height="120" fill="{c}"/><rect x="77.78" y="0" width="11.11" height="120" fill="{c}"/>'],
        'hoops' => ['Pasy poziome', '<rect x="0" y="24.0" width="100" height="24.0" fill="{c}"/><rect x="0" y="72.0" width="100" height="24.0" fill="{c}"/>'],
        'hoops-thin' => ['Wąskie pasy poziome', '<rect x="0" y="13.33" width="100" height="13.33" fill="{c}"/><rect x="0" y="40.0" width="100" height="13.33" fill="{c}"/><rect x="0" y="66.67" width="100" height="13.33" fill="{c}"/><rect x="0" y="93.33" width="100" height="13.33" fill="{c}"/>'],
        'diagonal' => ['Pasy skośne', '<polygon points="-120,0 -107,0 13,120 0,120" fill="{c}"/><polygon points="-94,0 -81,0 39,120 26,120" fill="{c}"/><polygon points="-68,0 -55,0 65,120 52,120" fill="{c}"/><polygon points="-42,0 -29,0 91,120 78,120" fill="{c}"/><polygon points="-16,0 -3,0 117,120 104,120" fill="{c}"/><polygon points="10,0 23,0 143,120 130,120" fill="{c}"/><polygon points="36,0 49,0 169,120 156,120" fill="{c}"/><polygon points="62,0 75,0 195,120 182,120" fill="{c}"/><polygon points="88,0 101,0 221,120 208,120" fill="{c}"/>'],
        'v-t' => ['Pasy pionowe: cienki', '<rect x="47" y="0" width="6" height="120" fill="{c}"/>'],
        'v-k' => ['Pasy pionowe: gruby', '<rect x="42.5" y="0" width="15" height="120" fill="{c}"/>'],
        'v-tt' => ['Pasy pionowe: 2 cienkie', '<rect x="41.5" y="0" width="6" height="120" fill="{c}"/><rect x="52.5" y="0" width="6" height="120" fill="{c}"/>'],
        'v-kk' => ['Pasy pionowe: 2 grube', '<rect x="32.5" y="0" width="15" height="120" fill="{c}"/><rect x="52.5" y="0" width="15" height="120" fill="{c}"/>'],
        'v-ttt' => ['Pasy pionowe: 3 cienkie', '<rect x="36" y="0" width="6" height="120" fill="{c}"/><rect x="47" y="0" width="6" height="120" fill="{c}"/><rect x="58" y="0" width="6" height="120" fill="{c}"/>'],
        'v-kkk' => ['Pasy pionowe: 3 grube', '<rect x="22.5" y="0" width="15" height="120" fill="{c}"/><rect x="42.5" y="0" width="15" height="120" fill="{c}"/><rect x="62.5" y="0" width="15" height="120" fill="{c}"/>'],
        'v-tkt' => ['Pasy pionowe: cienki, gruby, cienki', '<rect x="31.5" y="0" width="6" height="120" fill="{c}"/><rect x="42.5" y="0" width="15" height="120" fill="{c}"/><rect x="62.5" y="0" width="6" height="120" fill="{c}"/>'],
        'v-ktk' => ['Pasy pionowe: gruby, cienki, gruby', '<rect x="27" y="0" width="15" height="120" fill="{c}"/><rect x="47" y="0" width="6" height="120" fill="{c}"/><rect x="58" y="0" width="15" height="120" fill="{c}"/>'],
        'v-tttt' => ['Pasy pionowe: 4 cienkie', '<rect x="30.5" y="0" width="6" height="120" fill="{c}"/><rect x="41.5" y="0" width="6" height="120" fill="{c}"/><rect x="52.5" y="0" width="6" height="120" fill="{c}"/><rect x="63.5" y="0" width="6" height="120" fill="{c}"/>'],
        'v-kkkk' => ['Pasy pionowe: 4 grube', '<rect x="12.5" y="0" width="15" height="120" fill="{c}"/><rect x="32.5" y="0" width="15" height="120" fill="{c}"/><rect x="52.5" y="0" width="15" height="120" fill="{c}"/><rect x="72.5" y="0" width="15" height="120" fill="{c}"/>'],
        'v-tkkt' => ['Pasy pionowe: cienki, gruby, gruby, cienki', '<rect x="21.5" y="0" width="6" height="120" fill="{c}"/><rect x="32.5" y="0" width="15" height="120" fill="{c}"/><rect x="52.5" y="0" width="15" height="120" fill="{c}"/><rect x="72.5" y="0" width="6" height="120" fill="{c}"/>'],
        'v-kttk' => ['Pasy pionowe: gruby, cienki, cienki, gruby', '<rect x="21.5" y="0" width="15" height="120" fill="{c}"/><rect x="41.5" y="0" width="6" height="120" fill="{c}"/><rect x="52.5" y="0" width="6" height="120" fill="{c}"/><rect x="63.5" y="0" width="15" height="120" fill="{c}"/>'],
        'h-t' => ['Pasy poziome: cienki', '<rect x="0" y="51" width="100" height="6" fill="{c}"/>'],
        'h-k' => ['Pasy poziome: gruby', '<rect x="0" y="46.5" width="100" height="15" fill="{c}"/>'],
        'h-tt' => ['Pasy poziome: 2 cienkie', '<rect x="0" y="45.5" width="100" height="6" fill="{c}"/><rect x="0" y="56.5" width="100" height="6" fill="{c}"/>'],
        'h-kk' => ['Pasy poziome: 2 grube', '<rect x="0" y="36.5" width="100" height="15" fill="{c}"/><rect x="0" y="56.5" width="100" height="15" fill="{c}"/>'],
        'h-ttt' => ['Pasy poziome: 3 cienkie', '<rect x="0" y="40" width="100" height="6" fill="{c}"/><rect x="0" y="51" width="100" height="6" fill="{c}"/><rect x="0" y="62" width="100" height="6" fill="{c}"/>'],
        'h-kkk' => ['Pasy poziome: 3 grube', '<rect x="0" y="26.5" width="100" height="15" fill="{c}"/><rect x="0" y="46.5" width="100" height="15" fill="{c}"/><rect x="0" y="66.5" width="100" height="15" fill="{c}"/>'],
        'h-tkt' => ['Pasy poziome: cienki, gruby, cienki', '<rect x="0" y="35.5" width="100" height="6" fill="{c}"/><rect x="0" y="46.5" width="100" height="15" fill="{c}"/><rect x="0" y="66.5" width="100" height="6" fill="{c}"/>'],
        'h-ktk' => ['Pasy poziome: gruby, cienki, gruby', '<rect x="0" y="31" width="100" height="15" fill="{c}"/><rect x="0" y="51" width="100" height="6" fill="{c}"/><rect x="0" y="62" width="100" height="15" fill="{c}"/>'],
        'h-tttt' => ['Pasy poziome: 4 cienkie', '<rect x="0" y="34.5" width="100" height="6" fill="{c}"/><rect x="0" y="45.5" width="100" height="6" fill="{c}"/><rect x="0" y="56.5" width="100" height="6" fill="{c}"/><rect x="0" y="67.5" width="100" height="6" fill="{c}"/>'],
        'h-kkkk' => ['Pasy poziome: 4 grube', '<rect x="0" y="16.5" width="100" height="15" fill="{c}"/><rect x="0" y="36.5" width="100" height="15" fill="{c}"/><rect x="0" y="56.5" width="100" height="15" fill="{c}"/><rect x="0" y="76.5" width="100" height="15" fill="{c}"/>'],
        'h-tkkt' => ['Pasy poziome: cienki, gruby, gruby, cienki', '<rect x="0" y="25.5" width="100" height="6" fill="{c}"/><rect x="0" y="36.5" width="100" height="15" fill="{c}"/><rect x="0" y="56.5" width="100" height="15" fill="{c}"/><rect x="0" y="76.5" width="100" height="6" fill="{c}"/>'],
        'h-kttk' => ['Pasy poziome: gruby, cienki, cienki, gruby', '<rect x="0" y="25.5" width="100" height="15" fill="{c}"/><rect x="0" y="45.5" width="100" height="6" fill="{c}"/><rect x="0" y="56.5" width="100" height="6" fill="{c}"/><rect x="0" y="67.5" width="100" height="15" fill="{c}"/>'],
        'd-t' => ['Pasy skośne: cienki', '<polygon points="-35.5,-43.9 130.9,155.8 135.5,151.9 -30.9,-47.8" fill="{c}"/>'],
        'd-k' => ['Pasy skośne: gruby', '<polygon points="-39,-41.1 127.5,158.7 139,149.1 -27.5,-50.7" fill="{c}"/>'],
        'd-tt' => ['Pasy skośne: 2 cienkie', '<polygon points="-31.3,-47.5 135.1,152.3 139.8,148.4 -26.7,-51.3" fill="{c}"/><polygon points="-39.8,-40.4 126.7,159.3 131.3,155.5 -35.1,-44.3" fill="{c}"/>'],
        'd-kk' => ['Pasy skośne: 2 grube', '<polygon points="-31.3,-47.5 135.1,152.3 146.7,142.7 -19.8,-57.1" fill="{c}"/><polygon points="-46.7,-34.7 119.8,165.1 131.3,155.5 -35.1,-44.3" fill="{c}"/>'],
        'd-ttt' => ['Pasy skośne: 3 cienkie', '<polygon points="-27.1,-51 139.4,148.7 144,144.9 -22.5,-54.8" fill="{c}"/><polygon points="-35.5,-43.9 130.9,155.8 135.5,151.9 -30.9,-47.8" fill="{c}"/><polygon points="-44,-36.9 122.5,162.8 127.1,159 -39.4,-40.7" fill="{c}"/>'],
        'd-kkk' => ['Pasy skośne: 3 grube', '<polygon points="-23.6,-53.9 142.8,145.9 154.4,136.3 -12.1,-63.5" fill="{c}"/><polygon points="-39,-41.1 127.5,158.7 139,149.1 -27.5,-50.7" fill="{c}"/><polygon points="-54.4,-28.3 112.1,171.5 123.6,161.9 -42.8,-37.9" fill="{c}"/>'],
        'd-tkt' => ['Pasy skośne: cienki, gruby, cienki', '<polygon points="-23.6,-53.9 142.8,145.9 147.4,142 -19,-57.7" fill="{c}"/><polygon points="-39,-41.1 127.5,158.7 139,149.1 -27.5,-50.7" fill="{c}"/><polygon points="-47.4,-34 119,165.7 123.6,161.9 -42.8,-37.9" fill="{c}"/>'],
        'd-ktk' => ['Pasy skośne: gruby, cienki, gruby', '<polygon points="-27.1,-51 139.4,148.7 150.9,139.1 -15.6,-60.6" fill="{c}"/><polygon points="-35.5,-43.9 130.9,155.8 135.5,151.9 -30.9,-47.8" fill="{c}"/><polygon points="-50.9,-31.1 115.6,168.6 127.1,159 -39.4,-40.7" fill="{c}"/>'],
        'd-tttt' => ['Pasy skośne: 4 cienkie', '<polygon points="-22.9,-54.5 143.6,145.2 148.2,141.4 -18.2,-58.4" fill="{c}"/><polygon points="-31.3,-47.5 135.1,152.3 139.8,148.4 -26.7,-51.3" fill="{c}"/><polygon points="-39.8,-40.4 126.7,159.3 131.3,155.5 -35.1,-44.3" fill="{c}"/><polygon points="-48.2,-33.4 118.2,166.4 122.9,162.5 -43.6,-37.2" fill="{c}"/>'],
        'd-kkkk' => ['Pasy skośne: 4 grube', '<polygon points="-15.9,-60.3 150.5,139.5 162,129.9 -4.4,-69.9" fill="{c}"/><polygon points="-31.3,-47.5 135.1,152.3 146.7,142.7 -19.8,-57.1" fill="{c}"/><polygon points="-46.7,-34.7 119.8,165.1 131.3,155.5 -35.1,-44.3" fill="{c}"/><polygon points="-62,-21.9 104.4,177.9 115.9,168.3 -50.5,-31.5" fill="{c}"/>'],
        'd-tkkt' => ['Pasy skośne: cienki, gruby, gruby, cienki', '<polygon points="-15.9,-60.3 150.5,139.5 155.1,135.6 -11.3,-64.1" fill="{c}"/><polygon points="-31.3,-47.5 135.1,152.3 146.7,142.7 -19.8,-57.1" fill="{c}"/><polygon points="-46.7,-34.7 119.8,165.1 131.3,155.5 -35.1,-44.3" fill="{c}"/><polygon points="-55.1,-27.6 111.3,172.1 115.9,168.3 -50.5,-31.5" fill="{c}"/>'],
        'd-kttk' => ['Pasy skośne: gruby, cienki, cienki, gruby', '<polygon points="-22.9,-54.5 143.6,145.2 155.1,135.6 -11.3,-64.1" fill="{c}"/><polygon points="-31.3,-47.5 135.1,152.3 139.8,148.4 -26.7,-51.3" fill="{c}"/><polygon points="-39.8,-40.4 126.7,159.3 131.3,155.5 -35.1,-44.3" fill="{c}"/><polygon points="-55.1,-27.6 111.3,172.1 122.9,162.5 -43.6,-37.2" fill="{c}"/>'],
        's-t' => ['Pasy skośne odwrotne: cienki', '<polygon points="135.5,-43.9 -30.9,155.8 -35.5,151.9 130.9,-47.8" fill="{c}"/>'],
        's-k' => ['Pasy skośne odwrotne: gruby', '<polygon points="139,-41.1 -27.5,158.7 -39,149.1 127.5,-50.7" fill="{c}"/>'],
        's-tt' => ['Pasy skośne odwrotne: 2 cienkie', '<polygon points="131.3,-47.5 -35.1,152.3 -39.8,148.4 126.7,-51.3" fill="{c}"/><polygon points="139.8,-40.4 -26.7,159.3 -31.3,155.5 135.1,-44.3" fill="{c}"/>'],
        's-kk' => ['Pasy skośne odwrotne: 2 grube', '<polygon points="131.3,-47.5 -35.1,152.3 -46.7,142.7 119.8,-57.1" fill="{c}"/><polygon points="146.7,-34.7 -19.8,165.1 -31.3,155.5 135.1,-44.3" fill="{c}"/>'],
        's-ttt' => ['Pasy skośne odwrotne: 3 cienkie', '<polygon points="127.1,-51 -39.4,148.7 -44,144.9 122.5,-54.8" fill="{c}"/><polygon points="135.5,-43.9 -30.9,155.8 -35.5,151.9 130.9,-47.8" fill="{c}"/><polygon points="144,-36.9 -22.5,162.8 -27.1,159 139.4,-40.7" fill="{c}"/>'],
        's-kkk' => ['Pasy skośne odwrotne: 3 grube', '<polygon points="123.6,-53.9 -42.8,145.9 -54.4,136.3 112.1,-63.5" fill="{c}"/><polygon points="139,-41.1 -27.5,158.7 -39,149.1 127.5,-50.7" fill="{c}"/><polygon points="154.4,-28.3 -12.1,171.5 -23.6,161.9 142.8,-37.9" fill="{c}"/>'],
        's-tkt' => ['Pasy skośne odwrotne: cienki, gruby, cienki', '<polygon points="123.6,-53.9 -42.8,145.9 -47.4,142 119,-57.7" fill="{c}"/><polygon points="139,-41.1 -27.5,158.7 -39,149.1 127.5,-50.7" fill="{c}"/><polygon points="147.4,-34 -19,165.7 -23.6,161.9 142.8,-37.9" fill="{c}"/>'],
        's-ktk' => ['Pasy skośne odwrotne: gruby, cienki, gruby', '<polygon points="127.1,-51 -39.4,148.7 -50.9,139.1 115.6,-60.6" fill="{c}"/><polygon points="135.5,-43.9 -30.9,155.8 -35.5,151.9 130.9,-47.8" fill="{c}"/><polygon points="150.9,-31.1 -15.6,168.6 -27.1,159 139.4,-40.7" fill="{c}"/>'],
        's-tttt' => ['Pasy skośne odwrotne: 4 cienkie', '<polygon points="122.9,-54.5 -43.6,145.2 -48.2,141.4 118.2,-58.4" fill="{c}"/><polygon points="131.3,-47.5 -35.1,152.3 -39.8,148.4 126.7,-51.3" fill="{c}"/><polygon points="139.8,-40.4 -26.7,159.3 -31.3,155.5 135.1,-44.3" fill="{c}"/><polygon points="148.2,-33.4 -18.2,166.4 -22.9,162.5 143.6,-37.2" fill="{c}"/>'],
        's-kkkk' => ['Pasy skośne odwrotne: 4 grube', '<polygon points="115.9,-60.3 -50.5,139.5 -62,129.9 104.4,-69.9" fill="{c}"/><polygon points="131.3,-47.5 -35.1,152.3 -46.7,142.7 119.8,-57.1" fill="{c}"/><polygon points="146.7,-34.7 -19.8,165.1 -31.3,155.5 135.1,-44.3" fill="{c}"/><polygon points="162,-21.9 -4.4,177.9 -15.9,168.3 150.5,-31.5" fill="{c}"/>'],
        's-tkkt' => ['Pasy skośne odwrotne: cienki, gruby, gruby, cienki', '<polygon points="115.9,-60.3 -50.5,139.5 -55.1,135.6 111.3,-64.1" fill="{c}"/><polygon points="131.3,-47.5 -35.1,152.3 -46.7,142.7 119.8,-57.1" fill="{c}"/><polygon points="146.7,-34.7 -19.8,165.1 -31.3,155.5 135.1,-44.3" fill="{c}"/><polygon points="155.1,-27.6 -11.3,172.1 -15.9,168.3 150.5,-31.5" fill="{c}"/>'],
        's-kttk' => ['Pasy skośne odwrotne: gruby, cienki, cienki, gruby', '<polygon points="122.9,-54.5 -43.6,145.2 -55.1,135.6 111.3,-64.1" fill="{c}"/><polygon points="131.3,-47.5 -35.1,152.3 -39.8,148.4 126.7,-51.3" fill="{c}"/><polygon points="139.8,-40.4 -26.7,159.3 -31.3,155.5 135.1,-44.3" fill="{c}"/><polygon points="155.1,-27.6 -11.3,172.1 -22.9,162.5 143.6,-37.2" fill="{c}"/>'],
        'cu-t' => ['Szewrony: cienki', '<polygon points="0,67.4 50,33.4 100,67.4 100,74.6 50,40.6 0,74.6" fill="{c}"/>'],
        'cu-k' => ['Szewrony: gruby', '<polygon points="0,61.9 50,27.9 100,61.9 100,80.1 50,46.1 0,80.1" fill="{c}"/>'],
        'cu-tt' => ['Szewrony: 2 cienkie', '<polygon points="0,60.7 50,26.7 100,60.7 100,68 50,34 0,68" fill="{c}"/><polygon points="0,74 50,40 100,74 100,81.3 50,47.3 0,81.3" fill="{c}"/>'],
        'cu-kk' => ['Szewrony: 2 grube', '<polygon points="0,49.8 50,15.8 100,49.8 100,68 50,34 0,68" fill="{c}"/><polygon points="0,74 50,40 100,74 100,92.2 50,58.2 0,92.2" fill="{c}"/>'],
        'cu-ttt' => ['Szewrony: 3 cienkie', '<polygon points="0,54.1 50,20.1 100,54.1 100,61.3 50,27.3 0,61.3" fill="{c}"/><polygon points="0,67.4 50,33.4 100,67.4 100,74.6 50,40.6 0,74.6" fill="{c}"/><polygon points="0,80.7 50,46.7 100,80.7 100,87.9 50,53.9 0,87.9" fill="{c}"/>'],
        'cu-kkk' => ['Szewrony: 3 grube', '<polygon points="0,37.7 50,3.7 100,37.7 100,55.9 50,21.9 0,55.9" fill="{c}"/><polygon points="0,61.9 50,27.9 100,61.9 100,80.1 50,46.1 0,80.1" fill="{c}"/><polygon points="0,86.1 50,52.1 100,86.1 100,104.3 50,70.3 0,104.3" fill="{c}"/>'],
        'cu-tkt' => ['Szewrony: cienki, gruby, cienki', '<polygon points="0,48.6 50,14.6 100,48.6 100,55.9 50,21.9 0,55.9" fill="{c}"/><polygon points="0,61.9 50,27.9 100,61.9 100,80.1 50,46.1 0,80.1" fill="{c}"/><polygon points="0,86.1 50,52.1 100,86.1 100,93.4 50,59.4 0,93.4" fill="{c}"/>'],
        'cu-ktk' => ['Szewrony: gruby, cienki, gruby', '<polygon points="0,43.2 50,9.2 100,43.2 100,61.3 50,27.3 0,61.3" fill="{c}"/><polygon points="0,67.4 50,33.4 100,67.4 100,74.6 50,40.6 0,74.6" fill="{c}"/><polygon points="0,80.7 50,46.7 100,80.7 100,98.8 50,64.8 0,98.8" fill="{c}"/>'],
        'cu-tttt' => ['Szewrony: 4 cienkie', '<polygon points="0,47.4 50,13.4 100,47.4 100,54.7 50,20.7 0,54.7" fill="{c}"/><polygon points="0,60.7 50,26.7 100,60.7 100,68 50,34 0,68" fill="{c}"/><polygon points="0,74 50,40 100,74 100,81.3 50,47.3 0,81.3" fill="{c}"/><polygon points="0,87.3 50,53.3 100,87.3 100,94.6 50,60.6 0,94.6" fill="{c}"/>'],
        'cu-kkkk' => ['Szewrony: 4 grube', '<polygon points="0,25.7 50,-8.3 100,25.7 100,43.8 50,9.8 0,43.8" fill="{c}"/><polygon points="0,49.8 50,15.8 100,49.8 100,68 50,34 0,68" fill="{c}"/><polygon points="0,74 50,40 100,74 100,92.2 50,58.2 0,92.2" fill="{c}"/><polygon points="0,98.2 50,64.2 100,98.2 100,116.3 50,82.3 0,116.3" fill="{c}"/>'],
        'cu-tkkt' => ['Szewrony: cienki, gruby, gruby, cienki', '<polygon points="0,36.5 50,2.5 100,36.5 100,43.8 50,9.8 0,43.8" fill="{c}"/><polygon points="0,49.8 50,15.8 100,49.8 100,68 50,34 0,68" fill="{c}"/><polygon points="0,74 50,40 100,74 100,92.2 50,58.2 0,92.2" fill="{c}"/><polygon points="0,98.2 50,64.2 100,98.2 100,105.5 50,71.5 0,105.5" fill="{c}"/>'],
        'cu-kttk' => ['Szewrony: gruby, cienki, cienki, gruby', '<polygon points="0,36.5 50,2.5 100,36.5 100,54.7 50,20.7 0,54.7" fill="{c}"/><polygon points="0,60.7 50,26.7 100,60.7 100,68 50,34 0,68" fill="{c}"/><polygon points="0,74 50,40 100,74 100,81.3 50,47.3 0,81.3" fill="{c}"/><polygon points="0,87.3 50,53.3 100,87.3 100,105.5 50,71.5 0,105.5" fill="{c}"/>'],
        'cd-t' => ['Szewrony w dół: cienki', '<polygon points="0,33.4 50,67.4 100,33.4 100,40.6 50,74.6 0,40.6" fill="{c}"/>'],
        'cd-k' => ['Szewrony w dół: gruby', '<polygon points="0,27.9 50,61.9 100,27.9 100,46.1 50,80.1 0,46.1" fill="{c}"/>'],
        'cd-tt' => ['Szewrony w dół: 2 cienkie', '<polygon points="0,26.7 50,60.7 100,26.7 100,34 50,68 0,34" fill="{c}"/><polygon points="0,40 50,74 100,40 100,47.3 50,81.3 0,47.3" fill="{c}"/>'],
        'cd-kk' => ['Szewrony w dół: 2 grube', '<polygon points="0,15.8 50,49.8 100,15.8 100,34 50,68 0,34" fill="{c}"/><polygon points="0,40 50,74 100,40 100,58.2 50,92.2 0,58.2" fill="{c}"/>'],
        'cd-ttt' => ['Szewrony w dół: 3 cienkie', '<polygon points="0,20.1 50,54.1 100,20.1 100,27.3 50,61.3 0,27.3" fill="{c}"/><polygon points="0,33.4 50,67.4 100,33.4 100,40.6 50,74.6 0,40.6" fill="{c}"/><polygon points="0,46.7 50,80.7 100,46.7 100,53.9 50,87.9 0,53.9" fill="{c}"/>'],
        'cd-kkk' => ['Szewrony w dół: 3 grube', '<polygon points="0,3.7 50,37.7 100,3.7 100,21.9 50,55.9 0,21.9" fill="{c}"/><polygon points="0,27.9 50,61.9 100,27.9 100,46.1 50,80.1 0,46.1" fill="{c}"/><polygon points="0,52.1 50,86.1 100,52.1 100,70.3 50,104.3 0,70.3" fill="{c}"/>'],
        'cd-tkt' => ['Szewrony w dół: cienki, gruby, cienki', '<polygon points="0,14.6 50,48.6 100,14.6 100,21.9 50,55.9 0,21.9" fill="{c}"/><polygon points="0,27.9 50,61.9 100,27.9 100,46.1 50,80.1 0,46.1" fill="{c}"/><polygon points="0,52.1 50,86.1 100,52.1 100,59.4 50,93.4 0,59.4" fill="{c}"/>'],
        'cd-ktk' => ['Szewrony w dół: gruby, cienki, gruby', '<polygon points="0,9.2 50,43.2 100,9.2 100,27.3 50,61.3 0,27.3" fill="{c}"/><polygon points="0,33.4 50,67.4 100,33.4 100,40.6 50,74.6 0,40.6" fill="{c}"/><polygon points="0,46.7 50,80.7 100,46.7 100,64.8 50,98.8 0,64.8" fill="{c}"/>'],
        'cd-tttt' => ['Szewrony w dół: 4 cienkie', '<polygon points="0,13.4 50,47.4 100,13.4 100,20.7 50,54.7 0,20.7" fill="{c}"/><polygon points="0,26.7 50,60.7 100,26.7 100,34 50,68 0,34" fill="{c}"/><polygon points="0,40 50,74 100,40 100,47.3 50,81.3 0,47.3" fill="{c}"/><polygon points="0,53.3 50,87.3 100,53.3 100,60.6 50,94.6 0,60.6" fill="{c}"/>'],
        'cd-kkkk' => ['Szewrony w dół: 4 grube', '<polygon points="0,-8.3 50,25.7 100,-8.3 100,9.8 50,43.8 0,9.8" fill="{c}"/><polygon points="0,15.8 50,49.8 100,15.8 100,34 50,68 0,34" fill="{c}"/><polygon points="0,40 50,74 100,40 100,58.2 50,92.2 0,58.2" fill="{c}"/><polygon points="0,64.2 50,98.2 100,64.2 100,82.3 50,116.3 0,82.3" fill="{c}"/>'],
        'cd-tkkt' => ['Szewrony w dół: cienki, gruby, gruby, cienki', '<polygon points="0,2.5 50,36.5 100,2.5 100,9.8 50,43.8 0,9.8" fill="{c}"/><polygon points="0,15.8 50,49.8 100,15.8 100,34 50,68 0,34" fill="{c}"/><polygon points="0,40 50,74 100,40 100,58.2 50,92.2 0,58.2" fill="{c}"/><polygon points="0,64.2 50,98.2 100,64.2 100,71.5 50,105.5 0,71.5" fill="{c}"/>'],
        'cd-kttk' => ['Szewrony w dół: gruby, cienki, cienki, gruby', '<polygon points="0,2.5 50,36.5 100,2.5 100,20.7 50,54.7 0,20.7" fill="{c}"/><polygon points="0,26.7 50,60.7 100,26.7 100,34 50,68 0,34" fill="{c}"/><polygon points="0,40 50,74 100,40 100,47.3 50,81.3 0,47.3" fill="{c}"/><polygon points="0,53.3 50,87.3 100,53.3 100,71.5 50,105.5 0,71.5" fill="{c}"/>'],
    ];

    /** Czy rysować symbole w środku herbu: na razie nie (09.12.2026, decyzja, czy w ogóle będą). Dane zostają. */
    public static function symbols(): bool
    {
        return false;
    }

    /** Symbole w polu 24 × 24 (fill-rule evenodd: dziury przebijają symbol do pola). */
    public const SYMBOLS = [
        'ball' => ['Piłka', 'M12 2a10 10 0 1 1 0 20a10 10 0 1 1 0-20zM12 7.2l-4.6 3.3 1.8 5.4h5.6l1.8-5.4z'],
        'star' => ['Gwiazda', 'M12 1.5l3.1 6.6 7.2.8-5.4 4.9 1.5 7.1L12 17.3l-6.4 3.6 1.5-7.1L1.7 8.9l7.2-.8z'],
        'stars' => ['Trzy gwiazdy', 'M4.5 9l1 2.2 2.4.3-1.8 1.6.5 2.4-2.1-1.2-2.1 1.2.5-2.4L1.1 11.5l2.4-.3zM12 5l1.3 2.8 3 .3-2.3 2.1.7 3L12 11.7l-2.7 1.5.7-3-2.3-2.1 3-.3zM19.5 9l1 2.2 2.4.3-1.8 1.6.5 2.4-2.1-1.2-2.1 1.2.5-2.4-1.8-1.6 2.4-.3z'],
        'crown' => ['Korona', 'M2 7l5 4 5-7 5 7 5-4-2 11H4zM4 19.5h16V22H4z'],
        'bolt' => ['Błyskawica', 'M14 1L3 14h7l-2 9 11-14h-7z'],
        'anchor' => ['Kotwica', 'M12 1.5a3 3 0 1 1 0 6a3 3 0 1 1 0-6zM12 3.5a1 1 0 1 0 0 2a1 1 0 1 0 0-2zM11 7.5h2v12.3c3-.4 5.4-2.6 6-5.3h-2l3.5-4 3 4h-2.4c-.8 4.4-4.6 7.5-9.1 7.5S3.7 18.9 2.9 14.5H.5l3-4 3.5 4H5c.6 2.7 3 4.9 6 5.3z'],
        'castle' => ['Zamek', 'M2 4h4v3h2V4h3v3h2V4h3v3h2V4h4v18h-8v-6a2 2 0 0 0-4 0v6H2z'],
        'tower' => ['Wieża', 'M6 2h3v3h2V2h2v3h2V2h3v6l-2 2v12H8V10L6 8zM11 13v4h2v-4z'],
        'tree' => ['Świerk', 'M12 1l6 7h-3l5 6h-3l4 5H3l4-5H4l5-6H6zM10.5 19h3v4h-3z'],
        'wheat' => ['Kłos', 'M11.2 4h1.6v19h-1.6zM12 1c1.6 1.5 1.6 3.5 0 5c-1.6-1.5-1.6-3.5 0-5zM12 7c3 0 4.5 1.5 4.5 3.5c-2.6 0-4.5-1-4.5-3.5zM12 7c-3 0-4.5 1.5-4.5 3.5c2.6 0 4.5-1 4.5-3.5zM12 12c3 0 4.5 1.5 4.5 3.5c-2.6 0-4.5-1-4.5-3.5zM12 12c-3 0-4.5 1.5-4.5 3.5c2.6 0 4.5-1 4.5-3.5z'],
        'hammer' => ['Młot', 'M3 3h11l3 3v4h-4V8H8v4H3zM9 9h3v14H9z'],
        'key' => ['Klucz', 'M7 2a5 5 0 1 1 0 10a5 5 0 1 1 0-10zM7 5a2 2 0 1 0 0 4a2 2 0 1 0 0-4zM11 7.5h12v3h-2v3h-3v-3h-2v2h-3v-2h-2z'],
        'sword' => ['Miecz', 'M11 1h2l1 3v11h-4V4zM6 15h12v2.5H6zM10.8 17.5h2.4V21h-2.4zM10 21h4v2h-4z'],
        'swords' => ['Skrzyżowane miecze', 'M3 2l11 11-1.5 1.5L1.5 3.5V2zM21 2v1.5L10 14.5 8.5 13 19.5 2zM5 14l5 5-1.5 1.5-1.5-1.5-3 3-1.5-1.5 3-3L4 17zM19 14l1.5 1.5-1.5 1.5 3 3-1.5 1.5-3-3-1.5 1.5L14 19z'],
        'horseshoe' => ['Podkowa', 'M4 3h4v8a4 4 0 0 0 8 0V3h4v8a8 8 0 0 1-16 0zM4 3v3h4V3zM16 3v3h4V3z'],
        'moon' => ['Półksiężyc', 'M15 2a10 10 0 1 0 7 17A8 8 0 1 1 15 2z'],
        'sun' => ['Słońce', 'M12 7a5 5 0 1 1 0 10a5 5 0 1 1 0-10zM11 0h2v4h-2zM11 20h2v4h-2zM0 11h4v2H0zM20 11h4v2h-4zM3.5 4.9l1.4-1.4 2.8 2.8-1.4 1.4zM16.3 17.7l1.4-1.4 2.8 2.8-1.4 1.4zM3.5 19.1l2.8-2.8 1.4 1.4-2.8 2.8zM16.3 6.3l2.8-2.8 1.4 1.4-2.8 2.8z'],
        'flame' => ['Płomień', 'M12 1c1 4 6 6 6 12a6 6 0 0 1-12 0c0-3 1.5-4.5 3-6c0 2 1 3 2 3c0-3-1-5 1-9z'],
        'heart' => ['Serce', 'M12 21L3.5 12.5A5 5 0 0 1 12 5.5a5 5 0 0 1 8.5 7z'],
        'diamond' => ['Romb', 'M12 1l9 11-9 11-9-11z'],
        'arrow' => ['Strzała', 'M12 1l9 10h-6v12H9V11H3z'],
        'mountain' => ['Góry', 'M8 5l7 12 2-3 6 9H1z'],
        'wave' => ['Fale', 'M1 8c3-3 5-3 7.3 0s4.4 3 7.3 0 5-3 7.4 0v4c-2.4-3-4.5-3-7.4 0s-4.9 3-7.3 0S4 9 1 12zM1 15c3-3 5-3 7.3 0s4.4 3 7.3 0 5-3 7.4 0v4c-2.4-3-4.5-3-7.4 0s-4.9 3-7.3 0S4 16 1 19z'],
        'gear' => ['Koło zębate', 'M10 1h4l.6 3 2.4 1 2.6-1.7 2.8 2.8L20.7 8.7l1 2.4 3 .6v4l-3 .6-1 2.4 1.7 2.6-2.8 2.8-2.6-1.7-2.4 1-.6 3h-4l-.6-3-2.4-1-2.6 1.7-2.8-2.8 1.7-2.6-1-2.4-3-.6v-4l3-.6 1-2.4L1.5 6.1l2.8-2.8L6.9 5l2.4-1zM12 8a4 4 0 1 0 0 8a4 4 0 1 0 0-8z'],
        'drop' => ['Kropla', 'M12 1c4 6 7 9.5 7 14a7 7 0 0 1-14 0c0-4.5 3-8 7-14z'],
        'leaf' => ['Liść', 'M21 2C9 2 3 8 3 16c0 2 .5 3.5 1.5 5l1.5-1.5C9 13 13 9 18 7c-4 3-8 7-10 13 1 .5 2 .7 3 .7 8 0 11-9 10-18.7z'],
        'shield' => ['Tarczka', 'M12 1l9 3v7c0 6-4 10-9 12-5-2-9-6-9-12V4z'],
        'cross' => ['Krzyż kawalerski', 'M9 1h6l-1 6.5 6.5-1v6.5l-6.5-1 1 8H9l1-8-6.5 1V6.5l6.5 1z'],
        'wings' => ['Skrzydła', 'M11 8C8 3 3 3 1 4c2 1 3 2 3 3-1 0-2 0-3 1 2 1 3 1.5 3 2.5-1 .5-2 1-2.5 2 3 1 6 0 8-2zM13 8c3-5 8-5 10-4-2 1-3 2-3 3 1 0 2 0 3 1-2 1-3 1.5-3 2.5 1 .5 2 1 2.5 2-3 1-6 0-8-2zM10 11h4l-1 8h-2z'],
        'fish' => ['Ryba', 'M2 12c3-5 8-7 13-5l7-4-2 9 2 9-7-4c-5 2-10 0-13-5zM8 10.5a1.5 1.5 0 1 0 0 3a1.5 1.5 0 1 0 0-3z'],
    ];

    /** Symbol herbu bota (czip). */
    public const BOT_SYMBOL = 'M7 7h10v10H7zM9 9v6h6V9zM9 2h1.6v4H9zM13.4 2H15v4h-1.6zM9 18h1.6v4H9zM13.4 18H15v4h-1.6zM2 9h4v1.6H2zM2 13.4h4V15H2zM18 9h4v1.6h-4zM18 13.4h4V15h-4z';

    /** Elementy herbu (do porównań i zapisu). */
    public const PARTS = ['shape', 'division', 'primary', 'secondary', 'border', 'symbol', 'ink'];

    /**
     * SVG herbu. $spec: shape, division, primary, secondary, border, symbol, ink (klucze stałych powyżej) albo bot = true
     * z primary (tło), border i ink (czip). $detail = false: bez symbolu (małe rozmiary).
     *
     * @param  array<string, mixed>  $spec
     */
    public static function svg(array $spec, int $size = 48, bool $detail = true, string $title = ''): string
    {
        $color = fn (string $part, string $fallback) => self::COLORS[(string) ($spec[$part] ?? '')][1] ?? $fallback;
        $id = 'c'.substr(md5(json_encode($spec).$size.($detail ? 1 : 0)), 0, 10);
        $label = $title !== '' ? '<title>'.htmlspecialchars($title, ENT_QUOTES).'</title>' : '';
        $height = (int) round($size * 1.2);
        $open = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 120" width="'.$size.'" height="'.$height.'" role="img" class="crest">'.$label;

        if (! empty($spec['bot'])) {
            $shape = self::BOT_SHAPE;

            return $open
                .'<path d="'.$shape.'" fill="'.$color('primary', '#facc15').'" stroke="'.$color('border', '#0b2f74').'" stroke-width="6"/>'
                .'<g transform="translate(28 30) scale(1.85)"><path d="'.self::BOT_SYMBOL.'" fill="'.$color('ink', '#0b2f74').'" fill-rule="evenodd"/></g>'
                .'</svg>';
        }

        $shape = self::SHAPES[(string) ($spec['shape'] ?? '')][1] ?? self::SHAPES['flat-heater'][1];
        $division = str_replace('{c}', $color('secondary', '#ffffff'), self::DIVISIONS[(string) ($spec['division'] ?? '')][1] ?? '');
        $symbol = $detail && self::symbols() ? (self::SYMBOLS[(string) ($spec['symbol'] ?? '')][1] ?? null) : null;
        $border = $color('border', '#ffffff');

        $svg = $open
            .'<defs><clipPath id="'.$id.'"><path d="'.$shape.'"/></clipPath></defs>'
            .'<g clip-path="url(#'.$id.')"><rect width="100" height="120" fill="'.$color('primary', '#0b2f74').'"/>'.$division.'</g>';
        if ($symbol !== null) {
            // Symbol na środku z obwódką w kolorze obramowania, żeby był czytelny na każdym podziale.
            $svg .= '<g transform="translate(18.8 28.8) scale(2.6)"><path d="'.$symbol.'" fill="'.$color('ink', '#ffffff').'" fill-rule="evenodd" stroke="'.$border.'" stroke-width="0.9" paint-order="stroke"/></g>';
        }

        return $svg.'<path d="'.$shape.'" fill="none" stroke="'.$border.'" stroke-width="6" stroke-linejoin="round"/></svg>';
    }
}
