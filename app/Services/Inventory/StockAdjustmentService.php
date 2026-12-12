<?php

namespace App\Services\Inventory;

use App\Models\ActivityLog;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\User;
use App\Models\WarehouseLocation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockAdjustmentService
{
    public function __construct(
        private StockLedger $stockLedger,
        private QuantityPrecision $quantityPrecision,
    ) {}

    public function adjust(
        Product $product,
        WarehouseLocation $location,
        string $direction,
        string $quantity,
        User $performedBy,
        string $reason,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): InventoryMovement {
        return DB::transaction(function () use ($product, $location, $direction, $quantity, $performedBy, $reason, $ipAddress, $userAgent): InventoryMovement {
            $lockedProduct = Product::query()->lockForUpdate()->findOrFail($product->id);
            $lockedLocation = WarehouseLocation::query()->lockForUpdate()->findOrFail($location->id);

            if (! $lockedProduct->tracks_inventory) {
                throw ValidationException::withMessages([
                    'quantity' => 'Inventory tracking is disabled for this product.',
                ]);
            }

            if (! in_array($lockedLocation->location_type, [
                WarehouseLocation::TYPE_WAREHOUSE,
                WarehouseLocation::TYPE_STORE,
            ], true)) {
                throw ValidationException::withMessages([
                    'location_id' => 'Choose a warehouse or the retail store.',
                ]);
            }

            $lockedProduct->loadMissing('unit');
            $this->quantityPrecision->assertValid(
                $lockedProduct->unit->abbreviation,
                $quantity,
                'quantity',
            );

            $quantityMilliUnits = (int) round((float) $quantity * 1000);
            $changeMilliUnits = $direction === 'increase'
                ? $quantityMilliUnits
                : -$quantityMilliUnits;
            $currentMilliUnits = $this->stockLedger->availableMilliUnits($lockedProduct, $lockedLocation);
            $newStockMilliUnits = $currentMilliUnits + $changeMilliUnits;
            $change = $changeMilliUnits / 1000;
            $newStock = $newStockMilliUnits / 1000;

            $movement = $this->stockLedger->change(
                $lockedProduct,
                $lockedLocation,
                $changeMilliUnits,
                'adjustment',
                $performedBy,
                $reason,
                fromLocation: $changeMilliUnits < 0 ? $lockedLocation : null,
                toLocation: $changeMilliUnits > 0 ? $lockedLocation : null,
                previousQuantityMilliUnits: $currentMilliUnits,
                resultingQuantityMilliUnits: $newStockMilliUnits,
            );

            ActivityLog::query()->create([
                'user_id' => $performedBy->id,
                'action' => 'inventory.stock_adjusted',
                'subject_type' => Product::class,
                'subject_id' => $lockedProduct->id,
                'details' => [
                    'quantity_change' => $change,
                    'location_id' => $lockedLocation->id,
                    'stock_on_hand' => $newStock,
                    'notes' => $reason,
                ],
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
            ]);

            return $movement;
        });
    }
}
