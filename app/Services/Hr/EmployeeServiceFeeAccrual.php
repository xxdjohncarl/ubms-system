<?php

namespace App\Services\Hr;

use App\Models\Employee;
use App\Models\EmployeeServiceFeeEarning;
use App\Models\ServiceJob;
use App\Models\User;

class EmployeeServiceFeeAccrual
{
    public function recordCompletedRepair(ServiceJob $job, User $user): void
    {
        if ($job->status !== 'completed' || $job->completed_at === null) {
            return;
        }

        $assignment = $job->assignments()
            ->whereNull('ended_at')
            ->with('employee.position')
            ->first();

        $employee = $assignment?->employee;
        if ($employee === null && $assignment?->technician_id !== null) {
            $employee = Employee::query()
                ->with('position')
                ->where('user_id', $assignment->technician_id)
                ->first();
        }

        if ($employee === null
            || $employee->status !== 'active'
            || $employee->position?->code !== 'TECHNICIAN'
            || $employee->service_fee_per_completed_repair === null) {
            return;
        }

        EmployeeServiceFeeEarning::query()->firstOrCreate(
            ['service_job_id' => $job->id],
            [
                'employee_id' => $employee->id,
                'amount' => $employee->service_fee_per_completed_repair,
                'completed_at' => $job->completed_at,
                'recorded_by' => $user->id,
            ],
        );
    }
}
