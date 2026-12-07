<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('transport_vehicles')) {
            Schema::create('transport_vehicles', function (Blueprint $table): void {
                $table->id();
                $table->string('code', 32)->unique();
                $table->string('plate_number', 64)->unique();
                $table->string('name', 120);
                $table->string('vehicle_type', 32)->default('van'); // bike, van, pickup, truck, bus_cargo, flight, other
                $table->unsignedInteger('max_parcels')->default(50);
                $table->decimal('max_weight_kg', 10, 2)->default(250);
                $table->foreignId('assigned_driver_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('home_branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $table->string('status', 32)->default('active'); // active, on_trip, maintenance, inactive
                $table->string('fuel_type', 32)->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable('transport_fares')) {
            Schema::create('transport_fares', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 150);
                $table->foreignId('from_branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $table->foreignId('to_branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $table->unsignedBigInteger('route_id')->nullable();
                $table->string('vehicle_type', 32)->default('van');
                $table->string('pricing_mode', 32)->default('flat_trip'); // flat_trip, per_kg, per_parcel, hybrid
                $table->decimal('base_fare', 12, 2)->default(0);
                $table->decimal('per_kg_rate', 10, 2)->default(0);
                $table->decimal('per_parcel_rate', 10, 2)->default(0);
                $table->decimal('fuel_surcharge', 10, 2)->default(0);
                $table->decimal('estimated_hours', 5, 2)->nullable();
                $table->boolean('is_active')->default(true);
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }

        // Seed transport_manager role & permissions if Spatie tables exist
        if (Schema::hasTable('permissions') && Schema::hasTable('roles')) {
            $now = now();
            $perms = [
                'transport.view',
                'transport.manage',
                'transport.vehicles.manage',
                'transport.fares.manage',
                'transport.dispatch',
            ];

            foreach ($perms as $permName) {
                DB::table('permissions')->updateOrInsert(
                    ['name' => $permName, 'guard_name' => 'web'],
                    ['created_at' => $now, 'updated_at' => $now]
                );
            }

            DB::table('roles')->updateOrInsert(
                ['name' => 'transport_manager', 'guard_name' => 'web'],
                ['created_at' => $now, 'updated_at' => $now]
            );

            $roleId = DB::table('roles')
                ->where('name', 'transport_manager')
                ->where('guard_name', 'web')
                ->value('id');

            if ($roleId && Schema::hasTable('role_has_permissions')) {
                $tmPerms = array_merge($perms, [
                    'dashboard.view',
                    'transfers.view',
                    'transfers.manage',
                    'dispatches.view',
                    'dispatches.dispatch',
                    'pricing.transfer_lanes.manage',
                    'pricing.transfer_routes.manage',
                ]);
                $permIds = DB::table('permissions')
                    ->whereIn('name', $tmPerms)
                    ->where('guard_name', 'web')
                    ->pluck('id');

                foreach ($permIds as $pid) {
                    DB::table('role_has_permissions')->updateOrInsert(
                        ['permission_id' => $pid, 'role_id' => $roleId],
                        []
                    );
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('transport_fares');
        Schema::dropIfExists('transport_vehicles');
    }
};
