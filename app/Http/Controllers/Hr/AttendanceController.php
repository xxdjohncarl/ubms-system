<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Attendance;
use App\Models\Employee;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AttendanceController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'date' => ['nullable', 'date', 'before_or_equal:today'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $date = $filters['date'] ?? now()->toDateString();
        $search = trim($filters['search'] ?? '');

        $employees = Employee::query()
            ->with(['department', 'attendance' => fn (HasMany $query) => $query->whereDate('attendance_date', $date)])
            ->where('status', '!=', 'terminated')
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('employee_number', 'like', '%'.$search.'%')
                        ->orWhere('first_name', 'like', '%'.$search.'%')
                        ->orWhere('last_name', 'like', '%'.$search.'%');
                });
            })
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->paginate(20)
            ->withQueryString();

        return view('attendance.index', [
            'employees' => $employees,
            'date' => $date,
            'search' => $search,
            'presentCount' => Attendance::query()->whereDate('attendance_date', $date)
                ->whereIn('status', ['present', 'late'])->count(),
            'leaveCount' => Attendance::query()->whereDate('attendance_date', $date)
                ->where('status', 'on_leave')->count(),
            'absentCount' => Attendance::query()->whereDate('attendance_date', $date)
                ->where('status', 'absent')->count(),
            'canManageAttendance' => $request->user()->hasPermission('attendance.manage'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'attendance_date' => ['required', 'date', 'before_or_equal:today'],
            'time_in' => ['nullable', 'date_format:H:i'],
            'time_out' => ['nullable', 'date_format:H:i'],
            'break_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'late_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'overtime_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'status' => ['required', Rule::in(['present', 'late', 'absent', 'on_leave'])],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $date = Carbon::parse($validated['attendance_date']);
        $timeIn = $this->dateTimeFor($date, $validated['time_in'] ?? null);
        $timeOut = $this->dateTimeFor($date, $validated['time_out'] ?? null);

        if ($timeIn && $timeOut && $timeOut->lessThanOrEqualTo($timeIn)) {
            $timeOut->addDay();
        }

        DB::transaction(function () use ($validated, $date, $timeIn, $timeOut, $request): void {
            $employee = Employee::query()->lockForUpdate()->findOrFail($validated['employee_id']);
            $attendance = Attendance::query()
                ->where('employee_id', $employee->id)
                ->whereDate('attendance_date', $date->toDateString())
                ->first();
            $attendance ??= new Attendance([
                'employee_id' => $employee->id,
                'attendance_date' => $date->toDateString(),
            ]);
            $attendance->fill([
                'time_in' => $timeIn,
                'time_out' => $timeOut,
                'break_minutes' => $validated['break_minutes'],
                'late_minutes' => $validated['late_minutes'],
                'overtime_minutes' => $validated['overtime_minutes'],
                'status' => $validated['status'],
                'notes' => $validated['notes'] ?? null,
                'approved_by' => $request->user()->id,
            ])->save();

            ActivityLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'hr.attendance_recorded',
                'subject_type' => Attendance::class,
                'subject_id' => $attendance->id,
                'details' => [
                    'employee_id' => $employee->id,
                    'attendance_date' => $date->toDateString(),
                    'status' => $attendance->status,
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return redirect()
            ->route('attendance.index', ['date' => $date->toDateString()])
            ->with('status', 'Attendance record saved.');
    }

    private function dateTimeFor(Carbon $date, ?string $time): ?Carbon
    {
        return $time ? Carbon::parse($date->toDateString().' '.$time) : null;
    }
}
