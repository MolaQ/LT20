<?php

use App\Support\Automats;
use App\Support\Comeback;
use App\Support\Crests;
use App\Support\Departures;
use App\Support\EveMail;
use App\Support\LiveFeed;
use App\Support\MatchPreview;
use App\Support\MatchRecap;
use App\Support\Premium;
use App\Support\Push;
use App\Support\RecalcSteps;
use App\Support\RecapMail;
use App\Support\SocialAutoPost;
use App\Support\SocialSchedules;
use App\Support\Squad;
use App\Support\Threads;
use App\Support\Unverified;
use App\Support\WhatsAppQueue;
use App\Support\YearSeasons;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Premium (etap 15): po dacie wygaśnięcia rola Premium znika. Harmonogram wymaga uruchamiania
// „php artisan schedule:run” co minutę (na Windowsie: Harmonogram zadań).
Artisan::command('premium:expire', function () {
    $this->info('Premium expired: '.Premium::expire());
})->purpose('Remove the Premium role after its expiry date');

Schedule::command('premium:expire')->hourly();

// Kondycja (18.12.2026): co godzinę ze składów zaplanowanych kolejek wypadają zawodnicy bez kreski baterii w chwili gwizdka
// (np. po przesunięciu meczu albo zmianie progów w ustawieniach). Zmiana daty kolejki robi to od razu (Matchday::booted).
Artisan::command('squad:drop-resting', function () {
    $this->info('Dropped picks: '.Squad::dropResting());
})->purpose('Remove picked players who will have no battery bar at the kickoff');

Schedule::command('squad:drop-resting')->hourly()->withoutOverlapping();

// Statusy zawodników (19.12.2026): niedostępny z datą powrotu (np. koniec wypożyczenia) sam wraca na „dostępny”.
Artisan::command('squad:return-due', function () {
    $this->info('Players back: '.Departures::returnDue());
})->purpose('Make unavailable Lech players available again on their return date');

Schedule::command('squad:return-due')->hourly()->withoutOverlapping();

// Trofea pór roku (25.12.2026): po końcu pory roku przelicza Hall of Fame sezonu jej ostatniej kolejki, jeśli trofeum
// nie zostało jeszcze zapisane (np. pora skończyła się już po zakończeniu sezonu albo w przerwie między kolejkami).
Artisan::command('trophies:year-seasons {--report : Show every season of the year with its matchdays and winners}', function () {
    $this->info('Seasons recalculated: '.YearSeasons::settleEnded());
    if ($this->option('report')) {
        $this->table(['Season of the year', 'Matchdays', 'Ended', 'Leader / winner', 'In Hall of Fame'],
            array_map(fn (array $r) => [$r['period'], $r['matchdays'], $r['ended'] ? 'yes' : 'no', $r['winners'], $r['saved'] ? 'yes' : 'no'], YearSeasons::report()));
    }
})->purpose('Award the seasons of the year trophies after a season of the year ends');

Schedule::command('trophies:year-seasons')->dailyAt('00:30')->withoutOverlapping();

// Kolejka zadań (etap F: przeliczenie kolejki w tle z paskiem postępu). Na hostingu współdzielonym bez procesów w tle
// zadania wykonuje ten sam cron co harmonogram: co minutę worker kończy pracę, gdy kolejka jest pusta.
// Na VPS z Supervisorem ustaw QUEUE_VIA_SCHEDULER=false i uruchom stały „php artisan queue:work”.
// Blokada workera wygasa po 15 minutach (dłużej niż najdłuższe zadanie, 10 min), a nie po domyślnych 24 godzinach:
// proces zabity przez hosting nie może zatrzymać kolejki na całą dobę (13.12.2026).
if (config('queue.via_scheduler') && config('queue.default') !== 'sync') {
    Schedule::command('queue:work --stop-when-empty --max-time=55 --tries=1')
        ->everyMinute()
        ->withoutOverlapping(15)
        ->runInBackground();
}

// Przerwane przeliczenie kolejki (App\Support\RecalcSteps, 22.12.2026): dokańcza Hall of Fame, statystyki, odznaki i kontrolę.
Artisan::command('matchday:resume', function () {
    $this->info('Matchdays finished: '.RecalcSteps::resumeStale());
})->purpose('Finish the steps after a matchday recalculation that were interrupted');

Schedule::command('matchday:resume')->everyFiveMinutes()->withoutOverlapping(15);

// Powiadomienia push (App\Support\Push): „typowanie otwarte” i przypomnienie 2 godziny przed pierwszym gwizdkiem.
Artisan::command('push:matchdays', function () {
    $this->info('Push notifications sent: '.Push::tick());
})->purpose('Send matchday push notifications (tipping open, last call)');

Schedule::command('push:matchdays')->everyFiveMinutes()->withoutOverlapping();

// Kanał WhatsApp (App\Support\WhatsAppQueue, 25.12.2026): push do admina, gdy wpis czeka na udostępnienie.
Artisan::command('whatsapp:notify', function () {
    $this->info('WhatsApp reminders sent: '.WhatsAppQueue::tick());
})->purpose('Tell admins that a WhatsApp channel post is waiting to be shared');

