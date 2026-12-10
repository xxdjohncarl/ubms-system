<?php

namespace App\Models;

use Database\Factories\LeaveHolidayFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['holiday_date', 'name'])]
class LeaveHoliday extends Model
{
    /** @use HasFactory<LeaveHolidayFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'holiday_date' => 'date',
        ];
    }
}
