<?php

use App\Models\SocialPost;
use App\Support\Facebook;
use App\Support\SocialAutoPost;
use App\Models\Season;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Strona gry na Facebooku (App\Support\Facebook, 02.12.2026): podłączenie strony, przełączniki automatycznych wpisów
 * („typowanie otwarte” i tabela po kolejce, App\Support\SocialAutoPost), podgląd najbliższych wpisów z przyciskiem
 * „Opublikuj teraz” i dziennik ostatnich wpisów. Dowolną grafikę z serwisu publikuje się z podglądu udostępniania.
 */
new class extends Component {
    public bool $autoOpen = true;

    public bool $autoResults = true;

    public function mount(): void
    {
        $account = Facebook::account();
        $this->autoOpen = $account?->auto_open ?? true;
        $this->autoResults = $account?->auto_results ?? true;
    }

    public function render(): View
    {
        return $this->view()->title('Facebook');
    }

    /** Strony do wyboru po zalogowaniu (gdy admin zarządza kilkoma). */
    #[Computed]
    public function pendingPages(): array
    {
        return array_map(fn ($p) => ['id' => $p['id'], 'name' => $p['name']], session('facebook.pages', []));
    }

    #[Computed]
    public function posts()
    {
        return SocialPost::with('matchday:id,number,opponent')->latest('id')->limit(20)->get();
    }

    #[Computed]
    public function season(): ?Season
    {
        return Season::current();
    }

    public function choosePage(string $id): void
    {
        $page = collect(session('facebook.pages', []))->firstWhere('id', $id);
        abort_unless($page, 404);

        Facebook::connect($page, auth()->id());
        session()->forget('facebook.pages');
        unset($this->pendingPages);
        $this->dispatch('ui-toast', variant: 'success', text: __('Facebook page :name connected.', ['name' => $page['name']]));
    }

    public function disconnect(): void
    {
        Facebook::disconnect();
        $this->dispatch('ui-toast', text: __('Facebook page disconnected.'));
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['autoOpen', 'autoResults'], true) && ($account = Facebook::account())) {
            $account->forceFill(['auto_open' => $this->autoOpen, 'auto_results' => $this->autoResults])->save();
            $this->dispatch('ui-toast', variant: 'success', text: __('Settings saved.'));
        }
    }

    /** Ręczne „Opublikuj teraz” wpisu automatycznego (także ponowienie nieudanego). */
    public function publishNow(string $kind): void
    {
        $season = $this->season;
        $matchday = match ($kind) {
            SocialPost::OPEN => $season ? SocialAutoPost::openCandidate($season) : null,
            SocialPost::RESULTS => $season ? SocialAutoPost::resultsCandidate($season) : null,
            default => null,
        };
        abort_unless($matchday, 404);

        $post = $kind === SocialPost::OPEN ? SocialAutoPost::open($matchday, auth()->id()) : SocialAutoPost::results($matchday, auth()->id());
        unset($this->posts);

        $post->status === SocialPost::PUBLISHED
            ? $this->dispatch('ui-toast', variant: 'success', text: __('Published on Facebook.'))
            : $this->dispatch('ui-toast', variant: 'danger', text: __('Facebook error: :message', ['message' => $post->error]));
    }
}; ?>

@php
    $configured = \App\Support\Facebook::configured();
    $account = \App\Support\Facebook::account();
    $season = $this->season;
    $upcoming = $season ? [
        \App\Models\SocialPost::OPEN => [__('Tipping open'), \App\Support\SocialAutoPost::openCandidate($season)],
        \App\Models\SocialPost::RESULTS => [__('Table after the matchday'), \App\Support\SocialAutoPost::resultsCandidate($season)],
    ] : [];
@endphp

