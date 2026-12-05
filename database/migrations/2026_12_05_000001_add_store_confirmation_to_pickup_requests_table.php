<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pickup_requests')) {
            return;
        }

        Schema::table('pickup_requests', function (Blueprint $table): void {
            if (! Schema::hasColumn('pickup_requests', 'store_confirmed')) {
                $table->boolean('store_confirmed')->default(false)->after('status');
            }
            if (! Schema::hasColumn('pickup_requests', 'store_confirmation_status')) {
                $table->string('store_confirmation_status', 32)->nullable()->after('store_confirmed');
            }
            if (! Schema::hasColumn('pickup_requests', 'store_confirmed_at')) {
                $table->timestamp('store_confirmed_at')->nullable()->after('store_confirmation_status');
            }
            if (! Schema::hasColumn('pickup_requests', 'store_confirmed_by_name')) {
                $table->string('store_confirmed_by_name', 120)->nullable()->after('store_confirmed_at');
            }
            if (! Schema::hasColumn('pickup_requests', 'store_confirmed_shipments')) {
                $table->json('store_confirmed_shipments')->nullable()->after('store_confirmed_by_name');
            }
            if (! Schema::hasColumn('pickup_requests', 'store_confirmation_note')) {
                $table->text('store_confirmation_note')->nullable()->after('store_confirmed_shipments');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('pickup_requests')) {
            return;
        }

        Schema::table('pickup_requests', function (Blueprint $table): void {
            foreach ([
                'store_confirmation_note',
                'store_confirmed_shipments',
                'store_confirmed_by_name',
                'store_confirmed_at',
                'store_confirmation_status',
                'store_confirmed',
            ] as $col) {
                if (Schema::hasColumn('pickup_requests', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
