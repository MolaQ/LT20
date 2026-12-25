<?php

use App\Models\DesignatedPlayer;
use App\Models\QuestionAnswer;
use App\Models\Tip;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Schema;
use Livewire\Component;

/**
 * „Pierwsze kroki” na stronie głównej (15.12.2026): lista startowa dla nowego gracza. Kroki odhaczają się same:
 * typ, skład i pytania z bazy, powiadomienia z subskrypcji push, a poradnik i studio na żywo z tej przeglądarki
 * (localStorage lt-seen-howto i lt-seen-studio, ustawiane na tych stronach). Komplet albo „Ukryj” zapisuje
 * users.first_steps_hidden_at i lista więcej się nie pokazuje.
 */
new class extends Component
{
    public bool $show = false;

    /** @var array<string, bool> krok => zrobiony (kroki z bazy) */
    public array $done = [];

    public function mount(): void
    {
        $user = auth()->user();
        // Ukryta lista wraca tylko na żądanie z menu „Więcej” (?kroki=1); „Ukryj” zapisuje ukrycie na stałe.
        $asked = request()->boolean('kroki');
        if ($user === null || ($user->first_steps_hidden_at !== null && ! $asked) || ! Schema::hasColumn('users', 'first_steps_hidden_at')) {
            return;
        }
        $this->done = [
            'tip' => Tip::where('user_id', $user->id)->exists(),
            'squad' => DesignatedPlayer::where('user_id', $user->id)->exists(),
            'questions' => QuestionAnswer::where('user_id', $user->id)->exists(),
        ];
        if (\App\Support\Push::enabled()) {
            $this->done['push'] = $user->pushSubscriptions()->exists();
        }
        $this->show = true;
    }

    /** Ukrycie listy (przycisk albo komplet kroków). */
    public function hide(): void
    {
        auth()->user()?->forceFill(['first_steps_hidden_at' => now()])->save();
        $this->show = false;
    }

    public function render(): View
    {
        return $this->view();
    }
}; ?>

