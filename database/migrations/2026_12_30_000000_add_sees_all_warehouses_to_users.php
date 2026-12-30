<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * ONE EMPLOYEE OVERSEES BOTH WAREHOUSES (Alex, 2026-12-29): his own work is Tijuana's, and he looks after San Diego's pickups too. Off for
 * everybody; set here for him alone, and only if the account is exactly who we think it is. Otherwise nothing is set, and it is logged.
 */
return new class extends Migration
{
    private const USER = 10;

    public function up(): void
    {
        if (! Schema::hasColumn('users', 'sees_all_warehouses')) {
            Schema::table('users', fn (Blueprint $table) => $table->boolean('sees_all_warehouses')->default(false)->after('warehouse_location'));
        }

        $u = DB::table('users')->where('id', self::USER)->first(['name', 'role', 'team']);
        $first = strtolower(strtok(trim((string) $u?->name), ' ') ?: '');
        if ($u && $u->role === 'employee' && $u->team === 'warehouse' && $first === 'erick') {
            DB::table('users')->where('id', self::USER)->update(['sees_all_warehouses' => true]);
            Log::info('sees_all_warehouses: set for user ' . self::USER);
        } else {
            Log::warning('sees_all_warehouses: user ' . self::USER . ' is not the warehouse employee it was meant for, set for nobody', ['found' => (bool) $u, 'role' => $u?->role, 'team' => $u?->team]);
        }
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('sees_all_warehouses'));
    }
};
