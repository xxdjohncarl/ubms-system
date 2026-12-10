<?php

namespace App\Services\Hr;

use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class LeaveBalanceService
{
    /**
     * @param  array<int|string, int|float|string>  $requestedDaysByYear
     */
    public function assertAvailable(
        Employee $employee,
        LeaveType $leaveType,
        array $requestedDaysByYear,
        ?int $excludeRequestId = null,
    ): void {
        if ($requestedDaysByYear === []) {
            throw ValidationException::withMessages([
                'leave_type_id' => 'The request has no saved day breakdown and cannot be processed safely.',
            ]);
        }

        $years = array_map('intval', array_keys($requestedDaysByYear));
        $balances = LeaveBalance::query()
            ->where('employee_id', $employee->id)
            ->where('leave_type_id', $leaveType->id)
            ->whereIn('year', $years)
            ->lockForUpdate()
            ->get()
            ->keyBy('year');
        $reservedDays = $this->reservedDaysByYear($employee, $leaveType, $excludeRequestId);

        foreach ($requestedDaysByYear as $year => $days) {
            $year = (int) $year;
            $balance = $balances->get($year);

            if ($balance === null) {
                throw ValidationException::withMessages([
                    'leave_type_id' => "HR must configure a {$leaveType->name} balance for {$year} before this request can be submitted or approved.",
                ]);
            }

            $availableHundredths = $this->toHundredths($balance->allocated_days)
                - $this->toHundredths($balance->used_days)
                - $this->toHundredths($reservedDays[$year] ?? 0);

            if ($availableHundredths < ((int) $days * 100)) {
                throw ValidationException::withMessages([
                    'leave_type_id' => "The available {$leaveType->name} balance for {$year} is insufficient for this request.",
                ]);
            }
        }
    }

    /**
     * @param  array<int|string, int|float|string>  $requestedDaysByYear
     */
    public function consume(
        Employee $employee,
        LeaveType $leaveType,
        array $requestedDaysByYear,
        int $excludeRequestId,
    ): void {
        $this->assertAvailable($employee, $leaveType, $requestedDaysByYear, $excludeRequestId);

        foreach ($requestedDaysByYear as $year => $days) {
            $balance = LeaveBalance::query()
                ->where('employee_id', $employee->id)
                ->where('leave_type_id', $leaveType->id)
                ->where('year', $year)
                ->lockForUpdate()
                ->firstOrFail();
            $balance->used_days = number_format(
                ($this->toHundredths($balance->used_days) + ((int) $days * 100)) / 100,
                2,
                '.',
                '',
            );
            $balance->save();
        }
    }

    public function assertAllocation(
        Employee $employee,
        LeaveType $leaveType,
        int $year,
        float|string $allocatedDays,
    ): void {
        $balance = LeaveBalance::query()
            ->where('employee_id', $employee->id)
            ->where('leave_type_id', $leaveType->id)
            ->where('year', $year)
            ->lockForUpdate()
            ->first();
        $usedDays = $balance?->used_days ?? 0;
        $reservedDays = $this->reservedDaysByYear($employee, $leaveType, null)[$year] ?? 0;

        if ($this->toHundredths($allocatedDays) < $this->toHundredths($usedDays) + $this->toHundredths($reservedDays)) {
            throw ValidationException::withMessages([
                'allocated_days' => 'The allocation cannot be lower than used and pending leave days.',
            ]);
        }
    }

    /**
     * @return array<int, float>
     */
    private function reservedDaysByYear(Employee $employee, LeaveType $leaveType, ?int $excludeRequestId): array
    {
        $requests = LeaveRequest::query()
            ->where('employee_id', $employee->id)
            ->where('leave_type_id', $leaveType->id)
            ->whereIn('status', ['pending', 'pending_manager', 'pending_hr'])
            ->when($excludeRequestId !== null, fn (Builder $query) => $query->where('id', '!=', $excludeRequestId))
            ->get(['starts_on', 'ends_on', 'requested_days', 'requested_days_by_year']);

        $reservedDays = [];

        foreach ($requests as $pendingRequest) {
            $breakdown = $pendingRequest->requested_days_by_year;

            if ($breakdown === null && $pendingRequest->starts_on->year === $pendingRequest->ends_on->year) {
                $breakdown = [$pendingRequest->starts_on->year => (float) $pendingRequest->requested_days];
            }

            foreach ($breakdown ?? [] as $year => $days) {
                $reservedDays[(int) $year] = ($reservedDays[(int) $year] ?? 0) + (float) $days;
            }
        }

        return $reservedDays;
    }

    private function toHundredths(float|string $days): int
    {
        return (int) round((float) $days * 100);
    }
}
