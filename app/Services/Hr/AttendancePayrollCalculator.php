<?php

namespace App\Services\Hr;

use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\Employee;
use App\Models\LeaveHoliday;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\PayrollPeriod;
use App\Models\SystemSetting;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

class AttendancePayrollCalculator
{
    public function __construct(private PayrollCalculationService $calculations) {}

    /**
     * @param  EloquentCollection<int, Employee>  $employees
     * @param  array<int, int>  $monthlySalaryCentsByEmployee
     * @return array<int, array{
     *     complete: bool,
     *     incomplete_records: list<string>,
     *     summary: array<string, mixed>,
     *     deductions: list<array{description: string, amount_cents: int, calculation_data: array<string, mixed>}>,
     *     overtime_pay_cents: int,
     *     attendance_deductions_cents: int
     * }>
     */
    public function calculateForEmployees(
        EloquentCollection $employees,
        PayrollPeriod $period,
        bool $lockForUpdate = false,
        array $monthlySalaryCentsByEmployee = [],
    ): array {
        if ($employees->isEmpty()) {
            return [];
        }

        $employeeIds = $employees->modelKeys();
        $startsOn = $period->starts_on->toDateString();
        $endsOn = $period->ends_on->toDateString();
        $gracePeriodMinutes = SystemSetting::attendanceGracePeriodMinutes();

        $scheduleQuery = WorkSchedule::query()
            ->whereIn('employee_id', $employeeIds)
            ->where(function (Builder $query) use ($endsOn): void {
                $query->whereNull('effective_from')->orWhereDate('effective_from', '<=', $endsOn);
            })
            ->where(function (Builder $query) use ($startsOn): void {
                $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $startsOn);
            })
            ->orderByDesc('effective_from')
            ->orderByDesc('id');
        $this->applyLock($scheduleQuery, $lockForUpdate);
        $schedules = $scheduleQuery->get()->groupBy('employee_id');

        $attendanceQuery = Attendance::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('attendance_date', '>=', $startsOn)
            ->whereDate('attendance_date', '<=', $endsOn)
            ->orderBy('attendance_date')
            ->orderBy('id');
        $this->applyLock($attendanceQuery, $lockForUpdate);
        $attendance = $attendanceQuery->get()->groupBy('employee_id');

        $correctionQuery = AttendanceCorrection::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('attendance_date', '>=', $startsOn)
            ->whereDate('attendance_date', '<=', $endsOn)
            ->where('status', 'approved')
            ->orderByDesc('id');
        $this->applyLock($correctionQuery, $lockForUpdate);
        $corrections = $correctionQuery->get()
            ->groupBy('employee_id')
            ->map(fn (Collection $employeeCorrections): Collection => $employeeCorrections
                ->groupBy(fn (AttendanceCorrection $correction): string => $correction->attendance_date->toDateString())
                ->map(fn (Collection $dateCorrections): AttendanceCorrection => $dateCorrections->first()));

        $overtimeQuery = OvertimeRequest::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('work_date', '>=', $startsOn)
            ->whereDate('work_date', '<=', $endsOn)
            ->where('status', 'approved')
            ->orderBy('work_date')
            ->orderBy('id');
        $this->applyLock($overtimeQuery, $lockForUpdate);
        $overtimeRequests = $overtimeQuery->get()
            ->groupBy('employee_id')
            ->map(fn (Collection $employeeRequests): Collection => $employeeRequests
                ->groupBy(fn (OvertimeRequest $overtimeRequest): string => $overtimeRequest->work_date->toDateString()));

        $leaveQuery = LeaveRequest::query()
            ->with('leaveType')
            ->whereIn('employee_id', $employeeIds)
            ->where('status', 'approved')
            ->whereDate('starts_on', '<=', $endsOn)
            ->whereDate('ends_on', '>=', $startsOn)
            ->orderBy('starts_on')
            ->orderBy('id');
        $this->applyLock($leaveQuery, $lockForUpdate);
        $leaveRequests = $leaveQuery->get()->groupBy('employee_id');

