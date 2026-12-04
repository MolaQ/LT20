{{--
    Pytania kolejki rywala (App\Support\Rivals::questions): ikona na każde pytanie z odpowiedzią.
    Bez premium skrzyżowane miecze na tarczy (ile pytań, bez strony bonusu), premium najpierw miecze (ataki),
    potem tarcze (obrony), bez kolejności pytań. Pytania bez odpowiedzi to blade kółka.
    Po wynikach (items) każda ikona pokazuje rozstrzygnięcie w rogu: zielone kółko z ✓ = weszło, czerwone z ✕ = pudło.
    Zestaw (atak albo obrona), który pudło wyzerowało, jest cały szary w przerywanej ramce (q-set-zero), a oznaczenia zostają.
    Użycie: <x-question-sides :info="$rival['questions']" />
--}}
@props(['info'])

@php
    $items = $info['items'] ?? null;
    $groups = [];
    if ($items !== null) {
        // Po wynikach: zestaw ataku, potem obrony, w kolejności pytań. Zestaw z pudłem jest wyzerowany: szary, ale z oznaczeniami.
        foreach (['attack', 'defense'] as $side) {
            $icons = array_map(fn ($item) => ['side' => $side, 'result' => $item['result']],
                array_values(array_filter($items, fn ($item) => $item['side'] === $side)));
            if ($icons !== []) {
                $groups[] = ['zeroed' => (bool) ($info[$side . '_missed'] ?? false), 'icons' => $icons];
            }
        }
    } else {
        $plain = fn (?string $side, int $count) => array_fill(0, $count, ['side' => $side, 'result' => null]);
        $groups[] = ['zeroed' => false, 'icons' => $info['attack'] !== null
            ? array_merge($plain('attack', $info['attack']), $plain('defense', $info['defense']))
            : $plain(null, $info['answered'])];
    }
    $missing = max(0, $info['total'] - array_sum(array_map(fn ($g) => count($g['icons']), $groups)));
    $title = $info['attack'] !== null
        ? __('Questions: :answered of :total (attack :attack, defence :defence)', ['answered' => $info['answered'], 'total' => $info['total'], 'attack' => $info['attack'], 'defence' => $info['defense']])
        : __('Questions: :answered of :total', ['answered' => $info['answered'], 'total' => $info['total']]);
@endphp

<span {{ $attributes->class('inline-flex flex-wrap items-center gap-1.5') }} title="{{ $title }}" aria-label="{{ $title }}">
    @foreach ($groups as $group)
        <span @class(['inline-flex items-center gap-0.5 rounded-md', 'q-set-zero' => $group['zeroed']])
            @if ($group['zeroed']) title="{{ $group['icons'][0]['side'] === 'defense' ? __('A miss in defence wiped out the defensive bonus.') : __('A miss in attack wiped out the offensive bonus.') }}" @endif>
            @foreach ($group['icons'] as $icon)
                <span @class(['relative grid size-5 place-items-center rounded text-white', 'bg-club text-club-ink' => $icon['side'] === null,
                    'opacity-40' => !$group['zeroed'] && in_array($icon['result'], ['void', 'pending'], true)])
                    @if ($icon['side'] !== null) style="background: {{ $group['zeroed'] ? 'var(--q-zero)' : 'var(--q-'.$icon['side'].')' }}" @endif>
                    @if ($icon['side'] === 'attack')
                        <x-ui.icon name="swords" variant="micro" class="size-3" />
                    @elseif ($icon['side'] === 'defense')
                        <x-ui.icon name="shield" variant="micro" class="size-3" />
                    @else
                        <x-ui.icon name="battle" variant="micro" class="size-3.5" />
                    @endif
                    @if ($icon['result'] === 'hit')
                        <span class="absolute -right-1 -top-1 grid size-2.5 place-items-center rounded-full bg-emerald-500 ring-1 ring-ui-surface"><x-ui.icon name="check" variant="micro" class="size-2 text-white" /></span>
                    @elseif ($icon['result'] === 'miss')
                        <span class="absolute -right-1 -top-1 grid size-2.5 place-items-center rounded-full bg-red-600 ring-1 ring-ui-surface"><x-ui.icon name="x-mark" variant="micro" class="size-2 text-white" /></span>
                    @endif
                </span>
            @endforeach
        </span>
    @endforeach
    @for ($i = 0; $i < $missing; $i++)
        <span class="size-5 rounded border border-dashed border-ui-line" aria-hidden="true"></span>
    @endfor
</span>
