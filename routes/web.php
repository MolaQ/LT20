<?php

use App\Enums\Permission;
use App\Http\Controllers\BannerController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\EmailRemindersController;
use App\Http\Controllers\FacebookController;
use App\Http\Controllers\LiveFeedController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\ManifestController;
use App\Http\Controllers\OgImageController;
use App\Http\Controllers\Przelewy24Controller;
use App\Http\Controllers\RecapClickController;
use App\Http\Controllers\SiteUpdateChunkController;
use App\Http\Controllers\SocialLoginController;
use App\Http\Controllers\SponsorController;
use App\Http\Controllers\VerifyLinkController;
use App\Http\Controllers\WidgetController;
use App\Models\Bot;
use App\Models\LechPlayer;
use App\Models\News;
use App\Models\User;
use App\Support\Sitemap;
use Illuminate\Support\Facades\Route;

// Strona publiczna
Route::livewire('/', 'pages::home.welcome')->name('home');

// Logowanie i rejestracja przez Google i X (App\Support\SocialLogin): wyjście do serwisu, powrót i „Ostatni krok” nowego gracza.
Route::get('auth/{provider}/redirect', [SocialLoginController::class, 'redirect'])->whereIn('provider', ['google', 'x'])->middleware('throttle:20,1')->name('social.redirect');
Route::get('auth/{provider}/callback', [SocialLoginController::class, 'callback'])->whereIn('provider', ['google', 'x'])->middleware('throttle:20,1')->name('social.callback');
Route::livewire('auth/ostatni-krok', 'pages::auth.social-finish')->middleware('guest')->name('social.finish');

// Strefa gracza na stronie głównej (bez panelu admina): typowanie i wyniki.
// Typowanie z przyjaznym adresem: /tips/kolejka-3/statystyki (obie części opcjonalne).
Route::livewire('tips/{matchday_slug?}/{tab_slug?}', 'pages::tips')
    ->where(['matchday_slug' => 'kolejka-[0-9]+', 'tab_slug' => '[a-z-]+'])
    ->middleware(['auth', 'verified'])
    ->name('tips');
// Wyniki z przyjaznym adresem: /results/sezon-2/ekstraklasa/kolejka-9 (wszystkie części opcjonalne).
Route::livewire('results/{season_slug?}/{competition_slug?}/{round_slug?}', 'pages::results')
    ->where(['season_slug' => 'sezon-[0-9]+', 'competition_slug' => '[a-z0-9-]+', 'round_slug' => 'kolejka-[0-9]+'])
    ->name('results');
