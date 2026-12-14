<?php

use App\Enums\Permission;
use App\Enums\RoleName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission as PermissionModel;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Konta graczy na X (14.12.2026, App\Support\XAccounts): login wpisany i zweryfikowany przez osobę z uprawnieniem
 * x-verify, zgoda gracza na oznaczanie (domyślnie tak, wyłącza w profilu) i znacznik okna z informacją (raz).
 * Uprawnienie od razu dostaje Admin, inne role w panelu „Role i uprawnienia”.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'x_handle')) {
                $table->string('x_handle', 15)->nullable();
                $table->timestamp('x_verified_at')->nullable();
                $table->foreignId('x_verified_by')->nullable()->constrained('users')->nullOnDelete();
                $table->boolean('x_mentions')->default(true);
                $table->timestamp('x_notice_seen_at')->nullable();
            }
        });

        if (Schema::hasTable('permissions') && Schema::hasTable('roles')) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $permission = PermissionModel::firstOrCreate(['name' => Permission::XVerify->value, 'guard_name' => 'web']);
            Role::where('name', RoleName::Admin->value)->where('guard_name', 'web')->first()?->givePermissionTo($permission);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'x_handle')) {
                $table->dropConstrainedForeignId('x_verified_by');
                $table->dropColumn(['x_handle', 'x_verified_at', 'x_mentions', 'x_notice_seen_at']);
            }
        });
    }
};
