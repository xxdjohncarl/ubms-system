<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouse_locations', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name')->unique();
            $table->string('normalized_name')->unique();
            $table->string('location_type', 20)->index();
            $table->string('address')->nullable();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->text('remarks')->nullable();
            $table->timestamps();
        });

        $now = now();
        DB::table('warehouse_locations')->insert([
            [
                'code' => 'WH-001',
                'name' => 'Warehouse 1',
                'normalized_name' => 'warehouse 1',
                'location_type' => 'warehouse',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'WH-002',
                'name' => 'Warehouse 2',
                'normalized_name' => 'warehouse 2',
                'location_type' => 'warehouse',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'WH-003',
                'name' => 'Warehouse 3',
                'normalized_name' => 'warehouse 3',
                'location_type' => 'warehouse',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'STORE-001',
                'name' => 'Retail Store',
                'normalized_name' => 'retail store',
                'location_type' => 'store',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'TRANSIT-001',
                'name' => 'In Transit',
                'normalized_name' => 'in transit',
                'location_type' => 'transit',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        $storeId = DB::table('warehouse_locations')
            ->where('location_type', 'store')
            ->value('id');

        Schema::create('inventory_balances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('location_id')->constrained('warehouse_locations')->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->decimal('quantity', 14, 3)->default(0);
            $table->timestamps();
            $table->unique(['location_id', 'product_id'], 'inventory_balances_location_product_unique');
            $table->index(['product_id', 'location_id'], 'inventory_balances_product_location_index');
            $table->index(['location_id', 'quantity'], 'inventory_balances_location_quantity_index');
        });

        DB::table('inventory_balances')->insertUsing(
            ['location_id', 'product_id', 'quantity', 'created_at', 'updated_at'],
            DB::table('products')->selectRaw(
                '? as location_id, id as product_id, stock_on_hand as quantity, CURRENT_TIMESTAMP as created_at, CURRENT_TIMESTAMP as updated_at',
                [$storeId],
            ),
        );

        Schema::create('stock_transfers', function (Blueprint $table): void {
            $table->id();
            $table->string('transfer_number', 80)->unique();
            $table->uuid('idempotency_key')->unique();
            $table->date('transfer_date');
            $table->foreignId('source_location_id')->constrained('warehouse_locations')->restrictOnDelete();
            $table->foreignId('destination_location_id')->constrained('warehouse_locations')->restrictOnDelete();
            $table->string('status', 30)->default('pending');
            $table->text('remarks')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('dispatched_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at'], 'stock_transfers_status_created_index');
            $table->index(['source_location_id', 'created_at'], 'stock_transfers_source_created_index');
            $table->index(['destination_location_id', 'created_at'], 'stock_transfers_destination_created_index');
        });

        Schema::create('stock_transfer_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('stock_transfer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->decimal('quantity', 14, 3);
            $table->timestamps();
            $table->unique(['stock_transfer_id', 'product_id'], 'stock_transfer_items_transfer_product_unique');
            $table->index(['product_id', 'stock_transfer_id'], 'stock_transfer_items_product_transfer_index');
        });

        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->foreignId('from_location_id')->nullable()->after('product_id')
                ->constrained('warehouse_locations')->restrictOnDelete();
            $table->foreignId('to_location_id')->nullable()->after('from_location_id')
                ->constrained('warehouse_locations')->restrictOnDelete();
            $table->decimal('previous_quantity', 14, 3)->nullable();
            $table->decimal('resulting_quantity', 14, 3)->nullable();
            $table->index(['from_location_id', 'created_at'], 'inventory_movements_from_created_index');
            $table->index(['to_location_id', 'created_at'], 'inventory_movements_to_created_index');
            $table->index(['movement_type', 'created_at'], 'inventory_movements_type_created_index');
        });

        Schema::table('purchase_receipts', function (Blueprint $table): void {
            $table->foreignId('location_id')->nullable()->after('purchase_order_id')
                ->constrained('warehouse_locations')->restrictOnDelete();
            $table->index(['location_id', 'received_at'], 'purchase_receipts_location_received_index');
        });

        DB::table('purchase_receipts')->update(['location_id' => $storeId]);
        DB::table('inventory_movements')
            ->where('quantity', '>', 0)
            ->update(['to_location_id' => $storeId]);
        DB::table('inventory_movements')
            ->where('quantity', '<', 0)
            ->update(['from_location_id' => $storeId]);
    }

    public function down(): void
    {
        throw new RuntimeException(
            'Warehouse inventory stores physical stock allocations and transfer history; rollback is disabled to prevent data loss.',
        );
    }
};
