<?php

use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * Jednorazowa informacja o oznaczeniach na X (14.12.2026, App\Support\XAccounts): pokazuje się zalogowanemu graczowi,
 * dopóki jej nie zamknie (users.x_notice_seen_at). Zgodę zmienia się w profilu (Ustawienia → Profil → Oznaczanie na X).
 */
new class extends Component
{
    public bool $show = false;

    public function mount(): void
    {
        $user = auth()->user();
        $this->show = $user !== null && $user->x_notice_seen_at === null && \Illuminate\Support\Facades\Schema::hasColumn('users', 'x_notice_seen_at');
    }

    public function dismiss(): void
    {
        auth()->user()?->forceFill(['x_notice_seen_at' => now()])->save();
        $this->show = false;
        $this->dispatch('ui-sheet', name: 'x-notice', open: false);
    }

    public function openProfile(): void
    {
        auth()->user()?->forceFill(['x_notice_seen_at' => now()])->save();
        $this->redirect(route('profile.edit').'#x', navigate: true);
    }

    public function render(): View
    {
        return $this->view();
    }
}; ?>

<div>
    @if ($show)
        <x-ui.modal name="x-notice" class="w-full md:w-[30rem]" x-init="$nextTick(() => $dispatch('ui-sheet', { name: 'x-notice' }))" @close="$wire.dismiss()">
            <div class="space-y-4">
                <div class="flex items-center gap-3">
                    <span class="grid size-11 shrink-0 place-items-center rounded-xl bg-ui-raised text-lg font-black">𝕏</span>
                    <x-ui.heading size="lg">{{ __('We may tag you on X') }}</x-ui.heading>
                </div>
                <x-ui.text>{{ __('Our X account posts graphics after matchdays: results, tables and top games. If the administration has verified your X account, a post with your team can tag you (@login), so you see at once that it is about you.') }}</x-ui.text>
                <x-ui.text>{{ __('You do not have to agree: you can turn tagging off at any time in your profile.') }}</x-ui.text>
                <div class="flex flex-col gap-2 sm:flex-row">
                    <x-ui.button wire:click="dismiss">{{ __('Got it') }}</x-ui.button>
                    <x-ui.button variant="ghost" wire:click="openProfile">{{ __('Change in profile') }}</x-ui.button>
                </div>
            </div>
        </x-ui.modal>
    @endif
</div>
