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
        'stripes' => ['Pasy pionowe', '<rect x="20.0" y="0" width="20.0" height="120" fill="{c}"/><rect x="60.0" y="0" width="20.0" height="120" fill="{c}"/>'],
        'stripes-thin' => ['Wąskie pasy pionowe', '<rect x="11.11" y="0" width="11.11" height="120" fill="{c}"/><rect x="33.33" y="0" width="11.11" height="120" fill="{c}"/><rect x="55.56" y="0" width="11.11" height="120" fill="{c}"/><rect x="77.78" y="0" width="11.11" height="120" fill="{c}"/>'],
        'hoops' => ['Pasy poziome', '<rect x="0" y="24.0" width="100" height="24.0" fill="{c}"/><rect x="0" y="72.0" width="100" height="24.0" fill="{c}"/>'],
        'hoops-thin' => ['Wąskie pasy poziome', '<rect x="0" y="13.33" width="100" height="13.33" fill="{c}"/><rect x="0" y="40.0" width="100" height="13.33" fill="{c}"/><rect x="0" y="66.67" width="100" height="13.33" fill="{c}"/><rect x="0" y="93.33" width="100" height="13.33" fill="{c}"/>'],
        'diagonal' => ['Pasy skośne', '<polygon points="-120,0 -107,0 13,120 0,120" fill="{c}"/><polygon points="-94,0 -81,0 39,120 26,120" fill="{c}"/><polygon points="-68,0 -55,0 65,120 52,120" fill="{c}"/><polygon points="-42,0 -29,0 91,120 78,120" fill="{c}"/><polygon points="-16,0 -3,0 117,120 104,120" fill="{c}"/><polygon points="10,0 23,0 143,120 130,120" fill="{c}"/><polygon points="36,0 49,0 169,120 156,120" fill="{c}"/><polygon points="62,0 75,0 195,120 182,120" fill="{c}"/><polygon points="88,0 101,0 221,120 208,120" fill="{c}"/>'],
        'band' => ['Jeden pas pionowy', '<rect x="36" y="0" width="28" height="120" fill="{c}"/>'],
        'belt' => ['Jeden pas poziomy', '<rect x="0" y="46" width="100" height="28" fill="{c}"/>'],
        'sash' => ['Jeden pas skośny', '<polygon points="-10,10 10,-10 110,110 90,130" fill="{c}"/>'],
        'chief' => ['Głowica', '<rect x="0" y="0" width="100" height="36" fill="{c}"/>'],
        'checky' => ['Krata', '<path d="M0.0 24.0h25.0v24.0h-25.0zM0.0 72.0h25.0v24.0h-25.0zM25.0 0.0h25.0v24.0h-25.0zM25.0 48.0h25.0v24.0h-25.0zM25.0 96.0h25.0v24.0h-25.0zM50.0 24.0h25.0v24.0h-25.0zM50.0 72.0h25.0v24.0h-25.0zM75.0 0.0h25.0v24.0h-25.0zM75.0 48.0h25.0v24.0h-25.0zM75.0 96.0h25.0v24.0h-25.0z" fill="{c}"/>'],
        'checky-small' => ['Drobna krata', '<path d="M0.0 12.0h12.5v12.0h-12.5zM0.0 36.0h12.5v12.0h-12.5zM0.0 60.0h12.5v12.0h-12.5zM0.0 84.0h12.5v12.0h-12.5zM0.0 108.0h12.5v12.0h-12.5zM12.5 0.0h12.5v12.0h-12.5zM12.5 24.0h12.5v12.0h-12.5zM12.5 48.0h12.5v12.0h-12.5zM12.5 72.0h12.5v12.0h-12.5zM12.5 96.0h12.5v12.0h-12.5zM25.0 12.0h12.5v12.0h-12.5zM25.0 36.0h12.5v12.0h-12.5zM25.0 60.0h12.5v12.0h-12.5zM25.0 84.0h12.5v12.0h-12.5zM25.0 108.0h12.5v12.0h-12.5zM37.5 0.0h12.5v12.0h-12.5zM37.5 24.0h12.5v12.0h-12.5zM37.5 48.0h12.5v12.0h-12.5zM37.5 72.0h12.5v12.0h-12.5zM37.5 96.0h12.5v12.0h-12.5zM50.0 12.0h12.5v12.0h-12.5zM50.0 36.0h12.5v12.0h-12.5zM50.0 60.0h12.5v12.0h-12.5zM50.0 84.0h12.5v12.0h-12.5zM50.0 108.0h12.5v12.0h-12.5zM62.5 0.0h12.5v12.0h-12.5zM62.5 24.0h12.5v12.0h-12.5zM62.5 48.0h12.5v12.0h-12.5zM62.5 72.0h12.5v12.0h-12.5zM62.5 96.0h12.5v12.0h-12.5zM75.0 12.0h12.5v12.0h-12.5zM75.0 36.0h12.5v12.0h-12.5zM75.0 60.0h12.5v12.0h-12.5zM75.0 84.0h12.5v12.0h-12.5zM75.0 108.0h12.5v12.0h-12.5zM87.5 0.0h12.5v12.0h-12.5zM87.5 24.0h12.5v12.0h-12.5zM87.5 48.0h12.5v12.0h-12.5zM87.5 72.0h12.5v12.0h-12.5zM87.5 96.0h12.5v12.0h-12.5z" fill="{c}"/>'],
        'cross' => ['Krzyż', '<rect x="40" y="0" width="20" height="120" fill="{c}"/><rect x="0" y="44" width="100" height="20" fill="{c}"/>'],
        'chevron' => ['Szewron', '<polygon points="0,80 50,44 100,80 100,102 50,66 0,102" fill="{c}"/>'],
        'v1-thin' => ['Pas pionowy cienki', '<rect x="46" y="0" width="8" height="120" fill="{c}"/>'],
        'v2-thin' => ['2 pasy pionowe cienkie', '<rect x="32" y="0" width="8" height="120" fill="{c}"/><rect x="60" y="0" width="8" height="120" fill="{c}"/>'],
        'v2-thick' => ['2 pasy pionowe grube', '<rect x="21" y="0" width="18" height="120" fill="{c}"/><rect x="61" y="0" width="18" height="120" fill="{c}"/>'],
        'v3-thin' => ['3 pasy pionowe cienkie', '<rect x="22" y="0" width="8" height="120" fill="{c}"/><rect x="46" y="0" width="8" height="120" fill="{c}"/><rect x="70" y="0" width="8" height="120" fill="{c}"/>'],
        'v3-thick' => ['3 pasy pionowe grube', '<rect x="13" y="0" width="18" height="120" fill="{c}"/><rect x="41" y="0" width="18" height="120" fill="{c}"/><rect x="69" y="0" width="18" height="120" fill="{c}"/>'],
        'h1-thin' => ['Pas poziomy cienki', '<rect x="0" y="56" width="100" height="8" fill="{c}"/>'],
        'h2-thin' => ['2 pasy poziome cienkie', '<rect x="0" y="39.9" width="100" height="8" fill="{c}"/><rect x="0" y="72.1" width="100" height="8" fill="{c}"/>'],
        'h2-thick' => ['2 pasy poziome grube', '<rect x="0" y="28" width="100" height="18" fill="{c}"/><rect x="0" y="74" width="100" height="18" fill="{c}"/>'],
        'h3-thin' => ['3 pasy poziome cienkie', '<rect x="0" y="28.4" width="100" height="8" fill="{c}"/><rect x="0" y="56" width="100" height="8" fill="{c}"/><rect x="0" y="83.6" width="100" height="8" fill="{c}"/>'],
        'h3-thick' => ['3 pasy poziome grube', '<rect x="0" y="18.8" width="100" height="18" fill="{c}"/><rect x="0" y="51" width="100" height="18" fill="{c}"/><rect x="0" y="83.2" width="100" height="18" fill="{c}"/>'],
        'd1-thin' => ['Pas skośny cienki', '<polygon points="-29.9,-29.6 123.7,154.7 129.9,149.6 -23.7,-34.7" fill="{c}"/>'],
        'd2-thin' => ['2 pasy skośne cienkie', '<polygon points="-19.1,-38.6 134.5,145.8 140.7,140.7 -13,-43.7" fill="{c}"/><polygon points="-40.7,-20.7 113,163.7 119.1,158.6 -34.5,-25.8" fill="{c}"/>'],
        'd2-thick' => ['2 pasy skośne grube', '<polygon points="-18.4,-39.2 135.3,145.1 149.1,133.6 -4.5,-50.8" fill="{c}"/><polygon points="-49.1,-13.6 104.5,170.8 118.4,159.2 -35.3,-25.1" fill="{c}"/>'],
        'd3-thin' => ['3 pasy skośne cienkie', '<polygon points="-11.5,-45 142.2,139.4 148.3,134.3 -5.3,-50.1" fill="{c}"/><polygon points="-29.9,-29.6 123.7,154.7 129.9,149.6 -23.7,-34.7" fill="{c}"/><polygon points="-48.3,-14.3 105.3,170.1 111.5,165 -42.2,-19.4" fill="{c}"/>'],
        'd3-thick' => ['3 pasy skośne grube', '<polygon points="-12.2,-44.4 141.4,140 155.2,128.5 1.6,-55.9" fill="{c}"/><polygon points="-33.7,-26.4 119.9,157.9 133.7,146.4 -19.9,-37.9" fill="{c}"/><polygon points="-55.2,-8.5 98.4,175.9 112.2,164.4 -41.4,-20" fill="{c}"/>'],
        's1-thin' => ['Pas skośny odwrotny cienki', '<polygon points="129.9,-29.6 -23.7,154.7 -29.9,149.6 123.7,-34.7" fill="{c}"/>'],
        's1-thick' => ['Pas skośny odwrotny gruby', '<polygon points="133.7,-26.4 -19.9,157.9 -33.7,146.4 119.9,-37.9" fill="{c}"/>'],
        's2-thin' => ['2 pasy skośne odwrotne cienkie', '<polygon points="119.1,-38.6 -34.5,145.8 -40.7,140.7 113,-43.7" fill="{c}"/><polygon points="140.7,-20.7 -13,163.7 -19.1,158.6 134.5,-25.8" fill="{c}"/>'],
        's2-thick' => ['2 pasy skośne odwrotne grube', '<polygon points="118.4,-39.2 -35.3,145.1 -49.1,133.6 104.5,-50.8" fill="{c}"/><polygon points="149.1,-13.6 -4.5,170.8 -18.4,159.2 135.3,-25.1" fill="{c}"/>'],
        's3-thin' => ['3 pasy skośne odwrotne cienkie', '<polygon points="111.5,-45 -42.2,139.4 -48.3,134.3 105.3,-50.1" fill="{c}"/><polygon points="129.9,-29.6 -23.7,154.7 -29.9,149.6 123.7,-34.7" fill="{c}"/><polygon points="148.3,-14.3 -5.3,170.1 -11.5,165 142.2,-19.4" fill="{c}"/>'],
        's3-thick' => ['3 pasy skośne odwrotne grube', '<polygon points="112.2,-44.4 -41.4,140 -55.2,128.5 98.4,-55.9" fill="{c}"/><polygon points="133.7,-26.4 -19.9,157.9 -33.7,146.4 119.9,-37.9" fill="{c}"/><polygon points="155.2,-8.5 1.6,175.9 -12.2,164.4 141.4,-20" fill="{c}"/>'],
        'chevron-double' => ['Podwójny szewron', '<polygon points="0,66 50,30 100,66 100,84 50,48 0,84" fill="{c}"/><polygon points="0,96 50,60 100,96 100,114 50,78 0,114" fill="{c}"/>'],
        'chevron-down' => ['Szewron w dół', '<polygon points="0,26 50,62 100,26 100,48 50,84 0,48" fill="{c}"/>'],
        'chevron-down-double' => ['Podwójny szewron w dół', '<polygon points="0,14 50,50 100,14 100,32 50,68 0,32" fill="{c}"/><polygon points="0,44 50,80 100,44 100,62 50,98 0,62" fill="{c}"/>'],
        'saltire' => ['Krzyż ukośny', '<polygon points="0,0 14,0 100,106 100,120 86,120 0,14" fill="{c}"/><polygon points="100,0 100,14 14,120 0,120 0,106 86,0" fill="{c}"/>'],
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