Schedule::command('whatsapp:notify')->everyFiveMinutes()->withoutOverlapping();

// Przypomnienie e-mailem przed meczem (App\Support\EveMail): termin wybiera gracz, tylko gdy nie dociera do niego push.
Artisan::command('mail:matchdays', function () {
    $this->info('Reminder emails sent: '.EveMail::tick());
})->purpose('Email players who have not tipped the next matchday yet');

Schedule::command('mail:matchdays')->everyFiveMinutes()->withoutOverlapping();

// Podsumowanie kolejki e-mailem rano po meczu (App\Support\RecapMail).
Artisan::command('mail:recaps', function () {
    $this->info('Recap emails sent: '.RecapMail::tick());
})->purpose('Email players the summary of the last settled matchday');

Schedule::command('mail:recaps')->everyFiveMinutes()->withoutOverlapping();

// Mail „wróć do gry” dla tych, którzy porzucili grę (App\Support\Comeback): raz dziennie o 18:00, przed najbliższą kolejką.
Artisan::command('mail:comeback', function () {
    $this->info('Comeback emails sent: '.Comeback::tick());
})->purpose('Email players who left the game before the next matchday');

Schedule::command('mail:comeback')->dailyAt('18:00')->withoutOverlapping();

// Threads (App\Support\Threads): token logowania ważny 60 dni, odświeżany raz dziennie, gdy minął tydzień.
Artisan::command('threads:refresh', function () {
    $this->info(Threads::refresh() ? 'Threads token refreshed.' : 'Nothing to refresh.');
})->purpose('Refresh the Threads access token before it expires');

Schedule::command('threads:refresh')->dailyAt('04:20')->withoutOverlapping();

// Herby drużyn (App\Support\Crests): przydział wszystkim naraz (zwykle herb dostaje się przy pierwszym wyświetleniu).
Artisan::command('crests:fill', function () {
    $this->info('New crests: '.Crests::fill());
})->purpose('Assign crests to players and bots that do not have one yet');

// Strona gry na Facebooku (App\Support\SocialAutoPost): wpis „typowanie otwarte” i tabela po kolejce, każdy raz na kolejkę,
// oraz zaplanowane wpisy z panelu i podglądu grafiki (App\Support\SocialSchedules).
Artisan::command('social:publish', function () {
    $this->info('Facebook posts published: '.(SocialAutoPost::tick() + SocialSchedules::due()));
})->purpose('Publish the automatic Facebook posts (tipping open, table after the matchday)');

Schedule::command('social:publish')->everyFiveMinutes()->withoutOverlapping();

// Zapowiedź kolejki jako news (App\Support\MatchPreview): raz na kolejkę, gdy otwiera się typowanie (moduł „Zapowiedzi kolejek”).
Artisan::command('news:previews', function () {
    $this->info('Matchday previews published: '.MatchPreview::tick());
})->purpose('Publish a news preview of the next matchday when tipping opens');

Schedule::command('news:previews')->everyFifteenMinutes()->withoutOverlapping();

// Podsumowanie kolejki jako news (App\Support\MatchRecap): raz na kolejkę, po rozliczeniu (moduł „Podsumowania kolejek”).
Artisan::command('news:recaps', function () {
    $this->info('Matchday summaries published: '.MatchRecap::tick());
})->purpose('Publish the matchday summary as a news item after the matchday is settled');

Schedule::command('news:recaps')->everyFifteenMinutes()->withoutOverlapping();

// Stare odsłony stron (App\Models\PageView, ok. 13 miesięcy) i inne modele z Prunable.
Schedule::command('model:prune')->daily();

// Automaty (App\Support\Automats): o ustawionej porze przed pierwszym gwizdkiem typują, wybierają skład i odpowiadają na pytania.
Artisan::command('automats:run', function () {
    $this->info('Automats played: '.Automats::run());
})->purpose('Let the automat teams tip, pick a squad and answer questions before kickoff');

Schedule::command('automats:run')->everyMinute()->withoutOverlapping();

// Konta bez potwierdzonego maila (App\Support\Unverified): przypomnienie po dobie, porzucone konta znikają po tygodniu.
Artisan::command('users:unverified', function () {
    $this->info('Reminders sent: '.Unverified::remind());
    $this->info('Abandoned accounts deleted: '.Unverified::cleanup());
})->purpose('Remind about the email confirmation and delete abandoned sign-ups');

Schedule::command('users:unverified')->hourly()->withoutOverlapping();

// Wyniki na żywo jako pliki JSON (App\Support\LiveFeed): co minutę etap meczu w live/state.json, a po przeliczeniu kolejki
// „nie na żywo”. Pełne przeliczenie idzie od razu po każdej zmianie admina (LiveScore::touch), tu tylko jako zapas.
Artisan::command('live:feed', function () {
    LiveFeed::tick();
    $this->info('Live feed checked');
})->purpose('Refresh the live score files (stage of the match, end of the live matchday)');

Schedule::command('live:feed')->everyMinute()->withoutOverlapping();
