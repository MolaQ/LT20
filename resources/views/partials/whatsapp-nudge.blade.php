{{--
    Zaproszenie na kanał WhatsApp gry na stronie głównej (25.12.2026, App\Support\WhatsAppQueue). Widać je dopiero
    po wpisaniu adresu kanału w panelu „Klub i marka”. „Obserwuj kanał” i „Nie pokazuj” chowają kartę na zawsze
    (localStorage), „Później” na 14 dni. Na stałe link jest w ustawieniach powiadomień i w stopce.
--}}
@if ($channel = \App\Support\WhatsAppQueue::channelUrl())
    <div x-data="{
            hidden: (() => { try { return Number(localStorage.getItem('lt-wa-nudge') || 0) > Date.now(); } catch (e) { return false; } })(),
            hide(days) { this.hidden = true; try { localStorage.setItem('lt-wa-nudge', String(Date.now() + days * 864e5)); } catch (e) {} },
        }" x-show="!hidden" x-cloak
        x-transition:enter="transition duration-300 ease-out" x-transition:enter-start="translate-y-2 opacity-0" x-transition:enter-end="translate-y-0 opacity-100"
        x-transition:leave="transition duration-200 ease-in" x-transition:leave-start="opacity-100" x-transition:leave-end="-translate-y-1 opacity-0"
        class="relative flex flex-col gap-3 overflow-hidden rounded-2xl border border-[#25d366]/40 bg-ui-surface p-4 pe-10 sm:flex-row sm:items-center">
        <span class="grid size-11 shrink-0 place-items-center rounded-xl bg-[#25d366]/15 text-[#128c4a] dark:text-[#25d366]">
            @include('partials.whatsapp-icon', ['class' => 'size-6'])
        </span>
        <div class="min-w-0 flex-1">
            <div class="font-display font-extrabold">{{ __(':game channel on WhatsApp', ['game' => \App\Support\ClubText::game()]) }}</div>
            <p class="text-sm text-ui-muted">{{ __('A reminder before tipping closes and the graphic after the matchday. No spam: 2 or 3 posts per matchday.') }}</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="{{ $channel }}" target="_blank" rel="noopener" x-on:click="hide(36500)"
                class="inline-flex h-10 items-center gap-2 rounded-xl bg-[#25d366] px-4 text-sm font-bold text-[#05361b] transition hover:brightness-105 active:scale-[.97]">
                @include('partials.whatsapp-icon', ['class' => 'size-4'])
                {{ __('Follow the channel') }}
            </a>
            <x-ui.btn variant="subtle" x-on:click="hide(14)">{{ __('Later') }}</x-ui.btn>
        </div>
        <button type="button" x-on:click="hide(36500)" class="absolute end-2 top-2 grid size-8 place-items-center rounded-full text-ui-muted hover:bg-ui-raised hover:text-ui-ink" aria-label="{{ __('Do not show again') }}" title="{{ __('Do not show again') }}">
            <x-ui.icon name="x-mark" variant="micro" />
        </button>
    </div>
@endif
