<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Ikony trofeów Niebieskiego proporca (27.12.2026): złote koziołki (trofeum przechodnie) i srebrne (pamiątka)
 * z database/seeders/trophies na dysk public, jak TrophyIconsSeeder. Ikony wgranej w panelu nie nadpisuje.
 * Wysokość obu trofeów w gablocie ustawia się w panelu Hall of Fame.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('trophy_icons')) {
            return;
        }

        foreach (['pennant', 'pennant_keepsake'] as $key) {
            $source = database_path('seeders/trophies/'.$key.'.png');
            if (! is_file($source)) {
                continue;
            }
            $path = 'trophies/default-'.$key.'.png';
            $current = DB::table('trophy_icons')->where('key', $key)->value('path');
            if ($current !== null && $current !== $path) {
                continue;
            }
            Storage::disk('public')->put($path, (string) file_get_contents($source));
            if ($current === null) {
                DB::table('trophy_icons')->insert(['key' => $key, 'path' => $path, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        DB::table('trophy_icons')->whereIn('path', ['trophies/default-pennant.png', 'trophies/default-pennant_keepsake.png'])->delete();
    }
};
