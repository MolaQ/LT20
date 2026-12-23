<?php

namespace App\Providers;

use App\Models\User;
use App\Notifications\WelcomeGuide;
use App\Support\ClubSettings;
use App\Support\Comeback;
use App\Support\Players;
use App\Support\Premium;
use App\Support\PremiumSettings;
use App\Support\Referrals;
use App\Support\RequestMemory;
use App\Support\Seo;
use App\Translation\ClubTranslator;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Rules\Password;

/**
 * Ustawienia aplikacji przy starcie: daty niezmienne, blokada niszczących poleceń i reguły haseł na produkcji.
 */
class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Teksty z nazwami klubu i gry jako znaczniki (:club_gen, :game_name…), wypełniane z ustawień klubu (App\Support\ClubText).
        $this->app->extend('translator', function (Translator $translator) {
            $club = new ClubTranslator($translator->getLoader(), $translator->getLocale());
            $club->setFallback($translator->getFallback());

            return $club;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        // Po wdrożeniu nowej wersji (nowe pliki z public/build) przejście wire:navigate przeładowuje całą stronę,
        // zamiast zostawiać w przeglądarce stary JS (14.12.2026: nowy widok galerii działał ze starym skryptem).
        Vite::useScriptTagAttributes(['data-navigate-track' => 'reload']);
        Vite::useStyleTagAttributes(['data-navigate-track' => 'reload']);

        // Ustawienia klubu z panelu „Klub i marka” nadpisują config('club.*') (App\Support\ClubSettings).
        ClubSettings::apply();

        // Premium dla wszystkich i dni premium na start z panelu Wpłaty nadpisują config('premium.*') (App\Support\PremiumSettings).
        PremiumSettings::apply();

        // Opis i obrazek strony (App\Support\Seo) nie przechodzą na następne żądanie (kolejka, testy).
        $this->app->terminating(fn () => Seo::reset());

        // Każde zadanie z kolejki zaczyna ze świeżymi ustawieniami, także w stale działającym workerze (22.12.2026).
        Queue::before(fn () => RequestMemory::flush());

        // Nowe konto po potwierdzeniu adresu e-mail dostaje rolę User, od razu trafia na listę sezonu i dostaje premium na start,
        // a zapraszający premium za każdą trójkę potwierdzonych zaproszonych. Nowy gracz dostaje też mail powitalny (WelcomeGuide).
        Event::listen(Verified::class, function (Verified $event): void {
            if ($event->user instanceof User && Players::approveVerified($event->user)) {
                Premium::welcome($event->user);
                Referrals::reward($event->user);
                // Mail powitalny z trzema krokami i najbliższym meczem (onboarding, 15.12.2026).
                try {
                    $event->user->notify(new WelcomeGuide(Comeback::next()));
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
