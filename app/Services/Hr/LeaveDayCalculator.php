<?php

namespace App\Services\Hr;

use App\Models\Employee;
use App\Models\LeaveHoliday;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

class LeaveDayCalculator
{
    /**
     * @return array{total: int, by_year: array<int, int>}
     */
    public function countScheduledWorkdays(Employee $employee, Carbon $startsOn, Carbon $endsOn): array
    {
        $startDate = $startsOn->copy()->startOfDay();
        $endDate = $endsOn->copy()->startOfDay();

        $schedules = WorkSchedule::query()
            ->where('employee_id', $employee->id)
            ->where(function (Builder $query) use ($endDate): void {
                $query->whereNull('effective_from')
                    ->orWhereDate('effective_from', '<=', $endDate->toDateString());
            })
            ->where(function (Builder $query) use ($startDate): void {
                $query->whereNull('effective_until')
                    ->orWhereDate('effective_until', '>=', $startDate->toDateString());
            })
            ->get()
            ->sortByDesc(fn (WorkSchedule $schedule): string => $schedule->effective_from?->toDateString() ?? '0000-00-00')
            ->groupBy('weekday');

        $holidays = LeaveHoliday::query()
            ->whereDate('holiday_date', '>=', $startDate->toDateString())
            ->whereDate('holiday_date', '<=', $endDate->toDateString())
            ->pluck('holiday_date')
            ->map(fn (string $holiday): string => substr($holiday, 0, 10))
            ->flip();

        $daysByYear = [];

        for ($date = $startDate->copy(); $date->lessThanOrEqualTo($endDate); $date->addDay()) {
            if ($holidays->has($date->toDateString())) {
                continue;
            }

            $schedule = $schedules->get($date->isoWeekday())?->first(
                fn (WorkSchedule $candidate): bool => ($candidate->effective_from === null || $candidate->effective_from->lessThanOrEqualTo($date))
                    && ($candidate->effective_until === null || $candidate->effective_until->greaterThanOrEqualTo($date)),
            );

            if ($schedule) {
                $daysByYear[$date->year] = ($daysByYear[$date->year] ?? 0) + 1;
            }
        }

        ksort($daysByYear);

        return [
            'total' => array_sum($daysByYear),
            'by_year' => $daysByYear,
        ];
    }
}
