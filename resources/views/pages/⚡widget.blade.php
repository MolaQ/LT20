<?php

use App\Support\Seo;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Widżet dla stron kibiców (25.12.2026): podgląd widżetu (ramka widget.frame) i kod do wklejenia na stronę fanklubu,
 * bloga albo forum, w jasnym albo ciemnym motywie. Każde osadzenie to link do gry i źródło wejść „widzet”.
 */
new #[Layout('layouts::public')] class extends Component {
    public string $theme = 'jasny';

    public function render(): View
    {
        Seo::description(__('A free widget for fan club websites and forums: the next :club match, how the fans tip it and a button to the game. Copy the code and paste it on your page.', ['club' => config('club.name', 'Lech Poznań')]));

        return $this->view()->title(__('Widget for fan websites'));
    }
}; ?>

@php
    $src = route('widget.frame', $theme === 'ciemny' ? ['motyw' => 'ciemny'] : []);
    $code = '<iframe src="' . $src . '" title="' . e(\App\Support\ClubText::game()) . '" width="100%" height="250" style="max-width:420px;border:0;border-radius:16px" loading="lazy"></iframe>';
    $card = 'rounded-2xl border border-ui-line bg-ui-surface';
@endphp

<div class="flex w-full flex-col gap-6">
    <x-page-banner :title="__('Widget for fan websites')"
        :subtitle="__('Show the next :club match and how the fans tip it on your fan club page, blog or forum. Free, always up to date.', ['club' => config('club.short_name', 'Lech')])" />

    <div class="grid gap-6 lg:grid-cols-2">
        <section class="{{ $card }} space-y-3 p-5" aria-labelledby="widget-preview">
            <div class="flex items-center justify-between gap-3">
                <h2 id="widget-preview" class="font-display text-lg font-bold">{{ __('Preview') }}</h2>
                <div class="flex gap-1 rounded-xl bg-ui-raised p-1 text-sm" role="group" aria-label="{{ __('Theme') }}">
                    @foreach (['jasny' => __('Light'), 'ciemny' => __('Dark')] as $key => $label)
                        <button type="button" wire:click="$set('theme', '{{ $key }}')" aria-pressed="{{ $theme === $key ? 'true' : 'false' }}"
                            @class(['rounded-lg px-3 py-1 font-semibold transition', 'bg-ui-surface text-ui-ink shadow' => $theme === $key, 'text-ui-muted hover:text-ui-ink' => $theme !== $key])>{{ $label }}</button>
                    @endforeach
                </div>
            </div>
            <iframe wire:key="frame-{{ $theme }}" src="{{ $src }}" title="{{ \App\Support\ClubText::game() }}" width="100%" height="250" class="max-w-[420px] rounded-2xl border-0" loading="lazy"></iframe>
        </section>

        <section class="{{ $card }} space-y-3 p-5" aria-labelledby="widget-code" x-data="{ copied: false }">
            <h2 id="widget-code" class="font-display text-lg font-bold">{{ __('Code for your page') }}</h2>
            <p class="text-sm text-ui-muted">{{ __('Copy the code and paste it into your page where the widget should appear (an HTML block in WordPress, Wix, Blogger or a forum signature that allows iframes).') }}</p>
            <textarea x-ref="code" readonly rows="5" class="w-full rounded-xl border border-ui-line bg-ui-raised p-3 font-mono text-xs" @focus="$el.select()">{{ $code }}</textarea>
            <button type="button" class="inline-flex items-center gap-2 rounded-full bg-club px-4 py-2 text-sm font-semibold text-club-ink"
                @click="navigator.clipboard.writeText($refs.code.value).then(() => { copied = true; setTimeout(() => copied = false, 2000) })">
                <x-ui.icon name="clipboard-document-list" variant="micro" class="size-4" />
                <span x-show="!copied">{{ __('Copy code') }}</span>
                <span x-show="copied" x-cloak>{{ __('Copied!') }}</span>
            </button>
            <p class="text-xs text-ui-muted">{{ __('The widget updates itself: before a match it shows the fan tips, after it the result.') }}</p>
        </section>
    </div>
</div>
