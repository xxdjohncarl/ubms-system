<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('activity_logs', function (Blueprint $table): void {
            $table->index('created_at', 'activity_logs_created_at_index');
        });

        Schema::table('service_jobs', function (Blueprint $table): void {
            $table->index('created_at', 'service_jobs_created_at_index');
        });

        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->index(['movement_type', 'created_at', 'product_id'], 'inventory_movements_type_date_product_index');
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->index(['sale_id', 'status'], 'payments_sale_status_index');
        });

        Schema::table('sale_items', function (Blueprint $table): void {
            $table->index(['sale_id', 'item_type', 'product_id'], 'sale_items_sale_type_product_index');
        });

        Schema::table('employees', function (Blueprint $table): void {
            $table->index('status', 'employees_status_index');
        });

        Schema::table('products', function (Blueprint $table): void {
            $table->index(['is_active', 'tracks_inventory', 'stock_on_hand'], 'products_active_inventory_stock_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropIndex('products_active_inventory_stock_index');
        });

        Schema::table('employees', function (Blueprint $table): void {
            $table->dropIndex('employees_status_index');
        });

        Schema::table('sale_items', function (Blueprint $table): void {
            $table->dropIndex('sale_items_sale_type_product_index');
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->dropIndex('payments_sale_status_index');
        });

        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->dropIndex('inventory_movements_type_date_product_index');
        });

        Schema::table('service_jobs', function (Blueprint $table): void {
            $table->dropIndex('service_jobs_created_at_index');
        });

        Schema::table('activity_logs', function (Blueprint $table): void {
            $table->dropIndex('activity_logs_created_at_index');
        });
    }
};