// Statystyki premium (przebudowa 2.0): forma, serie, odznaki, „co jeśli” i mapa typów.
Route::livewire('my-stats', 'pages::my-stats')->middleware(['auth', 'verified'])->name('my-stats');
Route::livewire('na-zywo', 'pages::my-live')->middleware(['auth', 'verified'])->name('my-live');
Route::livewire('na-zywo/studio', 'pages::live-studio')->name('live-studio');
Route::livewire('na-zywo/mecz/{fixture}', 'pages::my-live')->whereNumber('fixture')->name('live-duel');
// Tabela sparingów sezonu (11.12.2026): zakładka „Sparingi” obok Ligi Legend w wynikach, dla każdego.
Route::livewire('sparingi/tabela/{season_slug?}', 'pages::friendlies-table')->where('season_slug', 'sezon-[0-9]+')->name('friendlies.table');
Route::livewire('sparingi', 'pages::friendlies')->middleware(['auth', 'verified'])->name('friendlies');
Route::livewire('sparing/{token}', 'pages::friendly-invite')->name('friendly.invite');
// Prywatne ligi znajomych (25.12.2026, moduł Modules::PRIVATE_LEAGUES): lista z zakładaniem, tabela ligi i link zaproszenia.
Route::livewire('ligi', 'pages::leagues')->middleware(['auth', 'verified'])->name('leagues');
Route::livewire('ligi/zaproszenie/{code}', 'pages::league-invite')->where('code', '[A-Za-z0-9]{4,12}')->name('leagues.invite');
Route::livewire('ligi/{league}', 'pages::league')->whereNumber('league')->middleware(['auth', 'verified'])->name('leagues.show');
Route::livewire('hall-of-fame', 'pages::hall-of-fame')->name('hall-of-fame');
Route::livewire('history/{key_slug?}', 'pages::history')->name('history');
Route::livewire('proporzec/{season_slug?}', 'pages::pennant')->where('season_slug', 'sezon-[0-9]+')->name('pennant');
Route::livewire('stars', 'pages::stars')->name('stars');
// Strona zawodnika: „Gdzie gra najlepiej?”, ranking drużyn, które go wystawiają (adres: id-nazwisko).
Route::livewire('stars/{slug}', 'pages::star-player')->where('slug', '[0-9]+(-[a-z0-9-]*)?')->middleware('canonical:slug,'.LechPlayer::class)->name('stars.player');
// Wyścig o nagrody indywidualne sezonu na żywo (MVP, Złota Piłka, Złoty But, Złote Rękawice, królowie strzelców).
// Nagrody z przyjaznym adresem: /nagrody/golden-boot zamiast ?nagroda=golden_boot (SEO 09.12.2026).
Route::livewire('nagrody/{award_slug?}', 'pages::awards')->where('award_slug', '[a-z-]+')->name('awards');
// Zakładki profilu w ścieżce (16.12.2026, przyjazne SEO): /teams/1-nazwa/nagrody zamiast ?widok=nagrody; stare linki przekierowuje mount.
// Adres bez nazwy albo ze starą nazwą (/teams/12, /bots/3) przenosi 301 na obecny „id-nazwa” (App\Http\Middleware\CanonicalSlug).
Route::livewire('teams/{user}/{widok?}', 'pages::team-profile')->where('widok', '[a-z]+')->middleware('canonical:user,'.User::class)->name('team.show');
Route::livewire('bots/{bot}', 'pages::bot-profile')->middleware('canonical:bot,'.Bot::class)->name('bot.show');
// Rywale Lecha (25.12.2026): lista i strona rywala z typami kibiców przed meczem, bilansem i najlepszymi typerami.
Route::livewire('rywale/{slug?}', 'pages::rivals')->where('slug', '[a-z0-9-]+')->name('rivals');
// Widżet dla stron kibiców (25.12.2026): strona z kodem do wklejenia i sam widżet w ramce (iframe).
Route::livewire('widzet', 'pages::widget')->name('widget');
Route::get('widzet/ramka', WidgetController::class)->name('widget.frame');
// Kolejki w kalendarzu telefonu (25.12.2026, App\Support\MatchdayCalendar): osobisty link do subskrypcji i plik jednej kolejki.
Route::get('kalendarz/{token}.ics', [CalendarController::class, 'feed'])->where('token', '[A-Za-z0-9]{40}')->name('calendar.feed');
Route::get('kalendarz/kolejka/{matchday}.ics', [CalendarController::class, 'matchday'])->whereNumber('matchday')->name('calendar.matchday');

// Premium i wsparcie (etap 15): cennik i płatność online, powiadomienia od Przelewy24 (bez CSRF, patrz bootstrap/app.php).
Route::livewire('support', 'pages::support')->name('support');

// Kreator pierwszej instalacji (App\Support\Installer): tylko dopóki nie ma administratora, potem 404.
Route::livewire('instalacja', 'pages::install')->name('install');
Route::livewire('rules', 'pages::rules')->name('rules');
Route::livewire('faq', 'pages::faq')->name('faq');
// Poradnik dla nowych graczy: typ, skład, pytania (16.11.2026).
Route::livewire('poradnik', 'pages::howto')->name('howto');
// Strona opisowa pod wyszukiwarki: czym jest typer Lecha i jak w niego grać (03.12.2026).
Route::livewire('typer-lecha-poznan', 'pages::typer')->name('typer');
Route::livewire('system', 'pages::system-feed')->name('system');
Route::livewire('news/{news}', 'pages::news-show')->middleware('canonical:news,'.News::class)->name('news.show');
// Wiadomości do administratora (02.12.2026) zamiast Biura skarg i wniosków (głosowanie nad nazwami botów usunięte).
Route::livewire('wiadomosci', 'pages::messages')->middleware('auth')->name('messages');
Route::redirect('office', 'wiadomosci', 301);
// Przełącznik języka (pl, en) z menu „Więcej”.
Route::post('locale/{locale}', LocaleController::class)->name('locale.switch');

