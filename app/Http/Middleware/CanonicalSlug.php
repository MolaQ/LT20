<?php

namespace App\Http\Middleware;

use App\Models\LechPlayer;
use App\Models\News;
use Closure;
use Illuminate\Contracts\Routing\UrlRoutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Jeden adres na stronę (SEO 24.12.2026): profil klubu, bota, news i strona zawodnika mają adres „id-nazwa”
 * (/teams/12-kolejorz-kaczory). Stary link bez nazwy (/teams/12) albo z nazwą sprzed zmiany przenosi na obecny
 * adres przekierowaniem 301, więc działa dalej, a wyszukiwarka nie widzi dwóch kopii tej samej strony.
 * Użycie w trasie: ->middleware('canonical:user,'.User::class): nazwa parametru i model. Strony Livewire dostają
 * parametr jeszcze jako tekst (model wiąże dopiero komponent), więc model wyszukujemy tu sami.
 */
class CanonicalSlug
{
    public function handle(Request $request, Closure $next, string $parameter, string $model): Response
    {
        $route = $request->route();
        if (! $request->isMethod('GET') || $route === null || $route->getName() === null) {
            return $next($request);
        }

        $raw = (string) $route->originalParameter($parameter);
        $canonical = $this->canonical($route->parameter($parameter), $model);
        if ($canonical === null || $raw === $canonical) {
            return $next($request);
        }

        $url = route($route->getName(), array_merge($route->originalParameters(), [$parameter => $canonical]));
        $query = $request->getQueryString();

        return redirect()->to($query ? $url.'?'.$query : $url, 301);
    }

    /**
     * Właściwy fragment adresu: klucz modelu („12-nazwa”), a dla zawodnika (bez własnego klucza) id i nazwisko.
     * Nieznane id: null, czyli bez przekierowania (strona sama odpowie 404).
     *
     * @param  class-string  $model
     */
    private function canonical(mixed $value, string $model): ?string
    {
        if (! $value instanceof UrlRoutable && is_scalar($value)) {
            if ($model === LechPlayer::class) {
                $player = LechPlayer::query()->find((int) $value, ['id', 'name']);

                return $player ? $player->id.'-'.Str::slug($player->name) : null;
            }
            $value = is_subclass_of($model, UrlRoutable::class) ? (new $model)->resolveRouteBinding((string) $value) : null;
        }

        // News przed publikacją: bez przekierowania, żeby adres nie zdradził tytułu (strona odpowie 404).
        if ($value instanceof News && ! $value->published_at?->isPast()) {
            return null;
        }

        return $value instanceof UrlRoutable ? (string) $value->getRouteKey() : null;
    }
}
