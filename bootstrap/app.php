<?php

use App\Enums\Permission;
use App\Http\Middleware\CanonicalSlug;
use App\Http\Middleware\RememberVisitSource;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\SiteMaintenance;
use App\Http\Middleware\TrackLastSeen;
use App\Http\Middleware\TrackPageView;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Powiadomienia od Przelewy24 przychodzą z ich serwera, bez tokenu CSRF (podpis sprawdza kontroler).
        $middleware->validateCsrfTokens(except: ['payments/przelewy24/status', 'email/przypomnienia/*', 'email/podsumowania/*']);

        // Tryb konserwacji z panelu admina (App\Support\Maintenance): admini widzą stronę, reszta przerwę techniczną.
        // Język strony (konto, sesja, przeglądarka) ustawiamy przed resztą, żeby komunikaty były w dobrym języku.
        $middleware->web(append: [SetLocale::class, SiteMaintenance::class]);

        // Odsłony stron publicznych do licznika w stopce (bez IP i ciasteczek) i źródło wejścia gościa (rejestracje według źródła).
        $middleware->web(append: [TrackPageView::class, RememberVisitSource::class]);

        // Ostatnia aktywność zalogowanego konta (kolumna „Ostatnio widziany” w panelu użytkowników).
        $middleware->web(append: [TrackLastSeen::class]);

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            // Stare adresy profili, newsów i zawodników (bez nazwy albo ze starą nazwą) przenoszą 301 na obecny (SEO 24.12.2026).
            'canonical' => CanonicalSlug::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (UnauthorizedException $e, Request $request) {
            // Zapytania Livewire i JSON zostawiamy w spokoju (zwykły 403).
            if ($request->expectsJson() || $request->hasHeader('X-Livewire')) {
                return null;
            }

            // Konto z dostępem do panelu wraca do panelu, reszta na stronę główną.
            $target = $request->user()?->can(Permission::DashboardAccess->value)
                ? route('dashboard')
                : route('home');

            return redirect($target)->with('error', __('You do not have access to this page.'));
        });
    })->create();