// PWA: manifest z konfiguracji klubu i strona bez internetu (service worker: public/sw.js).
Route::get('manifest.webmanifest', ManifestController::class)->name('manifest');
// Wyniki na żywo (App\Support\LiveFeed): zapas, gdy pliku nie ma w public/live.
Route::get('live/{path}', LiveFeedController::class)->where('path', '(state|m[0-9]+/[0-9]+-[0-9]+/c[0-9]+)\.json')->name('live.feed');

// Grafika dla Instagrama (App\Support\Instagram): JPEG pod losową nazwą, dostępny tylko na czas publikacji.
Route::get('media/ig/{name}', [FacebookController::class, 'instagramImage'])->where('name', '[A-Za-z0-9]{40}\.jpg')->name('instagram.image');

// Obrazki podglądu linków (og:image) rysowane na serwerze: tabela po kolejce i profil drużyny.
Route::get('og/tabela/{competition}/{round}.png', [OgImageController::class, 'table'])->whereNumber('round')->name('og.table');
Route::get('og/druzyna/{user}.png', [OgImageController::class, 'team'])->name('og.team');
Route::get('og/herb/{user}.png', [OgImageController::class, 'crest'])->name('og.crest');
Route::get('og/rywal/{slug}.png', [OgImageController::class, 'rival'])->where('slug', '[a-z0-9-]+')->name('og.rival');
// Profil bota i mecz Lecha z kolejki (zapowiedź z rywalem i datą albo wynik) jako podgląd linku (SEO 24.12.2026).
Route::get('og/bot/{bot}.png', [OgImageController::class, 'bot'])->name('og.bot');
Route::get('og/kibice/{matchday}.png', [OgImageController::class, 'crowd'])->whereNumber('matchday')->name('og.crowd');
Route::get('og/sezon/{user}/{season}/{format}.png', [OgImageController::class, 'season'])->whereNumber('season')->whereIn('format', ['x', 'post', 'story'])->name('og.season');
Route::get('og/mecz/{matchday}.png', [OgImageController::class, 'match'])->whereNumber('matchday')->name('og.match');
Route::view('offline', 'offline')->name('offline');

// Wypisanie z maili przypominających o kolejce (podpisany link z maila, bez logowania).
Route::match(['get', 'post'], 'email/przypomnienia/{user}/wypisz', EmailRemindersController::class)
    ->middleware('signed')->name('email.reminders.off');
Route::match(['get', 'post'], 'email/podsumowania/{user}/wypisz', EmailRemindersController::class)
    ->middleware('signed')->name('email.recap.off');
// Przycisk w mailu z podsumowaniem kolejki: liczy kliknięcie i przenosi do gry.
Route::get('email/podsumowania/{matchday}/{user}/{to}', RecapClickController::class)
    ->whereIn('to', ['tips', 'results'])->middleware('signed')->name('email.recap.open');

// Rotator banerów partnerów: kliknięcie z przekierowaniem, wyświetlenia z rotatora i statystyki partnera.
Route::get('b/{campaign}', [BannerController::class, 'click'])->whereNumber('campaign')->name('banner.click');
Route::post('b/views', [BannerController::class, 'views'])->middleware('throttle:60,1')->name('banner.views');
// Blok partnera rozgrywek: kliknięcie liczone i przekierowane na stronę partnera.
// Potwierdzenie e-maila przyciskiem z maila (podpisany link, bez logowania).
Route::get('email/potwierdz/{id}/{hash}', VerifyLinkController::class)
    ->whereNumber('id')
    ->middleware(['signed', 'throttle:6,1'])
    ->name('verification.link');

