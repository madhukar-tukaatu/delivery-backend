<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        if (! Schema::hasColumn('shipments', 'deleted_at')) { Schema::table('shipments', fn (Blueprint $t) => $t->softDeletes()); }
        Schema::table('shipments', fn (Blueprint $t) => $t->string('unassigned_merchant_order_id')->nullable());
        Schema::create('return_runs', function (Blueprint $t) {
            $t->id(); $t->string('run_number')->unique(); $t->string('status')->default('assigned');
            $t->foreignId('branch_id')->constrained('branches');
            $t->foreignId('rider_id')->constrained('users');
            $t->timestamps();
        });
        Schema::create('shipment_returns', function (Blueprint $t) {
            $t->id(); $t->foreignId('shipment_id')->constrained('shipments');
            $t->foreignId('merchant_id')->constrained('merchants');
            $t->foreignId('return_run_id')->nullable()->constrained('return_runs');
            $t->string('store_return_id'); $t->string('tracking_number')->unique();
            $t->string('kind', 30)->default('customer_return'); $t->string('status', 40)->default('requested');
            $t->text('reason'); $t->json('items'); $t->json('evidence')->nullable();
            $t->json('route_branch_ids'); $t->unsignedInteger('route_index')->default(0);
            $t->foreignId('current_branch_id')->constrained('branches');
            $t->foreignId('next_branch_id')->nullable()->constrained('branches');
            $t->foreignId('rider_id')->nullable()->constrained('users');
            $t->timestamp('collected_at')->nullable(); $t->timestamp('customer_confirmed_at')->nullable();
            $t->timestamp('returned_at')->nullable();
            $t->decimal('reverse_shipping_fee', 12, 2)->default(0);
            $t->decimal('store_charge', 12, 2)->default(0); $t->decimal('express_charge', 12, 2)->default(0);
            $t->decimal('customer_charge', 12, 2)->default(0);
            $t->unsignedInteger('event_version')->default(0); $t->timestamps();
            $t->unique(['merchant_id', 'store_return_id']);
        });
        Schema::create('shipment_return_events', function (Blueprint $t) {
            $t->id(); $t->foreignId('shipment_return_id')->constrained('shipment_returns');
            $t->string('event'); $t->json('payload'); $t->timestamps();
        });
    }
    public function down(): void {
        Schema::table('shipments', fn (Blueprint $t) => $t->dropColumn('unassigned_merchant_order_id'));
        // Keep deleted_at: deployed databases may have had it before this migration.
        Schema::dropIfExists('shipment_return_events'); Schema::dropIfExists('shipment_returns'); Schema::dropIfExists('return_runs');
    }
};
