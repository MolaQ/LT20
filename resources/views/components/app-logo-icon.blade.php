{{-- Znak #LechTYPER: oryginalny ptak z czasów Twittera (skrzydła z herbu Lecha), plik public/images/lechtyper-logo.png (przezroczyste tło). Favicony z tego samego obrazka.
     Święta (17.12.2026): od 1 grudnia do 6 stycznia ptak ma czapkę Mikołaja (public/images/lechtyper-logo-swieta.png). --}}
@php
    $today = now();
    $christmas = $today->month === 12 || ($today->month === 1 && $today->day <= 6);
@endphp
<img src="{{ asset($christmas ? 'images/lechtyper-logo-swieta.png' : 'images/lechtyper-logo.png') }}" alt="{{ \App\Support\Seo::brand() }}" title="{{ \App\Support\Seo::brand() }}" {{ $attributes->class('object-contain') }}>
