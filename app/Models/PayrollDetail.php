<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'payroll_id',
    'component_type',
    'description',
    'amount',
    'calculation_data',
])]
class PayrollDetail extends Model
{
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'calculation_data' => 'array',
        ];
    }

    public function payroll(): BelongsTo
    {
        return $this->belongsTo(Payroll::class);
    }
}
