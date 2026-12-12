<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table): void {
            $table->foreignId('service_job_id')
                ->nullable()
                ->after('customer_id')
                ->constrained('service_jobs')
                ->restrictOnDelete();
            $table->unique('service_job_id');
        });

        Schema::table('service_parts_used', function (Blueprint $table): void {
            $table->foreignId('warehouse_location_id')
                ->nullable()
                ->after('product_id')
                ->constrained('warehouse_locations')
                ->restrictOnDelete();
        });

        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->foreignId('service_job_id')
                ->nullable()
                ->after('product_id')
                ->constrained('service_jobs')
                ->nullOnDelete();
            $table->index(['service_job_id', 'created_at'], 'inventory_movements_service_job_created_index');
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->uuid('idempotency_key')->nullable()->after('sale_id');
            $table->decimal('tendered_amount', 14, 2)->default(0);
            $table->decimal('change_amount', 14, 2)->default(0);
            $table->unique(['sale_id', 'idempotency_key'], 'payments_sale_idempotency_unique');
        });
    }

    public function down(): void
    {
        throw new RuntimeException(
            'Service orders and payment idempotency data must be preserved; use a forward migration instead.',
        );
    }
};
