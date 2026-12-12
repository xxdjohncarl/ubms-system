<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveHoliday;
use App\Models\LeaveType;
use App\Services\Hr\LeaveBalanceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class LeaveConfigurationController extends Controller
{
    public function storeType(Request $request): RedirectResponse
    {
        if (is_string($request->input('code'))) {
            $request->merge(['code' => Str::upper($request->input('code'))]);
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'alpha_dash:ascii', 'max:40', 'unique:leave_types,code'],
            'name' => ['required', 'string', 'max:255', 'unique:leave_types,name'],
            'days_per_year' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'is_paid' => ['required', 'boolean'],
        ]);
        $validated['code'] = Str::upper($validated['code']);
        $validated['is_paid'] = (bool) $validated['is_paid'];
        $validated['is_active'] = true;

        DB::transaction(function () use ($request, $validated): void {
            $leaveType = LeaveType::query()->create($validated);
            $this->logActivity($request, $leaveType, 'hr.leave_type_created', [
                'code' => $leaveType->code,
                'is_paid' => $leaveType->is_paid,
            ]);
        });

        return redirect()->route('leave.index')->with('status', 'Leave type created. Configure employee balances before staff submit requests.');
    }

    public function updateType(Request $request, LeaveType $leaveType): RedirectResponse
    {
        if (is_string($request->input('code'))) {
            $request->merge(['code' => Str::upper($request->input('code'))]);
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'alpha_dash:ascii', 'max:40', Rule::unique('leave_types', 'code')->ignore($leaveType->id)],
            'name' => ['required', 'string', 'max:255', Rule::unique('leave_types', 'name')->ignore($leaveType->id)],
            'days_per_year' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'is_paid' => ['required', 'boolean'],
            'is_active' => ['required', 'boolean'],
        ]);

        DB::transaction(function () use ($request, $leaveType, $validated): void {
            $lockedType = LeaveType::query()->lockForUpdate()->findOrFail($leaveType->id);
            $lockedType->update([
                ...$validated,
                'code' => Str::upper($validated['code']),
                'is_paid' => (bool) $validated['is_paid'],
                'is_active' => (bool) $validated['is_active'],
            ]);
            $this->logActivity($request, $lockedType, 'hr.leave_type_updated', [
                'code' => $lockedType->code,
                'is_paid' => $lockedType->is_paid,
                'is_active' => $lockedType->is_active,
            ]);
        });

        return redirect()->route('leave.index')->with('status', 'Leave type updated.');
    }

    public function storeBalance(Request $request, LeaveBalanceService $balanceService): RedirectResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'leave_type_id' => ['required', 'integer', 'exists:leave_types,id'],
            'year' => ['required', 'integer', 'between:2000,9999'],
            'allocated_days' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
        ]);

        DB::transaction(function () use ($request, $validated, $balanceService): void {
            $employee = Employee::query()->lockForUpdate()->findOrFail($validated['employee_id']);
            $leaveType = LeaveType::query()
                ->whereKey($validated['leave_type_id'])
                ->where('is_active', true)
                ->lockForUpdate()
                ->firstOrFail();
            $balanceService->assertAllocation(
                $employee,
                $leaveType,
                (int) $validated['year'],
                (string) $validated['allocated_days'],
            );

            $balance = LeaveBalance::query()
                ->where('employee_id', $employee->id)
                ->where('leave_type_id', $leaveType->id)
                ->where('year', $validated['year'])
                ->lockForUpdate()
                ->first();

            if ($balance === null) {
                $balance = LeaveBalance::query()->create([
                    'employee_id' => $employee->id,
                    'leave_type_id' => $leaveType->id,
                    'year' => $validated['year'],
                    'allocated_days' => $validated['allocated_days'],
                    'used_days' => '0.00',
                ]);
            } else {
                $balance->update(['allocated_days' => $validated['allocated_days']]);
            }

            $this->logActivity($request, $balance, 'hr.leave_balance_configured', [
                'employee_id' => $employee->id,
                'leave_type_id' => $leaveType->id,
                'year' => (int) $validated['year'],
                'allocated_days' => $validated['allocated_days'],
            ]);
        });

        return redirect()->route('leave.index')->with('status', 'Employee leave balance saved.');
    }

    public function storeHoliday(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'holiday_date' => ['required', 'date', 'unique:leave_holidays,holiday_date'],
            'name' => ['required', 'string', 'max:160'],
            'holiday_type' => ['required', Rule::in(array_keys(LeaveHoliday::types()))],
        ]);

        DB::transaction(function () use ($request, $validated): void {
            $holiday = LeaveHoliday::query()->create($validated);
            $this->logActivity($request, $holiday, 'hr.leave_holiday_created', [
                'holiday_date' => $holiday->holiday_date->toDateString(),
                'name' => $holiday->name,
                'holiday_type' => $holiday->holiday_type,
            ]);
        });

        return redirect()->route('leave.index')->with('status', 'Company holiday added to the leave calendar.');
    }

    public function updateHoliday(Request $request, LeaveHoliday $leaveHoliday): RedirectResponse
    {
        $validated = $request->validate([
            'holiday_type' => ['required', Rule::in(array_keys(LeaveHoliday::types()))],
        ]);

        DB::transaction(function () use ($request, $leaveHoliday, $validated): void {
            $holiday = LeaveHoliday::query()->lockForUpdate()->findOrFail($leaveHoliday->id);
            $holiday->update($validated);
            $this->logActivity($request, $holiday, 'hr.leave_holiday_updated', [
                'holiday_date' => $holiday->holiday_date->toDateString(),
                'holiday_type' => $holiday->holiday_type,
            ]);
        });

        return redirect()->route('leave.index')->with('status', 'Company holiday classification updated.');
    }

    public function destroyHoliday(Request $request, LeaveHoliday $leaveHoliday): RedirectResponse
    {
        DB::transaction(function () use ($request, $leaveHoliday): void {
            $holiday = LeaveHoliday::query()->lockForUpdate()->findOrFail($leaveHoliday->id);
            $this->logActivity($request, $holiday, 'hr.leave_holiday_removed', [
                'holiday_date' => $holiday->holiday_date->toDateString(),
                'name' => $holiday->name,
            ]);
            $holiday->delete();
        });

        return redirect()->route('leave.index')->with('status', 'Company holiday removed from the calendar.');
    }

    /**
     * @param  array<string, bool|int|string>  $details
     */
    private function logActivity(
        Request $request,
        LeaveType|LeaveBalance|LeaveHoliday $subject,
        string $action,
        array $details = [],
    ): void {
        ActivityLog::query()->create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'subject_type' => $subject::class,
            'subject_id' => $subject->id,
            'details' => $details,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
