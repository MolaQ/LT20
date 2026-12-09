{{-- Nazwa zespołu w historii rozgrywek: herb (moduł herbów), link do profilu, bot kursywą. Zmienne: $team (name, url, bot, user_id), $strong. --}}
<x-crest :user-id="$team['user_id'] ?? null" :bot="$team['bot']" :size="16" class="me-1 align-middle" />
@if ($team['url'])
    <a href="{{ $team['url'] }}" wire:navigate class="{{ $team['bot'] ? 'italic' : '' }} {{ $strong ? 'font-bold' : 'font-medium' }} hover:text-club hover:underline">{{ $team['name'] }}</a>
@else
    <span class="{{ $team['bot'] ? 'italic' : '' }} {{ $strong ? 'font-bold' : 'font-medium' }}">{{ $team['name'] }}</span>
@endif