<div>
    {{-- Telefon (15.12.2026): dwie kolumny kroków bez podpowiedzi, żeby lista nie zajmowała całego ekranu --}}
    @if ($show)
        @php
            $tipsUrl = route('tips');
            // Kolejność jak w poradniku: najpierw zasady, potem typ, skład i pytania, na końcu powiadomienia i studio.
            $steps = [
                ['key' => 'howto', 'icon' => 'book-open', 'label' => __('Read the guide'), 'hint' => __('Five short parts, 3 minutes'), 'url' => route('howto'), 'local' => 'lt-seen-howto'],
                ['key' => 'tip', 'icon' => 'pencil-square', 'label' => __('Tip the score'), 'hint' => __('Up to 3 points for the score'), 'url' => $tipsUrl],
                ['key' => 'squad', 'icon' => 'user-group', 'label' => __('Pick your players'), 'hint' => __('Goals, assists and clean sheets'), 'url' => $tipsUrl],
                ['key' => 'questions', 'icon' => 'question-mark-circle', 'label' => __('Answer the questions'), 'hint' => __('Attack or defence'), 'url' => $tipsUrl],
            ];
            if (array_key_exists('push', $done)) {
                $steps[] = ['key' => 'push', 'icon' => 'bell', 'label' => __('Turn on notifications'), 'hint' => __('A reminder before the deadline'), 'url' => route('notifications.edit')];
            }
            $steps[] = ['key' => 'studio', 'icon' => 'play', 'label' => __('Open the live studio'), 'hint' => __('Your duels during the match'), 'url' => route('live-studio'), 'local' => 'lt-seen-studio'];
            // Ostatni krok wypełnia wolne miejsce w rzędzie (bez pustej połówki przy nieparzystej liczbie kroków).
            $n = count($steps);
            $lastSpan = trim(($n % 2 === 1 ? 'col-span-2' : '') . ' ' . match ($n % 3) { 1 => 'lg:col-span-3', 2 => 'lg:col-span-2', default => 'lg:col-span-1' });
        @endphp
        <section x-data="{
                done: @js($done),
                init() {
                    try {
                        if (localStorage.getItem('lt-seen-howto')) this.done.howto = true;
                        if (localStorage.getItem('lt-seen-studio')) this.done.studio = true;
                    } catch (e) {}
                    this.done.howto ??= false;
                    this.done.studio ??= false;
                    // Komplet: lista znika na stałe (po chwili, żeby gracz zobaczył gratulacje).
                    if (this.count === this.total && ! {{ request()->boolean('kroki') ? 'true' : 'false' }}) setTimeout(() => $wire.hide(), 6000);
                },
                get total() { return Object.keys(this.done).length },
                get count() { return Object.values(this.done).filter(Boolean).length },
            }" class="overflow-hidden rounded-2xl border border-ui-line bg-ui-surface">
            <div class="flex flex-wrap items-center gap-3 border-b border-ui-line px-4 py-3">
                <span class="grid size-9 shrink-0 place-items-center rounded-xl bg-club text-club-ink"><x-ui.icon name="sparkles" variant="mini" class="size-5" /></span>
                <div class="min-w-0 flex-1">
                    <h2 class="font-bold leading-tight">{{ __('First steps') }}</h2>
                    <p class="text-xs text-ui-muted" x-show="count < total">{{ __('Do these once and you know the whole game.') }}</p>
                    <p class="text-xs font-semibold text-good" x-show="count === total" x-cloak>{{ __('Done! You are in the game. Good luck!') }}</p>
                </div>
                {{-- Telefon: postęp w osobnym rzędzie pod tytułem (tytuł i opis nie łamią się na wąskim pasku) --}}
                <div class="flex w-full items-center gap-2 ps-12 sm:w-auto sm:ps-0">
                    <span class="text-sm font-bold tabular-nums" x-text="count + ' / ' + total"></span>
                    <div class="h-2 flex-1 overflow-hidden rounded-full bg-ui-raised sm:w-24 sm:flex-none">
                        <div class="h-full rounded-full bg-club transition-all" x-bind:style="'width: ' + Math.round(count * 100 / total) + '%'"></div>
                    </div>
                    <button type="button" wire:click="hide" class="rounded-lg px-2 py-1 text-xs text-ui-muted hover:bg-ui-raised hover:text-ui-ink">{{ __('Hide') }}</button>
                </div>
            </div>
            <ol class="grid grid-cols-2 gap-px bg-ui-line lg:grid-cols-3">
                @foreach ($steps as $i => $step)
                    <li class="bg-ui-surface {{ $loop->last ? $lastSpan : '' }}">
                        <a href="{{ $step['url'] }}" wire:navigate class="group flex h-full items-center gap-2.5 px-3 py-2.5 transition hover:bg-ui-raised sm:gap-3 sm:px-4 sm:py-3"
                            x-bind:class="done.{{ $step['key'] }} && 'bg-good-soft/60'">
                            <span class="relative grid size-8 shrink-0 place-items-center rounded-full sm:size-9"
                                x-bind:class="done.{{ $step['key'] }} ? 'bg-good text-white shadow-sm shadow-good/30' : 'bg-club/10 text-club ring-1 ring-club/20'">
                                <x-ui.icon :name="$step['icon']" variant="mini" class="size-5" x-show="!done.{{ $step['key'] }}" />
                                <x-ui.icon name="check" variant="mini" class="size-5" x-show="done.{{ $step['key'] }}" x-cloak />
                            </span>
                            <span class="min-w-0 flex-1 leading-tight">
                                <span class="block text-sm font-semibold" x-bind:class="done.{{ $step['key'] }} && 'text-good'">{{ $step['label'] }}</span>
                                <span class="hidden truncate text-xs text-ui-muted sm:block">{{ $step['hint'] }}</span>
                            </span>
                            <x-ui.icon name="chevron-right" variant="micro" class="hidden shrink-0 text-ui-muted transition group-hover:translate-x-0.5 sm:block" x-show="!done.{{ $step['key'] }}" />
                        </a>
                    </li>
                @endforeach
            </ol>
        </section>
    @endif
</div>
