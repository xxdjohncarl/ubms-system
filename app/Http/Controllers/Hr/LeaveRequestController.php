<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveHoliday;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use App\Services\Hr\LeaveBalanceService;
use App\Services\Hr\LeaveDayCalculator;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LeaveRequestController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $employee = Employee::query()->where('user_id', $user->id)->first();
        $canManage = $user->hasPermission('leave.manage');
        $canReviewManager = Employee::query()->where('manager_user_id', $user->id)->exists();
        $canRequest = $employee !== null && $user->hasPermission('leave.request');

        abort_unless($canManage || $canReviewManager || $canRequest, 403);

        $requests = LeaveRequest::query()
            ->with(['employee.managerUser', 'leaveType', 'managerReviewer', 'hrReviewer'])
            ->when(! $canManage && $canReviewManager, function (Builder $query) use ($user): void {
                $query->whereHas('employee', fn (Builder $employeeQuery) => $employeeQuery->where('manager_user_id', $user->id));
            })
            ->when(! $canManage && ! $canReviewManager && $employee !== null, function (Builder $query) use ($employee): void {
                $query->where('employee_id', $employee->id);
            })
            ->latest('created_at')
            ->latest('id')
            ->paginate(20);

        $balances = LeaveBalance::query()
            ->with(['employee', 'leaveType'])
            ->where('year', now()->year)
            ->when(! $canManage && $employee !== null, fn (Builder $query) => $query->where('employee_id', $employee->id))
            ->when(! $canManage && $employee === null, fn (Builder $query) => $query->whereRaw('1 = 0'))
            ->orderBy('employee_id')
            ->orderBy('leave_type_id')
            ->get();

        return view('leave.index', [
            'employee' => $employee,
            'requests' => $requests,
            'balances' => $balances,
            'leaveTypes' => LeaveType::query()->where('is_active', true)->orderBy('name')->get(),
            'allLeaveTypes' => $canManage ? LeaveType::query()->orderBy('name')->get() : collect(),
            'employees' => $canManage
                ? Employee::query()->where('status', '!=', 'terminated')->orderBy('last_name')->orderBy('first_name')->get()
                : collect(),
            'holidays' => $canManage
                ? LeaveHoliday::query()->orderBy('holiday_date')->get()
                : collect(),
            'holidayTypes' => LeaveHoliday::types(),
            'canRequest' => $canRequest,
            'canReviewManager' => $canReviewManager,
            'canManage' => $canManage,
        ]);
    }

    public function store(
        Request $request,
        LeaveDayCalculator $calculator,
        LeaveBalanceService $balanceService,
    ): RedirectResponse {
        abort_unless($request->user()->hasPermission('leave.request'), 403);

        $validated = $request->validate([
            'leave_type_id' => ['required', 'integer', 'exists:leave_types,id'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);
        $startsOn = Carbon::parse($validated['starts_on']);
        $endsOn = Carbon::parse($validated['ends_on']);

        if ($startsOn->diffInDays($endsOn) > 365) {
            throw ValidationException::withMessages([
                'ends_on' => 'A single leave request cannot exceed 366 calendar days.',
            ]);
        }

        $employee = Employee::query()
            ->where('user_id', $request->user()->id)
            ->where('status', '!=', 'terminated')
            ->first();

        abort_if($employee === null, 403, 'Your user account is not linked to an active employee profile.');

        $leaveType = LeaveType::query()
            ->whereKey($validated['leave_type_id'])
            ->where('is_active', true)
            ->first();

        if ($leaveType === null) {
            throw ValidationException::withMessages([
                'leave_type_id' => 'Choose an active leave type.',
            ]);
        }

        $manager = $employee->managerUser;

        if ($manager === null || ! $manager->is_active || $manager->is($request->user())) {
            throw ValidationException::withMessages([
                'leave_type_id' => 'Ask HR to assign an active leave approver to your employee profile before submitting a request.',
            ]);
        }

        DB::transaction(function () use (
            $request,
            $employee,
            $leaveType,
            $validated,
            $calculator,
            $balanceService,
            $startsOn,
            $endsOn,
        ): void {
            $lockedEmployee = Employee::query()->lockForUpdate()->findOrFail($employee->id);

            if ($lockedEmployee->status === 'terminated') {
                abort(403, 'Only active employees may submit leave requests.');
            }

            $manager = User::query()->whereKey($lockedEmployee->manager_user_id)->lockForUpdate()->first();

            if ($manager === null || ! $manager->is_active || $manager->is($request->user())) {
                throw ValidationException::withMessages([
                    'leave_type_id' => 'Ask HR to assign an active leave approver to your employee profile before submitting a request.',
                ]);
            }

            $lockedLeaveType = LeaveType::query()->whereKey($leaveType->id)->lockForUpdate()->firstOrFail();

            if (! $lockedLeaveType->is_active) {
                throw ValidationException::withMessages([
                    'leave_type_id' => 'Choose an active leave type.',
                ]);
            }

            $dayCount = $calculator->countScheduledWorkdays(
                $lockedEmployee,
                $startsOn,
                $endsOn,
            );

            if ($dayCount['total'] < 1) {
                throw ValidationException::withMessages([
                    'starts_on' => 'The selected dates contain no scheduled workdays after configured holidays are excluded.',
                ]);
            }

            $hasOverlap = LeaveRequest::query()
                ->where('employee_id', $lockedEmployee->id)
                ->whereIn('status', ['pending', 'pending_manager', 'pending_hr', 'approved'])
                ->whereDate('starts_on', '<=', $validated['ends_on'])
                ->whereDate('ends_on', '>=', $validated['starts_on'])
                ->exists();

            if ($hasOverlap) {
                throw ValidationException::withMessages([
                    'starts_on' => 'These dates overlap an existing pending or approved leave request.',
                ]);
            }

            $balanceService->assertAvailable($lockedEmployee, $lockedLeaveType, $dayCount['by_year']);

            $leaveRequest = LeaveRequest::query()->create([
                'employee_id' => $lockedEmployee->id,
                'leave_type_id' => $lockedLeaveType->id,
                'starts_on' => $validated['starts_on'],
                'ends_on' => $validated['ends_on'],
                'requested_days' => number_format($dayCount['total'], 2, '.', ''),
                'requested_days_by_year' => $dayCount['by_year'],
                'reason' => $validated['reason'],
                'status' => 'pending_manager',
            ]);

            $this->logActivity($request, $leaveRequest, 'hr.leave_requested', [
                'employee_id' => $lockedEmployee->id,
                'leave_type_id' => $lockedLeaveType->id,
                'requested_days' => $dayCount['total'],
            ]);
        });

        return redirect()->route('leave.index')->with('status', 'Leave request submitted to your manager.');
    }

    public function managerReview(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'review_notes' => ['nullable', 'required_if:decision,reject', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($request, $leaveRequest, $validated): void {
            $lockedRequest = LeaveRequest::query()->lockForUpdate()->findOrFail($leaveRequest->id);
            $employee = Employee::query()->lockForUpdate()->findOrFail($lockedRequest->employee_id);

            abort_unless($employee->manager_user_id === $request->user()->id, 403);

            if (! in_array($lockedRequest->status, ['pending', 'pending_manager'], true)) {
                throw ValidationException::withMessages([
                    'decision' => 'This request is no longer waiting for manager review.',
                ]);
            }

            $approved = $validated['decision'] === 'approve';
            $lockedRequest->update([
                'status' => $approved ? 'pending_hr' : 'rejected',
                'manager_reviewed_by' => $request->user()->id,
                'manager_reviewed_at' => now(),
                'manager_review_notes' => $validated['review_notes'] ?? null,
            ]);

            $this->logActivity($request, $lockedRequest, $approved ? 'hr.leave_manager_approved' : 'hr.leave_manager_rejected', [
                'employee_id' => $employee->id,
            ]);
        });

        return redirect()->route('leave.index')->with('status', 'Manager review saved.');
    }

    public function hrReview(
        Request $request,
        LeaveRequest $leaveRequest,
        LeaveBalanceService $balanceService,
    ): RedirectResponse {
        abort_unless($request->user()->hasPermission('leave.manage'), 403);

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'review_notes' => ['nullable', 'required_if:decision,reject', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($request, $leaveRequest, $validated, $balanceService): void {
            $lockedRequest = LeaveRequest::query()->lockForUpdate()->findOrFail($leaveRequest->id);
            $employee = Employee::query()->lockForUpdate()->findOrFail($lockedRequest->employee_id);

            if ($lockedRequest->status !== 'pending_hr') {
                throw ValidationException::withMessages([
                    'decision' => 'This request is no longer waiting for HR review.',
                ]);
            }

            $approved = $validated['decision'] === 'approve';

            if ($approved) {
                $balanceService->consume(
                    $employee,
                    $lockedRequest->leaveType,
                    $lockedRequest->requested_days_by_year ?? [],
                    $lockedRequest->id
                );
            }

            $lockedRequest->update([
                'status' => $approved ? 'approved' : 'rejected',
                'hr_reviewed_by' => $request->user()->id,
                'hr_reviewed_at' => now(),
                'hr_review_notes' => $validated['review_notes'] ?? null,
            ]);

            $this->logActivity($request, $lockedRequest, $approved ? 'hr.leave_approved' : 'hr.leave_rejected', [
                'employee_id' => $employee->id,
            ]);
        });

        return redirect()->route('leave.index')->with('status', 'HR review saved.');
    }

    public function cancel(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        DB::transaction(function () use ($request, $leaveRequest): void {
            $lockedRequest = LeaveRequest::query()->lockForUpdate()->findOrFail($leaveRequest->id);
            $employee = Employee::query()->lockForUpdate()->findOrFail($lockedRequest->employee_id);

            abort_unless($employee->user_id === $request->user()->id, 403);

            if (! in_array($lockedRequest->status, ['pending', 'pending_manager', 'pending_hr'], true)) {
                throw ValidationException::withMessages([
                    'decision' => 'Only pending leave requests can be cancelled.',
                ]);
            }

            $lockedRequest->update(['status' => 'cancelled']);
            $this->logActivity($request, $lockedRequest, 'hr.leave_cancelled', [
                'employee_id' => $employee->id,
            ]);
        });

        return redirect()->route('leave.index')->with('status', 'Leave request cancelled.');
    }

    /**
     * @param  array<string, int|string>  $details
     */
    private function logActivity(Request $request, LeaveRequest $leaveRequest, string $action, array $details): void
    {
        ActivityLog::query()->create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'subject_type' => LeaveRequest::class,
            'subject_id' => $leaveRequest->id,
            'details' => $details,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
