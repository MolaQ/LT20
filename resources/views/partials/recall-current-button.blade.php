{{--
    „Odwołaj” przy „Dodajesz do” (21.12.2026): od razu zdejmuje bieżący skład (rozgrywki, do których dodajemy).
    Pasek „Przywróć” pozwala to cofnąć. Parametr: $count (zawodnicy w bieżącym składzie); pusty skład: bez przycisku.
--}}
@if ($count > 0)
    <button type="button" wire:click="recall('active')" wire:loading.attr="disabled" wire:target="recall"
        title="{{ __('Recall the whole current line-up') }}"
        class="inline-flex h-[30px] items-center gap-1 rounded-lg border border-ui-line bg-ui-surface px-2.5 text-xs font-bold text-ui-muted shadow-sm transition hover:border-bad/50 hover:text-bad disabled:opacity-60">
        <x-ui.icon name="user-minus" variant="micro" class="size-3.5" />{{ __('Recall') }}
    </button>
@endif
