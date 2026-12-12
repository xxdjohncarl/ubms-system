<?php

namespace App\Models;

use Database\Factories\LeaveHolidayFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['holiday_date', 'name', 'holiday_type'])]
class LeaveHoliday extends Model
{
    /**
     * @return array<string, string>
     */
    public static function types(): array
    {
        return [
            'regular' => 'Regular holiday',
            'special_non_working' => 'Special non-working holiday',
            'special_working' => 'Special working holiday',
        ];
    }

    /** @use HasFactory<LeaveHolidayFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'holiday_date' => 'date',
        ];
    }
}