<div class="flex h-full w-full flex-1 flex-col gap-6">
    <x-admin-hero title="Facebook" icon="megaphone"
        :subtitle="__('Posts on the game\'s Facebook page: automatic ones before and after each matchday, and any graphic from the share preview.')">
        <div class="grid grid-cols-2 gap-3 sm:max-w-md">
            <x-admin-hero-stat :label="__('Page')" :value="$account?->name ?? '—'" :tone="$account ? 'good' : 'warn'" />
            <x-admin-hero-stat :label="__('Published')" :value="\App\Models\SocialPost::where('status', \App\Models\SocialPost::PUBLISHED)->count()" />
        </div>
    </x-admin-hero>

    <div class="grid gap-6 lg:grid-cols-2">
        <x-ui.card class="space-y-4">
            <x-ui.heading size="lg">{{ __('Connection') }}</x-ui.heading>

            @if (! $configured)
                <x-ui.callout variant="warning" icon="exclamation-triangle">
                    {{ __('Add FACEBOOK_APP_ID and FACEBOOK_APP_SECRET to the .env file first.') }}
                </x-ui.callout>
                <x-ui.text class="text-sm">{{ __('The redirect address to enter in the Meta app (Facebook Login → Settings → Valid OAuth Redirect URIs):') }}</x-ui.text>
                <code class="block break-all rounded-lg bg-ui-raised px-3 py-2 text-xs">{{ route('dashboard.facebook.callback') }}</code>
            @elseif ($this->pendingPages !== [])
                <x-ui.text class="text-sm">{{ __('You manage several pages. Pick the one the game posts to:') }}</x-ui.text>
                <div class="flex flex-col gap-2">
                    @foreach ($this->pendingPages as $page)
                        <x-ui.btn wire:click="choosePage(@js($page['id']))" wire:key="page-{{ $page['id'] }}" icon="check">{{ $page['name'] }}</x-ui.btn>
                    @endforeach
                </div>
            @elseif ($account)
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <p class="font-semibold">{{ $account->name }}</p>
                        <p class="text-xs text-ui-muted">{{ __('Connected :date', ['date' => $account->updated_at?->format('d.m.Y H:i')]) }}</p>
                    </div>
                    <div class="flex gap-2">
                        <x-ui.btn size="sm" variant="ghost" icon="arrow-path" :href="route('dashboard.facebook.connect')">{{ __('Reconnect') }}</x-ui.btn>
                        <x-ui.btn size="sm" variant="ghost" icon="x-mark" wire:click="disconnect" wire:confirm="{{ __('Disconnect the Facebook page? Automatic posts stop.') }}">{{ __('Disconnect') }}</x-ui.btn>
                    </div>
                </div>
                <x-ui.separator />
                <x-ui.switch wire:model.live="autoOpen" :label="__('Post when tipping opens')" :description="__('Up to 7 days before the match, with the pre-match graphic.')" />
                <x-ui.switch wire:model.live="autoResults" :label="__('Post the table after the matchday')" :description="__('When all top league results are in, with the table graphic.')" />
            @else
                <x-ui.text class="text-sm">{{ __('Log in with the Facebook account that manages the game\'s page and allow posting.') }}</x-ui.text>
                <x-ui.btn variant="primary" icon="link" :href="route('dashboard.facebook.connect')">{{ __('Connect with Facebook') }}</x-ui.btn>
            @endif
        </x-ui.card>

        <x-ui.card class="space-y-4">
            <x-ui.heading size="lg">{{ __('Next automatic posts') }}</x-ui.heading>
            @forelse ($upcoming as $kind => [$label, $matchday])
                <div class="space-y-2 rounded-xl border border-ui-line p-3" wire:key="next-{{ $kind }}">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span class="text-sm font-semibold">{{ $label }}</span>
                        @if ($matchday && \App\Support\SocialAutoPost::posted($kind, $matchday))
                            <x-ui.badge size="sm" color="green">{{ __('Published') }}</x-ui.badge>
                        @elseif ($matchday && $account)
                            <x-ui.btn size="sm" icon="paper-airplane" wire:click="publishNow('{{ $kind }}')" wire:confirm="{{ __('Publish this post on Facebook now?') }}">{{ __('Publish now') }}</x-ui.btn>
                        @endif
                    </div>
                    @if ($matchday)
                        <pre class="whitespace-pre-wrap font-sans text-xs text-ui-muted">{{ $kind === \App\Models\SocialPost::OPEN ? \App\Support\SocialAutoPost::openMessage($matchday) : \App\Support\SocialAutoPost::resultsMessage($matchday) }}</pre>
                    @else
                        <p class="text-xs text-ui-muted">{{ __('Nothing to post right now.') }}</p>
                    @endif
                </div>
            @empty
                <p class="text-sm text-ui-muted">{{ __('No current season.') }}</p>
            @endforelse
            <x-ui.text class="text-xs">{{ __('Any other graphic: press the share button next to it and choose “Publish on Facebook”.') }}</x-ui.text>
        </x-ui.card>
    </div>

    <x-ui.card class="space-y-3">
        <x-ui.heading size="lg">{{ __('Recent posts') }}</x-ui.heading>
        <ul class="divide-y divide-ui-line">
            @forelse ($this->posts as $post)
                <li class="flex flex-wrap items-start justify-between gap-2 py-2.5 text-sm" wire:key="post-{{ $post->id }}">
                    <div class="min-w-0 flex-1">
                        <p class="truncate font-semibold">{{ \Illuminate\Support\Str::before($post->message, "\n") ?: __('Graphic') }}</p>
                        <p class="text-xs text-ui-muted">{{ $post->created_at?->format('d.m.Y H:i') }}@if ($post->error) · <span class="text-bad">{{ $post->error }}</span>@endif</p>
                    </div>
                    @if ($post->status === \App\Models\SocialPost::PUBLISHED)
                        @if ($post->url())
                            <a href="{{ $post->url() }}" target="_blank" rel="noopener" class="text-xs font-semibold text-club hover:underline">{{ __('Open on Facebook') }}</a>
                        @endif
                    @else
                        <x-ui.badge size="sm" color="red">{{ __('Failed') }}</x-ui.badge>
                    @endif
                </li>
            @empty
                <li class="py-4 text-center text-sm text-ui-muted">{{ __('No posts yet.') }}</li>
            @endforelse
        </ul>
    </x-ui.card>
</div>