        $holidayQuery = LeaveHoliday::query()
            ->whereDate('holiday_date', '>=', $startsOn)
            ->whereDate('holiday_date', '<=', $endsOn)
            ->orderBy('holiday_date');
        $this->applyLock($holidayQuery, $lockForUpdate);
        $holidays = $holidayQuery->get()->keyBy(
            fn (LeaveHoliday $holiday): string => $holiday->holiday_date->toDateString(),
        );

        $results = [];
        foreach ($employees as $employee) {
            $results[$employee->id] = $this->calculateEmployee(
                $employee,
                $period,
                $schedules->get($employee->id, new EloquentCollection),
                $attendance->get($employee->id, new EloquentCollection),
                $corrections->get($employee->id, collect()),
                $overtimeRequests->get($employee->id, collect()),
                $leaveRequests->get($employee->id, new EloquentCollection),
                $holidays,
                $gracePeriodMinutes,
                $monthlySalaryCentsByEmployee[$employee->id] ?? $this->calculations->toCents($employee->basic_salary ?? 0),
            );
        }

        return $results;
    }

    /**
     * @param  Collection<int, WorkSchedule>  $schedules
     * @param  Collection<int, Attendance>  $attendance
     * @param  Collection<string, AttendanceCorrection>  $corrections
     * @param  Collection<string, Collection<int, OvertimeRequest>>  $overtimeRequests
     * @param  Collection<int, LeaveRequest>  $leaveRequests
     * @param  Collection<string, LeaveHoliday>  $holidays
     * @return array{
     *     complete: bool,
     *     incomplete_records: list<string>,
     *     summary: array<string, mixed>,
     *     deductions: list<array{description: string, amount_cents: int, calculation_data: array<string, mixed>}>,
     *     overtime_pay_cents: int,
     *     attendance_deductions_cents: int
     * }
     */
    private function calculateEmployee(
        Employee $employee,
        PayrollPeriod $period,
        Collection $schedules,
        Collection $attendance,
        Collection $corrections,
        Collection $overtimeRequests,
        Collection $leaveRequests,
        Collection $holidays,
        int $gracePeriodMinutes,
        int $monthlySalaryCents,
    ): array {
        $startsOn = $period->starts_on->toDateString();
        $endsOn = $period->ends_on->toDateString();
        $employmentStart = $employee->hired_at
            ? max($startsOn, $employee->hired_at->toDateString())
            : $startsOn;
        $employmentEnd = $employee->terminated_at
            ? min($endsOn, $employee->terminated_at->toDateString())
            : $endsOn;
        $employeeIsEmployed = $employmentStart <= $employmentEnd;
        $dailyRateCents = intdiv(($monthlySalaryCents * 12) + 182, 365);

        $scheduleByWeekday = $schedules->groupBy('weekday');
        $attendanceByDate = $attendance->keyBy(
            fn (Attendance $record): string => $record->attendance_date->toDateString(),
        );
        $sourceSnapshot = [
            'employee_id' => $employee->id,
            'monthly_salary_cents' => $monthlySalaryCents,
            'employment_start' => $employee->hired_at?->toDateString(),
            'employment_end' => $employee->terminated_at?->toDateString(),
            'period_start' => $startsOn,
            'period_end' => $endsOn,
            'grace_period_minutes' => $gracePeriodMinutes,
            'schedules' => $schedules->map(fn (WorkSchedule $schedule): array => Arr::only($schedule->getRawOriginal(), [
                'id', 'weekday', 'starts_at', 'ends_at', 'break_minutes', 'effective_from', 'effective_until',
            ]))->values()->all(),
            'attendance' => $attendance->map(fn (Attendance $record): array => Arr::only($record->getRawOriginal(), [
                'id', 'attendance_date', 'time_in', 'time_out', 'break_minutes', 'status',
            ]))->values()->all(),
            'corrections' => $corrections->map(function (AttendanceCorrection $correction): array {
                $requestedValues = $correction->requested_values;

                return [
                    'id' => $correction->id,
                    'attendance_date' => $correction->attendance_date->toDateString(),
                    'status' => $correction->status,
                    'requested_values' => is_array($requestedValues)
                        ? Arr::only($requestedValues, ['status', 'time_in', 'time_out', 'break_minutes'])
                        : [],
                ];
            })->values()->all(),
            'overtime_requests' => $overtimeRequests->flatten(1)
                ->map(fn (OvertimeRequest $request): array => [
                    'id' => $request->id,
                    'work_date' => $request->work_date->toDateString(),
                    'minutes' => $request->minutes,
                    'status' => $request->status,
                ])
                ->values()
                ->all(),
            'leave_requests' => $leaveRequests->map(fn (LeaveRequest $request): array => [
                'id' => $request->id,
                'starts_on' => $request->starts_on->toDateString(),
                'ends_on' => $request->ends_on->toDateString(),
                'status' => $request->status,
                'is_paid' => (bool) $request->leaveType?->is_paid,
            ])->values()->all(),
            'holidays' => $holidays->map(fn (LeaveHoliday $holiday): array => [
                'holiday_date' => $holiday->holiday_date->toDateString(),
                'holiday_type' => $holiday->holiday_type,
            ])->values()->all(),
        ];
        $snapshotHash = hash('sha256', json_encode($sourceSnapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        $incompleteRecords = [];
        $scheduledWorkdays = 0;
        $workedDays = 0;
        $paidLeaveDays = 0;
        $unpaidAbsenceDays = 0;
        $hoursWorkedMinutes = 0;
        $lateMinutes = 0;
        $undertimeMinutes = 0;
        $overtimeMinutes = 0;
        $lateDeductionCents = 0;
        $undertimeDeductionCents = 0;
        $absenceDeductionCents = 0;
        $overtimePayCents = 0;
        $overtimeLines = [];

        if ($employeeIsEmployed && $schedules->isEmpty()) {
            $incompleteRecords[] = 'No effective work schedule is configured for this employee during the payroll period.';
        }

        if ($employeeIsEmployed) {
            for ($date = Carbon::parse($employmentStart); $date->lessThanOrEqualTo(Carbon::parse($employmentEnd)); $date->addDay()) {
                $dateString = $date->toDateString();
                $schedule = $scheduleByWeekday->get($date->isoWeekday(), collect())
                    ->first(fn (WorkSchedule $candidate): bool => ($candidate->effective_from === null || $candidate->effective_from->toDateString() <= $dateString)
                        && ($candidate->effective_until === null || $candidate->effective_until->toDateString() >= $dateString));
                $holiday = $holidays->get($dateString);
                $leaveRequest = $leaveRequests->first(
                    fn (LeaveRequest $candidate): bool => $candidate->starts_on->toDateString() <= $dateString
                        && $candidate->ends_on->toDateString() >= $dateString,
                );
                $dateOvertimeRequests = $overtimeRequests->get($dateString, collect());
                $approvedOvertimeMinutes = (int) $dateOvertimeRequests->sum('minutes');

                if ($schedule !== null && $holiday === null) {
                    $scheduledWorkdays++;
                }

                $paidLeave = $leaveRequest !== null && (bool) $leaveRequest->leaveType?->is_paid;
                $record = $attendanceByDate->get($dateString);
                $correction = $corrections->get($dateString);
                $attendanceValues = $this->effectiveAttendanceValues($record, $correction);
                $status = $attendanceValues['status'];
                $hasAttendanceValues = $record !== null || $correction !== null;

                if ($approvedOvertimeMinutes > 0 && $leaveRequest !== null && ! in_array($status, ['present', 'late'], true)) {
                    $incompleteRecords[] = 'Approved overtime on '.$date->format('M j, Y').' conflicts with an approved leave request.';
                }

                if (! $hasAttendanceValues && $approvedOvertimeMinutes === 0
                    && ($schedule === null || $holiday !== null)) {
                    continue;
                }

                if ($paidLeave && ! in_array($status, ['present', 'late'], true)) {
                    if ($schedule !== null && $holiday === null) {
                        $paidLeaveDays++;
                    }

                    continue;
                }

                if ($leaveRequest !== null && ! $paidLeave && ! in_array($status, ['present', 'late'], true)) {
                    if ($schedule !== null && $holiday === null) {
                        $unpaidAbsenceDays++;
                        $absenceDeductionCents += $dailyRateCents;
                    }

                    continue;
                }

                if (! $hasAttendanceValues) {
                    if ($schedule !== null && $holiday === null) {
                        $incompleteRecords[] = 'Missing attendance record for '.$date->format('M j, Y').'.';
                    } elseif ($approvedOvertimeMinutes > 0) {
                        $incompleteRecords[] = 'Approved overtime on '.$date->format('M j, Y').' has no matching attendance record.';
                    }

                    continue;
                }

                if (! in_array($status, ['present', 'late', 'absent', 'on_leave'], true)) {
                    $incompleteRecords[] = 'Attendance on '.$date->format('M j, Y').' has an invalid status.';

                    continue;
                }

                if (in_array($status, ['absent', 'on_leave'], true)) {
                    if ($approvedOvertimeMinutes > 0) {
                        $incompleteRecords[] = 'Approved overtime on '.$date->format('M j, Y').' conflicts with an absent or leave attendance status.';
                    }
                    if ($schedule !== null && $holiday === null) {
                        if ($paidLeave) {
                            $paidLeaveDays++;
                        } else {
                            $unpaidAbsenceDays++;
                            $absenceDeductionCents += $dailyRateCents;
                        }
                    }

                    continue;
                }

                $timeIn = $this->parseAttendanceTime($dateString, $attendanceValues['time_in']);
                $timeOut = $this->parseAttendanceTime($dateString, $attendanceValues['time_out']);
                $breakMinutes = $this->nonNegativeInteger($attendanceValues['break_minutes']);
                if ($timeIn === null || $timeOut === null || $breakMinutes === null) {
                    $incompleteRecords[] = 'Attendance on '.$date->format('M j, Y').' is missing a valid time-in, time-out, or break duration.';

                    continue;
                }
                if ($timeOut->lessThanOrEqualTo($timeIn)) {
                    $timeOut->addDay();
                }

                $elapsedMinutes = $this->ceilMinutes($timeOut->getTimestamp() - $timeIn->getTimestamp());
                if ($elapsedMinutes <= 0 || $breakMinutes > $elapsedMinutes) {
                    $incompleteRecords[] = 'Attendance on '.$date->format('M j, Y').' has an invalid time or break duration.';

                    continue;
                }
                $workedMinutes = max(0, $elapsedMinutes - $breakMinutes);
                $hoursWorkedMinutes += $workedMinutes;
                $workedDays++;

                $shift = $schedule === null ? null : $this->scheduledShift($dateString, $schedule);
                if ($schedule !== null && $shift === null) {
                    $incompleteRecords[] = 'The work schedule on '.$date->format('M j, Y').' has an invalid duration.';

                    continue;
                }

                if ($shift !== null) {
                    $dailyWorkMinutes = $shift['work_minutes'];
                    $lateForDate = $this->minutesAfter($shift['starts_at'], $timeIn);
                    $lateForDate = max(0, $lateForDate - $gracePeriodMinutes);
                    $undertimeForDate = $this->minutesBefore($timeOut, $shift['ends_at']);
                    $lateMinutes += $lateForDate;
                    $undertimeMinutes += $undertimeForDate;
                    $lateDeductionCents += $this->proratedAmount($dailyRateCents, $lateForDate, $dailyWorkMinutes);
                    $undertimeDeductionCents += $this->proratedAmount($dailyRateCents, $undertimeForDate, $dailyWorkMinutes);
                    $availableOvertimeMinutes = max(
                        0,
                        $this->minutesAfter($shift['ends_at'], $timeOut)
                            - max(0, $breakMinutes - $shift['break_minutes']),
                    );
                } else {
                    $dailyWorkMinutes = 480;
                    $availableOvertimeMinutes = max(0, $workedMinutes - $dailyWorkMinutes);
                }

                if ($approvedOvertimeMinutes === 0) {
                    continue;
                }

                if ($holiday !== null && ! in_array($holiday->holiday_type, array_keys(LeaveHoliday::types()), true)) {
                    $incompleteRecords[] = 'Classify '.$holiday->name.' before calculating approved overtime on '.$date->format('M j, Y').'.';

                    continue;
                }

                if ($approvedOvertimeMinutes > $availableOvertimeMinutes) {
                    $incompleteRecords[] = 'Approved overtime on '.$date->format('M j, Y').' exceeds the overtime supported by the attendance punches.';

                    continue;
                }

                $multiplier = $this->overtimeMultiplier($holiday?->holiday_type, $schedule === null);
                $amountCents = $this->overtimeAmount(
                    $dailyRateCents,
                    $approvedOvertimeMinutes,
                    $dailyWorkMinutes,
                    $multiplier,
                );
                $overtimeMinutes += $approvedOvertimeMinutes;
                $overtimePayCents += $amountCents;
                $overtimeLines[] = [
                    'date' => $dateString,
                    'minutes' => $approvedOvertimeMinutes,
                    'multiplier_percent' => $multiplier,
                    'amount' => $this->calculations->fromCents($amountCents),
                ];
            }
        }

        $incompleteRecords = array_values(array_unique($incompleteRecords));
        $attendanceDeductionsCents = $lateDeductionCents + $undertimeDeductionCents + $absenceDeductionCents;
        $deductions = [];
        foreach ([
            ['description' => 'Lateness deduction', 'amount_cents' => $lateDeductionCents, 'minutes' => $lateMinutes],
            ['description' => 'Undertime deduction', 'amount_cents' => $undertimeDeductionCents, 'minutes' => $undertimeMinutes],
            ['description' => 'Unpaid absence deduction', 'amount_cents' => $absenceDeductionCents, 'days' => $unpaidAbsenceDays],
        ] as $deduction) {
            if ($deduction['amount_cents'] > 0) {
                $amountCents = $deduction['amount_cents'];
                unset($deduction['amount_cents']);
                $deductions[] = [
                    'description' => $deduction['description'],
                    'amount_cents' => $amountCents,
                    'calculation_data' => $deduction,
                ];
            }
        }

        return [
            'complete' => $incompleteRecords === [],
            'incomplete_records' => $incompleteRecords,
            'summary' => [
                'complete' => $incompleteRecords === [],
                'incomplete_records' => $incompleteRecords,
                'scheduled_workdays' => $scheduledWorkdays,
                'worked_days' => $workedDays,
                'paid_leave_days' => $paidLeaveDays,
                'unpaid_absence_days' => $unpaidAbsenceDays,
                'hours_worked' => number_format($hoursWorkedMinutes / 60, 2, '.', ''),
                'late_minutes' => $lateMinutes,
                'undertime_minutes' => $undertimeMinutes,
                'overtime_minutes' => $overtimeMinutes,
                'attendance_deductions' => $this->calculations->fromCents($attendanceDeductionsCents),
                'overtime_pay' => $this->calculations->fromCents($overtimePayCents),
                'grace_period_minutes' => $gracePeriodMinutes,
                'daily_rate' => $this->calculations->fromCents($dailyRateCents),
                'lateness_deduction_cents' => $lateDeductionCents,
                'undertime_deduction_cents' => $undertimeDeductionCents,
                'absence_deduction_cents' => $absenceDeductionCents,
                'overtime_lines' => $overtimeLines,
                'snapshot_hash' => $snapshotHash,
            ],
            'deductions' => $deductions,
            'overtime_pay_cents' => $overtimePayCents,
            'attendance_deductions_cents' => $attendanceDeductionsCents,
        ];
    }

    /**
     * @return array{status: mixed, time_in: mixed, time_out: mixed, break_minutes: mixed}
     */
    private function effectiveAttendanceValues(
        ?Attendance $attendance,
        ?AttendanceCorrection $correction,
    ): array {
        $values = [
            'status' => $attendance?->status,
            'time_in' => $attendance?->time_in,
            'time_out' => $attendance?->time_out,
            'break_minutes' => $attendance?->break_minutes,
        ];
        $requestedValues = $correction?->requested_values;

        if (! is_array($requestedValues)) {
            return $values;
        }

        foreach (array_keys($values) as $key) {
            if (array_key_exists($key, $requestedValues)) {
                $values[$key] = $requestedValues[$key];
            }
        }

        return $values;
    }

    /**
     * @return array{starts_at: Carbon, ends_at: Carbon, break_minutes: int, work_minutes: int}|null
     */
    private function scheduledShift(string $date, WorkSchedule $schedule): ?array
    {
        $startsAt = Carbon::parse($date.' '.$schedule->starts_at);
        $endsAt = Carbon::parse($date.' '.$schedule->ends_at);
        if ($endsAt->lessThanOrEqualTo($startsAt)) {
            $endsAt->addDay();
        }

        $elapsedMinutes = $this->ceilMinutes($endsAt->getTimestamp() - $startsAt->getTimestamp());
        $breakMinutes = (int) $schedule->break_minutes;
        $workMinutes = $elapsedMinutes - $breakMinutes;

        if ($workMinutes <= 0 || $breakMinutes < 0) {
            return null;
        }

        return [
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'break_minutes' => $breakMinutes,
            'work_minutes' => $workMinutes,
        ];
    }

    private function parseAttendanceTime(string $date, mixed $time): ?Carbon
    {
        if ($time instanceof DateTimeInterface) {
            return Carbon::instance($time);
        }

        if (! is_string($time) || trim($time) === '') {
            return null;
        }

        $time = trim($time);
        if (preg_match('/^\d{2}:\d{2}(?::\d{2})?$/', $time) === 1) {
            return Carbon::parse($date.' '.$time);
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(?::\d{2})?$/', $time) === 1) {
            return Carbon::parse($time);
        }

        return null;
    }

    private function nonNegativeInteger(mixed $value): ?int
    {
        $integer = filter_var($value, FILTER_VALIDATE_INT);

        return $integer !== false && $integer >= 0 ? $integer : null;
    }

    private function minutesAfter(Carbon $start, Carbon $end): int
    {
        return $this->ceilMinutes($end->getTimestamp() - $start->getTimestamp());
    }

    private function minutesBefore(Carbon $end, Carbon $start): int
    {
        return $this->ceilMinutes($start->getTimestamp() - $end->getTimestamp());
    }

    private function ceilMinutes(int $seconds): int
    {
        return $seconds > 0 ? intdiv($seconds + 59, 60) : 0;
    }

    private function proratedAmount(int $dailyRateCents, int $minutes, int $scheduledMinutes): int
    {
        if ($minutes <= 0 || $scheduledMinutes <= 0) {
            return 0;
        }

        return intdiv(($dailyRateCents * $minutes) + intdiv($scheduledMinutes, 2), $scheduledMinutes);
    }

    private function overtimeAmount(
        int $dailyRateCents,
        int $minutes,
        int $scheduledMinutes,
        int $multiplierPercent,
    ): int {
        $denominator = $scheduledMinutes * 100;
        if ($minutes <= 0 || $denominator <= 0) {
            return 0;
        }

        $numerator = $dailyRateCents * $minutes * $multiplierPercent;

        return intdiv($numerator + intdiv($denominator, 2), $denominator);
    }

    private function overtimeMultiplier(?string $holidayType, bool $restDay): int
    {
        if ($restDay) {
            return match ($holidayType) {
                'regular' => 338,
                'special_non_working' => 195,
                'special_working' => 169,
                default => 169,
            };
        }

        return match ($holidayType) {
            'regular' => 260,
            'special_non_working' => 169,
            default => 125,
        };
    }

    private function applyLock(Builder $query, bool $lockForUpdate): void
    {
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }
    }
}
