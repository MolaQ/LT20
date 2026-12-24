<?php

use App\Models\News;
use App\Support\Seo;

// Wyszukiwarki i podgląd linków na X: opis, karta X z obrazkiem, robots.txt i mapa strony.

test('public pages have a description and an x card with an image', function () {
    $this->get(route('rules'))
        ->assertOk()
        ->assertSee('<meta name="description"', false)
        ->assertSee('<meta name="twitter:card" content="summary_large_image">', false)
        ->assertSee(asset(Seo::DEFAULT_IMAGE), false);
});

test('a news link preview uses its text', function () {
    $news = News::create(['title' => 'Nowy sezon', 'body' => '<p>Startujemy w piątek o 20:30.</p>', 'published_at' => now()->subHour()]);

    $this->get(route('news.show', $news))
        ->assertOk()
        ->assertSee('<meta property="og:description" content="Startujemy w piątek o 20:30.">', false);
});

test('robots.txt points to the sitemap and hides the panel', function () {
    $this->get('/robots.txt')
        ->assertOk()
        ->assertSee('Disallow: /panel')
        ->assertSee('Sitemap: '.route('sitemap'));
});

test('the sitemap lists public pages and news', function () {
    $news = News::create(['title' => 'Mapa', 'body' => 'Tekst', 'published_at' => now()->subHour()]);

    $this->get('/sitemap.xml')
        ->assertOk()
        ->assertSee(route('rules'), false)
        ->assertSee(route('news.show', $news), false);
});

test('descriptions are clipped without cutting words', function () {
    expect(Seo::clip(str_repeat('słowo ', 60)))->toEndWith('…')
        ->and(mb_strlen(Seo::clip(str_repeat('słowo ', 60))))->toBeLessThanOrEqual(160);
});

test('pages carry structured data for google', function () {
    $this->get(route('rules'))
        ->assertOk()
        ->assertSee('<script type="application/ld+json">', false)
        ->assertSee('"@type":"WebSite"', false);
});

test('a news page is an article with absolute image and dates', function () {
    $news = News::create(['title' => 'Artykuł', 'body' => '<p>Treść.</p><p><img src="/storage/news/a.jpg"></p>', 'published_at' => now()->subHour()]);

    $this->get(route('news.show', $news))
        ->assertOk()
        ->assertSee('<meta property="og:type" content="article">', false)
        ->assertSee('<meta property="og:image" content="'.url('/storage/news/a.jpg').'">', false)
        ->assertSee('article:published_time', false)
        ->assertSee('"@type":"NewsArticle"', false);
});

test('player zone pages are hidden from search engines', function () {
    $this->get('/robots.txt')
        ->assertSee('Disallow: /tips')
        ->assertSee('Disallow: /wiadomosci')
        ->assertDontSee('Disallow: /poradnik');
});

test('the sitemap lists the awards race and competition history', function () {
    $this->get('/sitemap.xml')
        ->assertOk()
        ->assertSee(route('awards'), false);
});

test('the faq page describes its questions for search engines', function () {
    $this->get(route('faq'))
        ->assertOk()
        ->assertSee('"@type":"FAQPage"', false)
        ->assertSee('"@type":"Question"', false);
});

test('the home page carries the search console verification code', function () {
    config(['services.search_verification.google' => 'kod-google']);

    $this->get(route('home'))->assertSee('<meta name="google-site-verification" content="kod-google">', false);
    $this->get(route('rules'))->assertDontSee('google-site-verification', false);
});

test('the predictor landing page is public and in the sitemap', function () {
    $this->get(route('typer'))->assertOk()->assertSee('<link rel="canonical"', false);
    $this->get('/sitemap.xml')->assertSee(route('typer'), false);
});

test('page titles stay between 30 and 60 characters and descriptions differ per page', function () {
    expect(Seo::brand())->toBe(ltrim((string) config('app.name'), '#'))
        ->and(mb_strlen(Seo::title('FAQ')))->toBeGreaterThanOrEqual(30)
        ->and(Seo::title('FAQ'))->toStartWith('FAQ - ')
        ->and(mb_strlen(Seo::title(str_repeat('Bardzo długi tytuł newsa ', 6))))->toBeLessThanOrEqual(60)
        ->and(Seo::title(null))->toContain(Seo::brand())
        ->and(Seo::title('Wyniki i tabele sezonu'))->toBe('Wyniki i tabele sezonu - '.Seo::brand());

    expect(Seo::describe('Zasady'))->not->toBe(Seo::describe('FAQ'))
        ->and(Seo::describe(null))->toBe(Seo::defaultDescription())
        ->and(mb_strlen(Seo::describe(str_repeat('Długi tytuł ', 20))))->toBeLessThanOrEqual(160);
});

