<?php

use App\Models\Friendly;
use App\Models\Matchday;
use App\Support\Friendlies;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Wyzwania sprzed zniesienia akceptacji (13.12.2026), które wciąż czekają na odpowiedź rywala: w nadchodzących kolejkach
 * przyjęte od razu (rywal traci wolne miejsce), a gdy się nie da (rywal nie ma już miejsca), odwołane. Dotąd czekały
 * do przydziału z puli 3 godziny przed meczem.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('friendlies')) {
            return;
        }

        $upcoming = Matchday::where('kickoff_at', '>', now())->pluck('id');
        $waiting = Friendly::with(['challenger', 'opponent', 'matchday'])->whereIn('matchday_id', $upcoming)
            ->where('status', Friendly::PENDING)->whereNotNull('opponent_id')->orderBy('id')->get();

        foreach ($waiting as $friendly) {
            try {
                if ($friendly->opponent === null) {
                    throw new DomainException('no opponent');
                }
                Friendlies::accept($friendly, $friendly->opponent, false);
            } catch (Throwable) {
                $friendly->update(['status' => Friendly::CANCELLED]);
            }
        }
    }

    public function down(): void
    {
        // Przyjętych sparingów nie cofamy.
    }
};
