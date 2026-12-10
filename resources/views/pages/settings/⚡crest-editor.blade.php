<?php

use App\Enums\Permission;
use App\Models\User;
use App\Support\Audit;
use App\Support\Crest;
use App\Support\Crests;
use App\Support\Premium;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Edytor herbu drużyny (App\Support\Crests, 09.12.2026): gracz premium składa herb z elementów (kształt, podział,
 * kolory, obramowanie, symbol), widzi podgląd w dużym i małym rozmiarze i zapisuje go, jeśli nikt inny nie ma takiego
 * samego kształtu, podziału i kolorów pola. Bez premium sam podgląd przydzielonego herbu i zachęta do premium.
 */
new class extends Component {
    /** @var array<string, string> */
    public array $spec = [];

    /** Panel admina (Herby drużyn): herb tego gracza zamiast własnego, bez wymogu premium. */
    #[Locked]
    public ?int $userId = null;

    public function mount(?int $userId = null): void
    {
        $this->userId = $userId && auth()->user()?->can(Permission::SeasonList->value) ? $userId : null;
        $current = Crests::of($this->target()) ?? Crests::random();
        $this->spec = array_map('strval', array_intersect_key($current, array_flip(Crest::PARTS))) + Crests::random();
        // Nieznany klucz symbolu = herb bez symbolu.
        $this->spec['symbol'] = Crest::symbolKey($this->spec['symbol']) ?? Crest::NO_SYMBOL;
    }

    private function target(): User
    {
        abort_if($this->userId && ! auth()->user()?->can(Permission::SeasonList->value), 403);
        $user = $this->userId ? User::find($this->userId) : auth()->user();
        abort_unless($user instanceof User, 404);

        return $user;
    }

    #[Computed]
    public function admin(): bool
    {
        return $this->userId !== null;
    }

    #[Computed]
    public function premium(): bool
    {
        return $this->admin
            ? (bool) auth()->user()?->can(Permission::SeasonEdit->value)
            : Premium::isActive(auth()->user());
    }

    public function pick(string $part, string $value): void
    {
        if ($this->premium && in_array($part, Crest::PARTS, true)) {
            $this->spec[$part] = $value;
            // Wybrany symbol od razu w kolorze odróżniającym się od pola.
            if ($part === 'symbol' && $value !== Crest::NO_SYMBOL && ! Crests::contrasts($this->spec['primary'], $this->spec['ink'])) {
                $this->spec['ink'] = collect(array_keys(Crest::COLORS))->first(fn ($c) => Crests::contrasts($this->spec['primary'], $c)) ?? 'white';
            }
        }
    }

    public function shuffle(): void
    {
        if ($this->premium) {
            $this->spec = Crests::random();
        }
    }

    public function save(): void
    {
        abort_unless($this->premium, 403);

        if (Crests::clean($this->spec) === null) {
            $this->addError('crest', __('The colours are too similar. Pick ones that stand out from the field.'));

            return;
        }

        $user = $this->target();
        $before = $user->crest;
        if (! Crests::save($user, $this->spec, ! $this->admin)) {
            $this->addError('crest', __('Another team already has this shield shape, division and field colours. Change one of them.'));

            return;
        }

        Audit::log('crest.changed', $user, ['crest' => $before], ['crest' => $this->spec], $this->admin ? __('Changed by an administrator.') : __('Changed by the user.'));
        $this->dispatch('ui-toast', text: __('Crest saved.'), variant: 'success');
        $this->dispatch('crest-saved');
    }

    /** Komunikat pod podglądem: kontrast i czy taki herb jest wolny. */
    #[Computed]
    public function status(): ?string
    {
        if (Crests::clean($this->spec) === null) {
            return __('The colours are too similar. Pick ones that stand out from the field.');
        }

        return Crests::available($this->spec, $this->target()) ? null : __('Another team already has this shield shape, division and field colours. Change one of them.');
    }
}; ?>

