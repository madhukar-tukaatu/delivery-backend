<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('return_runs')) {
            Schema::create('return_runs', function (Blueprint $table): void {
                $table->id();
                $table->string('run_number', 32)->unique();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $table->foreignId('rider_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('vehicle_type', 32)->nullable();
                $table->string('vehicle_number', 64)->nullable();
                $table->string('status', 32)->default('open'); // open, assigned, in_progress, completed, closed, cancelled
                $table->unsignedInteger('expected_count')->default(0);
                $table->unsignedInteger('returned_count')->default(0);
                $table->unsignedInteger('failed_count')->default(0);
                $table->text('notes')->nullable();
                $table->timestamp('assigned_at')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('return_run_items')) {
            Schema::create('return_run_items', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('return_run_id')->constrained('return_runs')->cascadeOnDelete();
                $table->foreignId('shipment_id')->constrained('shipments')->cascadeOnDelete();
                $table->foreignId('merchant_id')->nullable()->constrained('merchants')->nullOnDelete();
                $table->unsignedInteger('sequence')->default(1);
                $table->string('status', 32)->default('queued'); // queued, in_progress, returned, failed, removed
                $table->string('receiver_name', 120)->nullable();
                $table->string('reason', 500)->nullable();
                $table->timestamp('returned_at')->nullable();
                $table->timestamp('failed_at')->nullable();
                $table->timestamps();

                $table->unique(['return_run_id', 'shipment_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('return_run_items');
        Schema::dropIfExists('return_runs');
    }
};