Route::get('p/{sponsor}', [SponsorController::class, 'click'])->whereNumber('sponsor')->name('sponsor.click');
Route::livewire('partner/{token}', 'pages::partner-stats')->name('partner.stats');

Route::post('payments/przelewy24/status', [Przelewy24Controller::class, 'status'])->name('przelewy24.status');

// Panel: wejście tylko z uprawnieniem dashboard-access (Admin ma je zawsze)
Route::middleware(['auth', 'verified', 'permission:'.Permission::DashboardAccess->value])->group(function () {
    Route::livewire('panel', 'pages::dashboard.stats')
        ->name('dashboard');
    // Zarządzanie rozgrywkami
    Route::livewire('panel/seasons', 'pages::dashboard.seasons')
        ->middleware('permission:'.Permission::SeasonList->value)
        ->name('dashboard.seasons');
    Route::livewire('panel/matchdays', 'pages::dashboard.matchdays')
        ->middleware('permission:'.Permission::SeasonList->value)
        ->name('dashboard.matchdays');
    Route::get('panel/matchdays/{matchday}/grafika/{format}', [OgImageController::class, 'matchday'])
        ->middleware('permission:'.Permission::SeasonList->value)
        ->whereIn('format', ['post', 'story'])
        ->name('dashboard.matchday-graphic');
    Route::livewire('panel/lech-calendar', 'pages::dashboard.lech-calendar')
        ->middleware('permission:'.Permission::SeasonList->value)
        ->name('dashboard.lech-calendar');
    Route::livewire('panel/lech-calendar/{lechMatch}/report', 'pages::dashboard.lech-match-report')
        ->middleware('permission:'.Permission::SeasonList->value)
        ->name('dashboard.lech-match-report');
    Route::livewire('panel/rivals', 'pages::dashboard.rivals')
        ->middleware('permission:'.Permission::SeasonList->value)
        ->name('dashboard.rivals');
    Route::livewire('panel/season-teams', 'pages::dashboard.season-teams')
        ->middleware('permission:'.Permission::SeasonList->value)
        ->name('dashboard.season-teams');
    Route::livewire('panel/bots', 'pages::dashboard.bots')
        ->middleware('permission:'.Permission::SeasonList->value)
        ->name('dashboard.bots');
    Route::livewire('panel/fixtures', 'pages::dashboard.fixtures')
        ->middleware('permission:season-list')
        ->name('dashboard.fixtures');
    Route::livewire('panel/competitions', 'pages::dashboard.competitions')
        ->middleware('permission:season-list')
        ->name('dashboard.competitions');
    Route::livewire('panel/next-season', 'pages::dashboard.next-season')
        ->middleware('permission:season-list')
        ->name('dashboard.next-season');
    Route::livewire('panel/european-qualification', 'pages::dashboard.european-qualification')
        ->middleware('permission:season-list')
        ->name('dashboard.european-qualification');
    Route::livewire('panel/checklist', 'pages::dashboard.checklist')
        ->middleware('permission:season-list')
        ->name('dashboard.checklist');
    Route::livewire('panel/lech-squad', 'pages::dashboard.lech-squad')
        ->middleware('permission:season-list')
        ->name('dashboard.lech-squad');
    Route::livewire('panel/tips', 'pages::dashboard.tips-overview')
        ->middleware('permission:season-list')
        ->name('dashboard.tips');
    Route::livewire('panel/graphics', 'pages::dashboard.matchday-graphics')
        ->middleware('permission:season-list')
        ->name('dashboard.matchday-graphics');
    Route::livewire('panel/player-graphics', 'pages::dashboard.player-graphics')
        ->middleware('permission:season-list')
        ->name('dashboard.player-graphics');
    Route::livewire('panel/promo-graphics', 'pages::dashboard.promo-graphics')
        ->middleware('permission:season-list')
        ->name('dashboard.promo-graphics');
    Route::livewire('panel/summary', 'pages::dashboard.matchday-summary')
        ->middleware('permission:season-list')
        ->name('dashboard.matchday-summary');
    Route::livewire('panel/matchday-wizard', 'pages::dashboard.matchday-wizard')
        ->middleware('permission:season-list')
        ->name('dashboard.matchday-wizard');
    Route::livewire('panel/questions', 'pages::dashboard.questions')
        ->middleware('permission:season-list')
        ->name('dashboard.questions');
    Route::livewire('panel/results', 'pages::dashboard.results')
        ->middleware('permission:season-list')
        ->name('dashboard.results');
    Route::livewire('panel/sponsors', 'pages::dashboard.sponsors')
        ->middleware('permission:season-list')
        ->name('dashboard.sponsors');
    Route::livewire('panel/banners', 'pages::dashboard.banners')
        ->middleware('permission:season-list')
        ->name('dashboard.banners');
    Route::livewire('panel/hall-of-fame', 'pages::dashboard.hall-of-fame')
        ->middleware('permission:season-list')
        ->name('dashboard.hall-of-fame');
    // Gablota trofeów (16.12.2026) jest teraz częścią Hall of Fame; stary adres przekierowuje.
    Route::redirect('panel/cabinet', '/panel/hall-of-fame#gablota');
    Route::livewire('panel/crests', 'pages::dashboard.crests')
        ->middleware('permission:season-list')
        ->name('dashboard.crests');
    Route::livewire('panel/modules', 'pages::dashboard.modules')
        ->middleware('permission:season-list')
        ->name('dashboard.modules');
    Route::livewire('panel/designation-settings', 'pages::dashboard.designation-settings')
        ->middleware('permission:season-list')
        ->name('dashboard.designation-settings');
    Route::livewire('panel/competition-colors', 'pages::dashboard.competition-colors')
        ->middleware('permission:season-list')
        ->name('dashboard.competition-colors');
    Route::livewire('panel/news', 'pages::dashboard.news')
        ->middleware('permission:'.Permission::NewsCreate->value)
        ->name('dashboard.news');
    Route::livewire('panel/guide', 'pages::dashboard.guide')
        ->middleware('permission:'.Permission::NewsCreate->value)
        ->name('dashboard.guide');
    // Zarządzanie rolami i użytkownikami: nadal tylko Admin
    Route::livewire('panel/roles', 'pages::dashboard.roles')
        ->middleware('role:Admin')
        ->name('dashboard.roles');

    Route::livewire('panel/users', 'pages::dashboard.users')
        ->middleware('role:Admin')
        ->name('dashboard.users');

    Route::livewire('panel/automats', 'pages::dashboard.automats')
        ->middleware('role:Admin')
        ->name('dashboard.automats');

    Route::livewire('panel/sparingi', 'pages::dashboard.friendlies')
        ->middleware('role:Admin')
        ->name('dashboard.friendlies');

    // Media społecznościowe (App\Support\Facebook, App\Support\Instagram): podłączenie, automatyczne wpisy, galeria i plan.
    // Adresy panel/facebook/* zostają, bo adres powrotu z logowania jest wpisany w aplikacji Meta.
    Route::livewire('panel/media', 'pages::dashboard.social')
        ->middleware('role:Admin')
        ->name('dashboard.social');
    Route::redirect('panel/facebook', '/panel/media');
    // Konta graczy na X (App\Support\XAccounts, 14.12.2026): weryfikują osoby z uprawnieniem x-verify.
    Route::livewire('panel/konta-x', 'pages::dashboard.x-accounts')
        ->middleware('permission:'.Permission::XVerify->value)
        ->name('dashboard.x-accounts');
    // Kolejka ręcznej publikacji na X (App\Support\XQueue, 11.12.2026): grafiki po kolejce i promocja gry.
    Route::livewire('panel/x', 'pages::dashboard.x-queue')
        ->middleware('role:Admin')
        ->name('dashboard.x-queue');
    // Kanał WhatsApp (App\Support\WhatsAppQueue, 25.12.2026): wpisy do ręcznego udostępnienia na kanale.
    Route::livewire('panel/whatsapp', 'pages::dashboard.whatsapp')
        ->middleware('role:Admin')
        ->name('dashboard.whatsapp');
    Route::get('panel/facebook/polacz', [FacebookController::class, 'connect'])
        ->middleware('role:Admin')
        ->name('dashboard.facebook.connect');
    Route::get('panel/facebook/callback', [FacebookController::class, 'callback'])
        ->middleware('role:Admin')
        ->name('dashboard.facebook.callback');
    // Threads (App\Support\Threads, 15.12.2026): logowanie kontem Threads gry i powrót.
    Route::get('panel/threads/polacz', [FacebookController::class, 'threadsConnect'])
        ->middleware('role:Admin')
        ->name('dashboard.threads.connect');
    Route::get('panel/threads/callback', [FacebookController::class, 'threadsCallback'])
        ->middleware('role:Admin')
        ->name('dashboard.threads.callback');
    Route::post('panel/facebook/wpis', [FacebookController::class, 'publish'])
        ->middleware(['role:Admin', 'throttle:20,1'])
        ->name('dashboard.facebook.publish');
    Route::post('panel/facebook/plan', [FacebookController::class, 'schedule'])
        ->middleware(['role:Admin', 'throttle:20,1'])
        ->name('dashboard.facebook.schedule');
    Route::get('panel/facebook/plan/{schedule}/obraz', [FacebookController::class, 'scheduleImage'])
        ->middleware('role:Admin')
        ->name('dashboard.facebook.schedule-image');

    Route::livewire('panel/wiadomosci', 'pages::dashboard.messages')
        ->middleware('role:Admin')
        ->name('dashboard.messages');

    Route::livewire('panel/statistics', 'pages::dashboard.site-statistics')
        ->middleware('role:Admin')
        ->name('dashboard.site-statistics');
    Route::livewire('panel/notification-stats', 'pages::dashboard.notification-stats')
        ->middleware('role:Admin')
        ->name('dashboard.notification-stats');
    Route::livewire('panel/club', 'pages::dashboard.club-settings')
        ->middleware('role:Admin')
        ->name('dashboard.club-settings');
    Route::livewire('panel/site-colors', 'pages::dashboard.site-colors')
        ->middleware('role:Admin')
        ->name('dashboard.site-colors');
    Route::livewire('panel/maintenance', 'pages::dashboard.maintenance')
        ->middleware('role:Admin')
        ->name('dashboard.maintenance');
    // Aktualizacja strony z paczki zip: wgranie w kawałkach, zatwierdzenie hasłem, instalacja przez cron.
    Route::livewire('panel/site-update', 'pages::dashboard.site-update')
        ->middleware('role:Admin')
        ->name('dashboard.site-update');
    Route::post('panel/site-update/chunk', SiteUpdateChunkController::class)
        ->middleware('role:Admin')
        ->name('dashboard.site-update.chunk');

    Route::livewire('panel/payments', 'pages::dashboard.payments')
        ->middleware('role:Admin')
        ->name('dashboard.payments');

    Route::livewire('panel/team-requests', 'pages::dashboard.team-requests')
        ->middleware('permission:'.Permission::TeamChangeName->value)
        ->name('dashboard.team-requests');

    Route::livewire('panel/logs', 'pages::dashboard.logs')
        ->middleware('permission:'.Permission::LogView->value)
        ->name('dashboard.logs');
});

// Wyszukiwarki: robots.txt z adresem mapy strony i mapa stron publicznych (App\Support\Sitemap).
Route::get('robots.txt', fn () => response(Sitemap::robots(), 200, ['Content-Type' => 'text/plain; charset=UTF-8']))->name('robots');
Route::get('sitemap.xml', fn () => response(Sitemap::xml(), 200, ['Content-Type' => 'application/xml; charset=UTF-8']))->name('sitemap');

// Stare adresy panelu (/dashboard/...) prowadzą do nowych (/panel/...); nazwy tras zostały dashboard.*.
Route::get('dashboard/{path?}', fn (?string $path = null) => redirect(url('panel'.($path ? '/'.$path : '')), 301))
    ->where('path', '.*');

require __DIR__.'/settings.php';