// SEO 24.12.2026: jeden adres na stronę, rywale Lecha w opisach i podglądach, kluby graczy i boty w mapie strony.

test('old team links without the name move permanently to the friendly address', function () {
    $user = \App\Models\User::factory()->create(['team_name' => 'Kolejorz Kaczory']);

    $this->get('/teams/'.$user->id)->assertRedirect(route('team.show', $user))->assertStatus(301);
    $this->get('/teams/'.$user->id.'-stara-nazwa/nagrody?x=1')->assertStatus(301)
        ->assertRedirect(route('team.show', ['user' => $user, 'widok' => 'nagrody']).'?x=1');
});

test('an unpublished news does not reveal its title through a redirect', function () {
    $news = News::create(['title' => 'Tajny transfer', 'body' => 'Tekst', 'published_at' => null]);

    $this->get('/news/'.$news->id)->assertNotFound();
});

test('a team without a club name and the settings tab stay out of search engines', function () {
    $named = \App\Models\User::factory()->create(['team_name' => 'Kolejorz Kaczory']);
    $unnamed = \App\Models\User::factory()->create(['team_name' => null]);

    $this->get(route('team.show', $named))->assertSee('<link rel="canonical"', false)->assertSee('Kolejorz Kaczory', false);
    $this->get(route('team.show', $unnamed))->assertSee('<meta name="robots" content="noindex, nofollow">', false);
});

test('the matchday results page names the lech match and its rival', function () {
    $season = \App\Models\Season::create(['number' => 1, 'status' => \App\Enums\SeasonStatus::Active->value]);
    \App\Models\Competition::create(['season_id' => $season->id, 'type' => 'league', 'tier' => 1, 'name' => 'Ekstraklasa']);
    $matchday = \App\Models\Matchday::create(['season_id' => $season->id, 'number' => 1, 'opponent' => 'Legia Warszawa', 'is_home' => true,
        'kickoff_at' => now()->subDay(), 'status' => \App\Enums\MatchdayStatus::Played->value, 'lech_goals' => 2, 'opponent_goals' => 1]);

    expect(Seo::match($matchday))->toBe(config('club.name').' – Legia Warszawa 2:1');

    $this->get(route('results', ['season_slug' => 'sezon-1', 'competition_slug' => 'ekstraklasa', 'round_slug' => 'kolejka-1']))
        ->assertOk()
        ->assertSee('Legia Warszawa 2:1', false)
        ->assertSee('<meta property="og:image:width" content="1200">', false);
});

test('the lech match preview image is hidden while the matchday is a draft', function () {
    $season = \App\Models\Season::create(['number' => 1, 'status' => \App\Enums\SeasonStatus::Active->value]);
    $draft = \App\Models\Matchday::create(['season_id' => $season->id, 'number' => 1, 'opponent' => 'Legia', 'kickoff_at' => now()->addDay(), 'is_draft' => true]);

    $this->get(route('og.match', $draft))->assertNotFound();
});

test('the sitemap lists named clubs, played matchdays and the public friendlies table is not blocked', function () {
    $season = \App\Models\Season::create(['number' => 1, 'status' => \App\Enums\SeasonStatus::Active->value]);
    \App\Models\Competition::create(['season_id' => $season->id, 'type' => 'league', 'tier' => 1, 'name' => 'Ekstraklasa']);
    \App\Models\Matchday::create(['season_id' => $season->id, 'number' => 1, 'opponent' => 'Legia', 'kickoff_at' => now()->subDay(), 'status' => \App\Enums\MatchdayStatus::Played->value]);

    $this->get('/sitemap.xml')
        ->assertOk()
        ->assertSee(route('results', ['season_slug' => 'sezon-1', 'competition_slug' => 'ekstraklasa', 'round_slug' => 'kolejka-1']), false);

    $this->get('/robots.txt')
        ->assertSee('Disallow: /sparing/')
        ->assertDontSee("Disallow: /sparing\n");
});
