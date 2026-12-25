{{--
    Ukryte oznaczenie gracza na X (2.4.132, App\Support\XAccounts) dla grafik bez herbu danej drużyny: kolejka publikacji,
    galeria grafik i przyciski „Opublikuj na X” / „Udostępnij na X” zbierają loginy z [data-x-handle] w grafice
    (resources/js/x-mentions.js). Nic nie rysuje; atrybut dostaje tylko Admin i tylko gracz ze zgodą i zweryfikowanym loginem.
    Użycie: <x-x-mention :team="$seasonTeamAlboUser" /> albo <x-x-mention :user-id="$id" />.
--}}
@props(['team' => null, 'userId' => null])
@php
    $xHandle = \App\Support\XAccounts::handleFor($team, $userId ? (int) $userId : null);
    $xTeam = $xHandle ? \App\Support\XAccounts::teamFor($team, $userId ? (int) $userId : null) : null;
@endphp
@if ($xHandle)
    <span hidden data-x-handle="{{ $xHandle }}" data-x-team="{{ $xTeam }}"></span>
@endif
