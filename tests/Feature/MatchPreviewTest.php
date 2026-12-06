<?php

use App\Enums\SeasonStatus;
use App\Models\Matchday;
use App\Models\News;
use App\Models\Season;
use App\Support\MatchPreview;
use App\Support\MatchRecap;
use App\Support\Modules;

// Zapowiedź kolejki jako news: raz na kolejkę, gdy otwiera się typowanie.

function previewMatchday(): Matchday
{
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);

    return Matchday::create(['season_id' => $season->id, 'number' => 1, 'opponent' => 'Legia Warszawa', 'is_home' => true, 'kickoff_at' => now()->addDays(2)]);
}

test('a preview is published once when tipping opens', function () {
    $matchday = previewMatchday();

    expect(MatchPreview::tick())->toBe(1)
        ->and(MatchPreview::tick())->toBe(0);

    $news = News::where('matchday_id', $matchday->id)->sole();
    expect($news->kind)->toBe(News::PREVIEW)
        ->and($news->title)->toContain('Legia Warszawa')
        ->and($news->published_at)->not->toBeNull();
});

test('no preview when the module is off', function () {
    previewMatchday();
    Modules::set(Modules::MATCH_PREVIEWS, false);

    expect(MatchPreview::tick())->toBe(0)
        ->and(News::count())->toBe(0);
});

test('the preview article links to tipping with a relative link', function () {
    $article = MatchPreview::article(previewMatchday());

    expect($article['body'])->toContain('href="/tips"')
        ->and($article['body'])->not->toContain('nofollow');
});

test('no summary news before the matchday is settled', function () {
    previewMatchday();

    expect(MatchRecap::tick())->toBe(0)
        ->and(News::where('kind', News::RECAP)->count())->toBe(0);
});

test('a summary news shows the score and tip numbers as graphics, also for summaries written earlier', function () {
    $matchday = previewMatchday();
    $matchday->update(['lech_goals' => 2, 'opponent_goals' => 1, 'kickoff_at' => now()->subDay()]);
    $news = News::create(['matchday_id' => $matchday->id, 'kind' => News::RECAP, 'title' => 'Podsumowanie', 'body' => '<p>Tekst</p>', 'published_at' => now()]);

    expect(MatchRecap::stats($matchday))->toMatchArray(['home_goals' => 2, 'away_goals' => 1, 'result' => 'win']);

    $this->get(route('news.show', $news))
        ->assertOk()
        ->assertSee('2:1')
        ->assertSee(__('Victory'))
        ->assertSee(__('Exact score'));
});
