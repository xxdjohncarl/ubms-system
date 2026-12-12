<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'service_job_id',
    'service_part_used_id',
    'product_id',
    'customer_id',
    'serial_number',
    'warranty_started_at',
    'warranty_period_months',
])]
class ServiceJobInstalledUnit extends Model
{
    protected function casts(): array
    {
        return [
            'warranty_started_at' => 'date',
        ];
    }

    public function serviceJob(): BelongsTo
    {
        return $this->belongsTo(ServiceJob::class);
    }

    public function servicePartUsed(): BelongsTo
    {
        return $this->belongsTo(ServicePartUsed::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
