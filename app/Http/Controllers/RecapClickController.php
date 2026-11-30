<?php

namespace App\Http\Controllers;

use App\Models\Matchday;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

/**
 * Przycisk z maila z podsumowaniem kolejki (podpisany link): zapisuje, że gracz z niego skorzystał (raz na kolejkę),
 * i przenosi do typowania albo wyników.
 */
class RecapClickController extends Controller
{
    public function __invoke(Matchday $matchday, User $user, string $to): RedirectResponse
    {
        DB::table('recap_clicks')->insertOrIgnore(['matchday_id' => $matchday->id, 'user_id' => $user->id, 'clicked_at' => now()]);

        return redirect()->route($to === 'tips' ? 'tips' : 'results');
    }
}
