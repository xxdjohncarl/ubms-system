<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['customer_number', 'name', 'email', 'phone', 'address', 'notes'])]
class Customer extends Model
{
    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    public function serviceJobs(): HasMany
    {
        return $this->hasMany(ServiceJob::class);
    }
}
