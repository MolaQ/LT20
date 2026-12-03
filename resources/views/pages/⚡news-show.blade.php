<?php

use App\Models\News;
use App\Models\NewsVote;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/** Pełna treść newsa z ocenami (link z tytułu karty na stronie głównej). */
new #[Layout('layouts::public')] class extends Component {
    public int $newsId;

    public function mount(News $news): void
    {
        abort_unless($news->published_at && $news->published_at->isPast(), 404);
        $this->newsId = $news->id;

        // Podgląd linku na X i Facebooku: początek treści i pierwsze zdjęcie newsa.
        \App\Support\Seo::description(\App\Support\NewsHtml::plain($news->body));
        \App\Support\Seo::image(\App\Support\NewsHtml::firstImage($news->body));

        // Dla Google news to artykuł: daty w Open Graph i opis NewsArticle w danych strukturalnych.
        $image = \App\Support\NewsHtml::firstImage($news->body);
        \App\Support\Seo::article($news->published_at, $news->updated_at);
        \App\Support\Seo::schema(array_filter([
            '@type' => 'NewsArticle',
            'headline' => \Illuminate\Support\Str::limit($news->title, 110, ''),
            'description' => \App\Support\Seo::clip(\App\Support\NewsHtml::plain($news->body)),
            'datePublished' => $news->published_at?->toIso8601String(),
            'dateModified' => ($news->updated_at ?? $news->published_at)?->toIso8601String(),
            'image' => $image ? [url($image)] : [asset(\App\Support\Seo::DEFAULT_IMAGE)],
            'mainEntityOfPage' => route('news.show', $news),
            'author' => $news->author ? ['@type' => 'Person', 'name' => $news->author->name] : ['@id' => route('home').'#organization'],
            'publisher' => ['@id' => route('home').'#organization'],
        ]));

        // Zapowiedź kolejki (App\Support\MatchPreview): mecz jako wydarzenie sportowe z datą i drużynami.
        $matchday = $news->kind === News::PREVIEW && $news->matchday_id ? \App\Models\Matchday::find($news->matchday_id) : null;
        if ($matchday && $matchday->kickoff_at && filled($matchday->opponent)) {
            $lech = ['@type' => 'SportsTeam', 'name' => (string) config('club.name')];
            $rival = ['@type' => 'SportsTeam', 'name' => $matchday->opponent];
            \App\Support\Seo::schema([
                '@type' => 'SportsEvent',
                'name' => $matchday->fixture,
                'sport' => 'Soccer',
                'startDate' => $matchday->kickoff_at->toIso8601String(),
                'eventStatus' => 'https://schema.org/EventScheduled',
                'homeTeam' => $matchday->is_home ? $lech : $rival,
                'awayTeam' => $matchday->is_home ? $rival : $lech,
                'competitor' => [$lech, $rival],
                'url' => route('news.show', $news),
            ]);
        }
    }

    #[Computed]
    public function news(): News
    {
        return News::published()->with('author')->withVoteCounts()->findOrFail($this->newsId);
    }

    #[Computed]
    public function mine(): int
    {
        return auth()->check()
            ? (int) NewsVote::where('news_id', $this->newsId)->where('user_id', auth()->id())->value('value')
            : 0;
    }

    public function vote(int $newsId, int $value): void
    {
        abort_unless(auth()->check(), 403);
        abort_unless(in_array($value, [1, -1], true), 422);

        $this->news->toggleVote(auth()->id(), $value);
        unset($this->news, $this->mine);
    }

    public function render(): View
    {
        return $this->view()->title($this->news->title);
    }
}; ?>

<div class="flex w-full flex-col gap-6">
    <div>
        <a href="{{ route('home') }}" wire:navigate class="inline-flex items-center gap-1 text-sm font-semibold text-club hover:underline">
            <x-ui.icon name="arrow-left" variant="micro" /> {{ __('All news') }}
        </a>
    </div>

    @include('partials.news-card', ['news' => $this->news, 'mine' => $this->mine, 'full' => true])
</div>
