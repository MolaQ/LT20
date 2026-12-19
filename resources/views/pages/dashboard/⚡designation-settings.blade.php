<?php

use App\Enums\Permission;
use App\Support\Audit;
use App\Support\Designation;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

/**
 * Ustawienia desygnowania zawodników (notatka desygnowanie.md): limit składu, składy botów, czyste konto,
 * blokady i punkty doświadczenia (także połówki, np. 0,5). Wartości domyślne w Support\Designation, zapis w designation_settings.
 * Podgląd z season-list, zmiany z season-edit.
 */
new class extends Component {
    /** klucz => wartość (tekst z formularza) */
    public array $values = [];

    public function mount(): void
    {
        $this->values = array_map('strval', Designation::values());
    }

    public function render(): View
    {
        return $this->view()->title(__('Line-ups'));
    }

    /** Pola w grupach: klucz => [etykieta, opis, min, max, krok]. */
    public function fields(): array
    {
        return [
            __('Line-up') => [
                'max_players' => [__('Players per competition type'), __('A club fields at most this many players in one competition type per matchday.'), 1, 11, 1],
                'bot_players_min' => [__('Bot: fewest players'), __('Bots field a random number of available players in each competition type.'), 0, 11, 1],
                'bot_players_max' => [__('Bot: most players'), null, 0, 11, 1],
            ],
            __('Clean sheet') => [
                'clean_sheet_goalkeeper' => [__('Goalkeeper'), __('Attack points taken from the rival when Lech concedes no goal and the player played.'), 0, 10, 1],
                'clean_sheet_defender' => [__('Defender'), null, 0, 10, 1],
            ],
            // Odpoczynek osobno dla każdego czasu gry (19.11.2026): stopień 1-8 jak przyciski zejścia w raporcie meczu.
            __('Rest') => collect(range(1, 8))->mapWithKeys(fn (int $step) => ['rest_hours_'.$step => [
                __($step % 2 === 1 ? 'Played under :minutes min' : 'Played :minutes min', ['minutes' => [1 => 45, 2 => 45, 3 => 90, 4 => 90, 5 => 105, 6 => 105, 7 => 120, 8 => 120][$step]]),
                $step === 1 ? __('Hours of recovery from the kickoff of the matchday in which the club fielded the player, for every playing time. A whole half counts in full, part of a half as half of it.') : null,
                0, 500, 1,
            ]])->all() + [
                // Baterie (18.12.2026): progi kresek (godziny do pełnego naładowania) i mnożniki następnego ładowania.
                'battery_bar_3' => [__('3 bars: up to hours left'), __('Battery bars count the hours left to a full charge. 4 bars: fully charged.'), 1, 500, 1],
                'battery_bar_2' => [__('2 bars: up to hours left'), null, 1, 500, 1],
                'battery_bar_1' => [__('1 bar: up to hours left'), __('The last bar a player can be picked with.'), 1, 500, 1],
                'battery_empty' => [__('Empty battery: up to hours left'), __('With more hours left the battery is empty and greyed out.'), 1, 1000, 1],
                'battery_factor_3' => [__('Next charging with 3 bars: multiplier'), __('Counted from the bars at the kickoff.'), 1, 5, 0.1],
                'battery_factor_2' => [__('Next charging with 2 bars: multiplier'), null, 1, 5, 0.1],
                'battery_factor_1' => [__('Next charging with 1 bar: multiplier'), null, 1, 5, 0.1],
                'battery_legends_factor' => [__('Liga Legend: charging multiplier'), __('Two duels from one pick, so the charging after it is longer.'), 1, 5, 0.05],
                'battery_friendly_factor' => [__('Friendly: charging multiplier'), __('Below 1: after a friendly the battery charges faster than after other competitions.'), 0.1, 1, 0.05],
            ],
            __('Experience') => [
                'exp_start' => [__('Starting eleven'), __('Experience decides drawn cup ties before the tip time.'), 0, 10, 0.5],
                'exp_sub' => [__('Substitute'), null, 0, 10, 0.5],
                'exp_full_half' => [__('Whole half'), __('Extra time counts as two more halves.'), 0, 10, 0.5],
                'exp_partial_half' => [__('Part of a half'), null, 0, 10, 0.5],
                'exp_clean_sheet' => [__('Clean sheet'), __('Goalkeeper and defender who played, Lech conceded no goal.'), 0, 10, 0.5],
                'exp_goal' => [__('Goal'), __('Also every goal in a penalty shootout.'), 0, 10, 0.5],
                'exp_assist' => [__('Assist'), null, 0, 10, 0.5],
            ],
        ];
    }

    public function save(): void
    {
        abort_unless(auth()->user()?->can(Permission::SeasonEdit->value), 403);

        $rules = [];
        $names = [];
        foreach ($this->fields() as $fields) {
            foreach ($fields as $key => [$label, , $min, $max, $step]) {
                // Liczby całkowite albo z krokiem 0,5 (doświadczenie).
                $rules['values.' . $key] = ['required', 'numeric', 'min:' . $min, 'max:' . $max, $step === 1 ? 'integer' : 'multiple_of:0.5'];
                $names['values.' . $key] = $label;
            }
        }
        $rules['values.bot_players_max'][] = 'gte:values.bot_players_min';
        $this->values = array_map(fn ($v) => str_replace(',', '.', (string) $v), $this->values);
        $this->validate($rules, [], $names);

        $before = Designation::values();
        $now = now();

        DB::table('designation_settings')->upsert(
            collect(Designation::DEFAULTS)->keys()->map(fn($key) => [
                'key' => $key,
                'value' => (float) str_replace(',', '.', (string) $this->values[$key]),
                'created_at' => $now,
                'updated_at' => $now,
            ])->all(),
            ['key'],
            ['value', 'updated_at'],
        );

        Designation::forget();
        $after = Designation::values();

        $changed = array_keys(array_filter($after, fn($v, $k) => ($before[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH));
        Audit::log('designation.settings', null, array_intersect_key($before, array_flip($changed)), array_intersect_key($after, array_flip($changed)), __('Line-ups'));

        $this->dispatch('ui-toast', variant: 'success', text: __('Settings saved.'));
    }

    public function restoreDefaults(): void
    {
        $this->values = array_map('strval', Designation::DEFAULTS);
    }
}; ?>

<div class="flex h-full w-full flex-1 flex-col gap-6">
    <x-admin-hero :title="__('Line-ups')" icon="user-group" :subtitle="__('Rules for fielding Lech players: line-up size, bots, clean sheets, rest and experience.')" />

    @php
        $canEdit = auth()->user()->can(\App\Enums\Permission::SeasonEdit->value);
    @endphp

    <form wire:submit="save" class="space-y-6">
        <div class="grid gap-6 lg:grid-cols-2">
            @foreach ($this->fields() as $group => $fields)
                <x-ui.card class="space-y-4">
                    <x-ui.heading size="lg">{{ $group }}</x-ui.heading>

                    @foreach ($fields as $key => [$label, $hint, $min, $max, $step])
                        <div class="grid items-start gap-2 sm:grid-cols-[1fr_6rem]">
                            <div>
                                <x-ui.label>{{ $label }}</x-ui.label>
                                @if ($hint)
                                    <x-ui.text class="text-xs">{{ $hint }}</x-ui.text>
                                @endif
                            </div>
                            <x-ui.input type="number" wire:model.live.debounce.500ms="values.{{ $key }}" min="{{ $min }}" max="{{ $max }}" step="{{ $step }}" :disabled="! $canEdit" />
                        </div>
                        <x-ui.error name="values.{{ $key }}" />
                    @endforeach

                </x-ui.card>
            @endforeach

            {{-- Podgląd: godziny odpoczynku dla przycisków zejścia w raporcie meczu (zawodnik od początku meczu). --}}
            <x-ui.card class="space-y-3">
                <x-ui.heading size="lg">{{ __('Rest after the match') }}</x-ui.heading>
                <div class="grid grid-cols-4 gap-2 text-center text-sm">
                    @foreach (\App\Support\MatchReport::OFF_LABELS as $slot => $label)
                        @php
                            [$full, $partial] = \App\Support\MatchReport::halves(0, $slot);
                            $hours = (int) round((float) str_replace(',', '.', (string) ($values['rest_hours_'.\App\Support\MatchReport::restStep($full, $partial)] ?? 0)));
                        @endphp
                        <div class="rounded-lg border border-ui-line p-2 ">
                            <div class="flex justify-center"><x-match-clock :to="$slot" :title="\App\Support\MatchReport::phase($slot, long: true)" /></div>
                            <div class="{{ \App\Support\Squad::lockColor($hours) }} mt-1 whitespace-nowrap rounded px-1 font-bold tabular-nums">{{ $hours }} h</div>
                        </div>
                    @endforeach
                </div>
                <x-ui.text class="text-xs">{{ __('Counted from the kickoff of the matchday in which the club fielded the player. A bench player who did not come on does not rest.') }}</x-ui.text>
            </x-ui.card>
        </div>

        @if ($canEdit)
            <div class="flex flex-wrap gap-2">
                <x-ui.btn type="submit" variant="primary" icon="check">{{ __('Save') }}</x-ui.btn>
                <x-ui.btn type="button" variant="ghost" icon="arrow-path" wire:click="restoreDefaults">{{ __('Restore defaults') }}</x-ui.btn>
            </div>
        @endif
    </form>
</div>
