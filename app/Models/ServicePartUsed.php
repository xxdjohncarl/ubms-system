<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'service_job_id',
    'product_id',
    'warehouse_location_id',
    'inventory_movement_id',
    'removed_at',
    'removed_by',
    'return_inventory_movement_id',
    'usage_type',
    'serial_numbers',
    'recorded_by',
    'quantity',
    'unit_cost',
    'notes',
])]
class ServicePartUsed extends Model
{
    protected $table = 'service_parts_used';

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'unit_cost' => 'decimal:2',
            'removed_at' => 'datetime',
            'serial_numbers' => 'array',
        ];
    }

    public function serviceJob(): BelongsTo
    {
        return $this->belongsTo(ServiceJob::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function warehouseLocation(): BelongsTo
    {
        return $this->belongsTo(WarehouseLocation::class);
    }

    public function inventoryMovement(): BelongsTo
    {
        return $this->belongsTo(InventoryMovement::class);
    }

    public function returnInventoryMovement(): BelongsTo
    {
        return $this->belongsTo(InventoryMovement::class, 'return_inventory_movement_id');
    }

    public function installedUnits(): HasMany
    {
        return $this->hasMany(ServiceJobInstalledUnit::class);
    }
}