<section class="w-full space-y-5">
    @php
        $premium = $this->premium;
        $colorParts = ['primary' => __('Main colour'), 'secondary' => __('Second colour'), 'border' => __('Border')];
        $hasSymbol = Crest::symbols() && $spec['symbol'] !== Crest::NO_SYMBOL;
        $tile = 'flex items-center justify-center rounded-xl p-1.5 ring-1 transition';
        $on = 'bg-club/10 ring-2 ring-club';
        $off = 'ring-ui-line hover:bg-ui-raised';
    @endphp

    <div class="flex flex-wrap items-center gap-5 rounded-2xl bg-ui-raised p-4">
        <div class="flex items-end gap-4">
            {!! Crest::svg($spec, 96) !!}
            {!! Crest::svg($spec, 36) !!}
            {!! Crest::svg($spec, 18, false) !!}
        </div>
        <div class="min-w-0 flex-1 space-y-2">
            @unless ($this->admin)
                <x-ui.heading>{{ __('Your crest') }}</x-ui.heading>
                <x-ui.text size="sm">{{ __('Shown next to your team name in tables, duels and on your team profile. No two teams have the same crest.') }}</x-ui.text>
            @endunless
            @if ($premium)
                <div class="flex flex-wrap gap-2">
                    <x-ui.btn size="sm" variant="ghost" icon="arrow-path" wire:click="shuffle">{{ __('Random') }}</x-ui.btn>
                    <x-ui.btn size="sm" variant="primary" wire:click="save" :disabled="$this->status !== null">{{ __('Save crest') }}</x-ui.btn>
                </div>
                @if ($this->status)
                    <p class="text-sm font-medium text-bad">{{ $this->status }}</p>
                @endif
                <x-ui.error name="crest" />
            @endif
        </div>
    </div>

    @if (! $premium && $this->admin)
        <x-ui.text size="sm">{{ __('You can view this crest, but changing it needs the season editing permission.') }}</x-ui.text>
    @elseif (! $premium)
        <x-premium-lock :title="__('Design your crest')" :text="__('With premium you choose the shield shape, the division, the colours, the border and the symbol of your crest.')" />
    @else
        <div class="space-y-2">
            <x-ui.label>{{ __('Shield shape') }}</x-ui.label>
            <div class="grid grid-cols-6 gap-2 sm:grid-cols-12">
                @foreach (Crest::SHAPES as $key => [$label])
                    <button type="button" wire:click="pick('shape', '{{ $key }}')" title="{{ $label }}" class="{{ $tile }} {{ $spec['shape'] === $key ? $on : $off }}">{!! Crest::svg(['shape' => $key] + $spec, 32, false) !!}</button>
                @endforeach
            </div>
        </div>

        <div class="space-y-2">
            <x-ui.label>{{ __('Division') }}</x-ui.label>
            <div class="grid grid-cols-6 gap-2 sm:grid-cols-9">
                @foreach (Crest::DIVISIONS as $key => [$label])
                    <button type="button" wire:click="pick('division', '{{ $key }}')" title="{{ $label }}" class="{{ $tile }} {{ $spec['division'] === $key ? $on : $off }}">{!! Crest::svg(['division' => $key] + $spec, 32, false) !!}</button>
                @endforeach
            </div>
        </div>

        @foreach ($colorParts as $part => $partLabel)
            <div class="space-y-2">
                <x-ui.label>{{ $partLabel }}</x-ui.label>
                <div class="flex flex-wrap gap-1.5">
                    @foreach (Crest::COLORS as $key => [$label, $hex])
                        <button type="button" wire:click="pick('{{ $part }}', '{{ $key }}')" title="{{ $label }}" aria-label="{{ $label }}"
                            class="size-8 rounded-full ring-1 ring-black/15 transition {{ $spec[$part] === $key ? 'ring-4 ring-club ring-offset-2 ring-offset-ui-surface' : 'hover:scale-110' }}"
                            style="background: {{ $hex }}"></button>
                    @endforeach
                </div>
            </div>
        @endforeach

        @if (Crest::symbols())
            {{-- Symbol: najpierw kolor symbolu, pod nim lista symboli w tym kolorze na kolorze pola herbu. --}}
            @php
                $inkHex = Crest::COLORS[$spec['ink']][1] ?? '#ffffff';
                $fieldHex = Crest::COLORS[$spec['primary']][1] ?? '#0b2f74';
            @endphp
            <div class="space-y-2">
                <x-ui.label>{{ __('Symbol colour') }}</x-ui.label>
                <div class="flex flex-wrap gap-1.5">
                    @foreach (Crest::COLORS as $key => [$label, $hex])
                        <button type="button" wire:click="pick('ink', '{{ $key }}')" title="{{ $label }}" aria-label="{{ $label }}"
                            class="size-8 rounded-full ring-1 ring-black/15 transition {{ $spec['ink'] === $key ? 'ring-4 ring-club ring-offset-2 ring-offset-ui-surface' : 'hover:scale-110' }}"
                            style="background: {{ $hex }}"></button>
                    @endforeach
                </div>
            </div>

            <div class="space-y-2">
                <x-ui.label>{{ __('Symbol') }}: <span class="font-normal text-ui-muted">{{ $hasSymbol ? Crest::SYMBOLS[$spec['symbol']][0] : __('No symbol') }}</span></x-ui.label>
                <div class="grid grid-cols-7 gap-1.5 sm:grid-cols-12">
                    <button type="button" wire:click="pick('symbol', '{{ Crest::NO_SYMBOL }}')" title="{{ __('No symbol') }}" aria-label="{{ __('No symbol') }}"
                        class="{{ $tile }} h-11 text-xs font-semibold text-ui-muted {{ $hasSymbol ? $off : $on }}">{{ __('No symbol') }}</button>
                    @foreach (Crest::SYMBOLS as $key => [$label])
                        <button type="button" wire:click="pick('symbol', '{{ $key }}')" title="{{ $label }}" aria-label="{{ $label }}"
                            class="{{ $tile }} h-11 {{ $spec['symbol'] === $key ? 'ring-4 ring-club' : 'ring-ui-line hover:opacity-90' }}"
                            style="background: {{ $fieldHex }}; color: {{ $inkHex }}">{!! Crest::symbolSvg($key, 26) !!}</button>
                    @endforeach
                </div>
            </div>
        @endif
    @endif
</section>
