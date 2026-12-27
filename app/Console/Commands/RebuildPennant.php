<?php

namespace App\Console\Commands;

use App\Models\Season;
use App\Support\Pennant;
use Illuminate\Console\Command;

/**
 * Przelicza historię Niebieskiego proporca (App\Support\Pennant) od 1. kolejki: bieżący sezon albo sezon o podanym
 * numerze. Na co dzień robi to krok „pennant” po rozliczeniu kolejki (RecalcSteps).
 */
class RebuildPennant extends Command
{
    protected $signature = 'pennant:rebuild {season? : numer sezonu, domyślnie bieżący}';

    protected $description = 'Rebuild the Blue pennant history of a season';

    public function handle(): int
    {
        $number = $this->argument('season');
        $season = $number !== null ? Season::where('number', (int) $number)->first() : Season::current();
        if ($season === null) {
            $this->error('Season not found.');

            return self::FAILURE;
        }

        $rounds = Pennant::rebuild($season);
        $this->info(sprintf('Blue pennant: %d matchdays saved for season %d.', $rounds, $season->number));

        return self::SUCCESS;
    }
}
