{{--
    Poprawka pytania z banku w miejscu, gdzie admin je zobaczył (zestaw kolejki, bank, lista banku), na całą szerokość:
    pełna treść w polu wielowierszowym, pod nią kategoria, etap rozstrzygnięcia i przyciski.
    Zapis: saveTemplate (treść trafia też do pytań kolejek bez odpowiedzi). Enter zapisuje, Esc anuluje.
--}}
<form wire:submit="saveTemplate" x-on:keydown.escape="$wire.cancelEdit()"
    class="flex w-full flex-col gap-2 rounded-xl border border-club/40 bg-club/5 p-3">
    <x-ui.textarea wire:model="editText" rows="2" maxlength="160" :aria-label="__('Question')"
        x-init="$nextTick(() => { $el.focus(); $el.setSelectionRange($el.value.length, $el.value.length) })"
        x-on:keydown.enter.prevent="$el.form.requestSubmit()" class="w-full" />
    <div class="grid gap-2 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto]">
        <x-ui.input wire:model="editCategory" list="question-categories" :placeholder="__('Category')" :aria-label="__('Category')" />
        <x-ui.select wire:model="editStage" :aria-label="__('Settled at')">
            @foreach (\App\Support\Questions::STAGES as $stageOption)
                <x-ui.select.option value="{{ $stageOption }}">{{ __('Settled at') }}: {{ \App\Support\Questions::stageLabel($stageOption) }}</x-ui.select.option>
            @endforeach
        </x-ui.select>
        <div class="flex gap-2">
            <x-ui.btn type="submit" variant="primary" class="flex-1 sm:flex-none">{{ __('Save') }}</x-ui.btn>
            <x-ui.btn type="button" wire:click="cancelEdit" class="flex-1 sm:flex-none">{{ __('Cancel') }}</x-ui.btn>
        </div>
    </div>
</form>
