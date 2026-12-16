<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Wielkość trofeum zastępczego w gablocie w procentach wysokości półki (jak scale:<klucz> pucharów). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cabinet_placeholders', function (Blueprint $table) {
            $table->unsignedTinyInteger('scale')->default(100)->after('note');
        });
    }

    public function down(): void
    {
        Schema::table('cabinet_placeholders', function (Blueprint $table) {
            $table->dropColumn('scale');
        });
    }
};
