<?php

use Illuminate\Database\Migrations\Migration;

/**
 * Kiedyś dopisywała do zasad pozycję „Szanse na zwycięstwo”. Szanse zostały same procenty (04.12.2026), więc nic nie robi;
 * pozycję usuwa 2026_12_04_000010_remove_chance_rule_from_guide.
 */
return new class extends Migration
{
    public function up(): void {}

    public function down(): void {}
};
