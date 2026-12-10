<?php

use App\Support\Crest;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Środki herbów (10.12.2026): istniejące herby zostają bez symbolu. Symbol wybiera gracz w edytorze herbu.
 * Kolory, kształt i podział zostają bez zmian, więc rdzeń herbu (crest_core) też.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->whereNotNull('crest')->orderBy('id')->chunkById(200, function ($users) {
            foreach ($users as $user) {
                $crest = is_string($user->crest) ? json_decode($user->crest, true) : $user->crest;
                if (! is_array($crest) || ($crest['symbol'] ?? null) === Crest::NO_SYMBOL) {
                    continue;
                }
                $crest['symbol'] = Crest::NO_SYMBOL;
                DB::table('users')->where('id', $user->id)->update(['crest' => json_encode($crest)]);
            }
        });

        Cache::forget('crests.map');
    }

    public function down(): void
    {
        // Dawnych symboli nie odtwarzamy (były losowe i nie były widoczne).
    }
};
