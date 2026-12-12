<?php

namespace App\Http\Controllers\Services;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Product;
use App\Models\ServiceAssignment;
use App\Models\ServiceJob;
use App\Models\ServiceJobUpdate;
use App\Models\ServicePartUsed;
use App\Models\User;
use App\Models\WarehouseLocation;
use App\Services\Hr\EmployeeServiceFeeAccrual;
use App\Services\Inventory\QuantityPrecision;
use App\Services\Inventory\StockLedger;
use App\Services\ServiceJobBillingService;
use App\Services\VatCalculator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ServiceJobController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'in:all,pending,diagnosed,in_progress,waiting_for_parts,completed,released,cancelled'],
        ]);
        $search = trim($filters['search'] ?? '');
        $status = $filters['status'] ?? 'all';
        $user = $request->user();

        $jobs = ServiceJob::query()
            ->with(['customer', 'assignments' => fn ($query) => $query->whereNull('ended_at')->with(['technician', 'employee'])])
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('job_number', 'like', '%'.$search.'%')
                        ->orWhere('device_type', 'like', '%'.$search.'%')
                        ->orWhere('serial_number', 'like', '%'.$search.'%')
                        ->orWhereHas('customer', fn (Builder $customers) => $customers
                            ->where('name', 'like', '%'.$search.'%'));
                });
            })
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when(
                $user->hasRole('technician') && ! $user->hasPermission('services.assign'),
                fn (Builder $query) => $query->whereHas('assignments', fn (Builder $assignments) => $assignments
                    ->where('technician_id', $user->id)
                    ->whereNull('ended_at')),
            )
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        return view('services.index', [
            'jobs' => $jobs,
            'search' => $search,
            'status' => $status,
            'openJobCount' => ServiceJob::query()->whereNotIn('status', ['completed', 'released', 'cancelled'])->count(),
            'completedJobCount' => ServiceJob::query()->whereIn('status', ['completed', 'released'])->count(),
        ]);
    }

    public function create(): View
    {
        return view('services.create', [
            'customers' => Customer::query()->orderBy('name')->get(['id', 'customer_number', 'name', 'phone']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'customer_contact' => ['nullable', 'string', 'max:40'],
            'device_type' => ['required', 'string', 'max:80'],
            'device_brand' => ['nullable', 'string', 'max:100'],
            'device_model' => ['nullable', 'string', 'max:120'],
            'serial_number' => ['nullable', 'string', 'max:120'],
            'reported_problem' => ['required', 'string', 'max:5000'],
            'requested_service' => ['required', 'string', 'max:5000'],
            'service_price' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'expected_completion_at' => ['nullable', 'date', 'after_or_equal:today'],
        ]);

        $job = DB::transaction(function () use ($validated, $request): ServiceJob {
            $customer = Customer::query()->lockForUpdate()->findOrFail($validated['customer_id']);
            $job = ServiceJob::query()->create($validated + [
                'job_number' => 'JOB-'.now()->format('Ymd').'-'.Str::upper((string) Str::ulid()),
                'customer_contact' => ($validated['customer_contact'] ?? null) ?: $customer->phone,
                'status' => 'pending',
                'payment_status' => 'unpaid',
                'created_by' => $request->user()->id,
            ]);

            ServiceJobUpdate::query()->create([
                'service_job_id' => $job->id,
                'user_id' => $request->user()->id,
                'status' => 'pending',
                'notes' => 'Service job created.',
            ]);

            ActivityLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'services.job_created',
                'subject_type' => ServiceJob::class,
                'subject_id' => $job->id,
                'details' => ['job_number' => $job->job_number, 'customer_id' => $customer->id],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return $job;
        });

        return redirect()
            ->route('services.show', $job)
            ->with('status', 'Service job created.');
    }

    public function show(Request $request, ServiceJob $serviceJob, ServiceJobBillingService $billing, VatCalculator $vatCalculator): View
    {
        $this->authorizeJobAccess($serviceJob, $request->user());
        $serviceJob->load([
            'customer',
            'creator',
            'sale',
            'assignments' => fn ($query) => $query->with(['technician', 'employee', 'assignedBy'])->latest('assigned_at'),
            'updates' => fn ($query) => $query->with('user')->latest(),
            'partsUsed' => fn ($query) => $query->with('product')->latest(),
        ]);

        $technicianEmployees = $request->user()->hasPermission('services.assign')
            ? Employee::query()
                ->where('status', 'active')
                ->whereHas('position', fn (Builder $query) => $query->where('code', 'TECHNICIAN'))
                ->orderBy('last_name')
                ->orderBy('first_name')
                ->get()
            : collect();
        $linkedTechnicianIds = $technicianEmployees->pluck('user_id')->filter()->all();
        $billingTotal = $billing->estimateTotal($serviceJob);
        $billingAmounts = $vatCalculator->splitInclusiveAmount((int) round($billingTotal * 100));

        return view('services.show', [
            'job' => $serviceJob,
            'billingSubtotal' => $billingAmounts['subtotal_cents'] / 100,
            'billingTax' => $billingAmounts['tax_cents'] / 100,
            'billingTotal' => $billingTotal,
            'vatRatePercent' => VatCalculator::RATE_PERCENT,
            'technicians' => $request->user()->hasPermission('services.assign')
                ? User::query()
                    ->where('is_active', true)
                    ->whereHas('roles', fn (Builder $query) => $query->where('name', 'technician'))
                    ->when($linkedTechnicianIds !== [], fn (Builder $query) => $query->whereNotIn('id', $linkedTechnicianIds))
                    ->orderBy('name')
                    ->get(['id', 'name'])
                : collect(),
            'technicianEmployees' => $technicianEmployees,
            'products' => $request->user()->hasPermission('services.parts.record')
                ? Product::query()
                    ->where('is_active', true)
                    ->where('tracks_inventory', true)
                    ->with(['inventoryBalances' => fn ($query) => $query->where(
                        'location_id',
                        WarehouseLocation::query()->where('location_type', WarehouseLocation::TYPE_STORE)->value('id'),
                    )])
                    ->orderBy('name')
                    ->get(['id', 'name', 'sku'])
                : collect(),
        ]);
    }

    public function assign(Request $request, ServiceJob $serviceJob): RedirectResponse
    {
        $validated = $request->validate([
            'assignee' => ['required', 'string', 'regex:/^(employee|user):[1-9][0-9]*$/'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        [$assigneeType, $assigneeId] = explode(':', $validated['assignee'], 2);
        $assigneeId = (int) $assigneeId;

        DB::transaction(function () use ($validated, $serviceJob, $request, $assigneeType, $assigneeId): void {
            $job = ServiceJob::query()->lockForUpdate()->findOrFail($serviceJob->id);

            $employee = null;
            $technician = null;

            if ($assigneeType === 'employee') {
                $employee = Employee::query()
                    ->where('status', 'active')
                    ->whereHas('position', fn (Builder $query) => $query->where('code', 'TECHNICIAN'))
                    ->lockForUpdate()
                    ->find($assigneeId);

                if ($employee === null) {
                    throw ValidationException::withMessages([
                        'assignee' => 'Choose an active employee with the Technician position.',
                    ]);
                }

                if ($employee->user_id !== null) {
                    $technician = User::query()
                        ->where('is_active', true)
                        ->lockForUpdate()
                        ->find($employee->user_id);
                }
            } else {
                $technician = User::query()->lockForUpdate()->find($assigneeId);

                if (! $technician?->is_active || ! $technician->hasRole('technician')) {
                    throw ValidationException::withMessages([
                        'assignee' => 'Choose an active technician account.',
                    ]);
                }
            }

            if (in_array($job->status, ['completed', 'released', 'cancelled'], true)) {
                throw ValidationException::withMessages([
                    'assignee' => 'A closed service job cannot be reassigned.',
                ]);
            }

            $technicianName = $employee?->fullName() ?? $technician->name;
            $technicianId = $technician?->id;
            $employeeId = $employee?->id;
            $job->assignments()->whereNull('ended_at')->update(['ended_at' => now()]);
            ServiceAssignment::query()->create([
                'service_job_id' => $job->id,
                'technician_id' => $technicianId,
                'employee_id' => $employeeId,
                'assigned_by' => $request->user()->id,
                'assigned_at' => now(),
                'notes' => $validated['notes'] ?? null,
            ]);

            ServiceJobUpdate::query()->create([
                'service_job_id' => $job->id,
                'user_id' => $request->user()->id,
                'status' => $job->status,
                'notes' => $validated['notes'] ?? 'Assigned to '.$technicianName.'.',
                'metadata' => ['technician_id' => $technicianId, 'employee_id' => $employeeId],
            ]);

            ActivityLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'services.job_assigned',
                'subject_type' => ServiceJob::class,
                'subject_id' => $job->id,
                'details' => ['technician_id' => $technicianId, 'employee_id' => $employeeId],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return back()->with('status', 'Technician assigned.');
    }

    public function update(Request $request, ServiceJob $serviceJob, EmployeeServiceFeeAccrual $serviceFeeAccrual): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(['pending', 'diagnosed', 'in_progress', 'waiting_for_parts', 'completed', 'cancelled'])],
            'notes' => ['required', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($validated, $serviceJob, $request, $serviceFeeAccrual): void {
            $job = ServiceJob::query()->lockForUpdate()->findOrFail($serviceJob->id);
            $this->authorizeJobAccess($job, $request->user());
            $allowedNextStatuses = [
                'pending' => ['diagnosed', 'in_progress', 'cancelled'],
                'diagnosed' => ['in_progress', 'waiting_for_parts', 'cancelled'],
                'in_progress' => ['waiting_for_parts', 'completed', 'cancelled'],
                'waiting_for_parts' => ['in_progress', 'cancelled'],
                'completed' => [],
                'released' => [],
                'cancelled' => [],
            ];

            if ($validated['status'] !== $job->status
                && ! in_array($validated['status'], $allowedNextStatuses[$job->status] ?? [], true)) {
                throw ValidationException::withMessages([
                    'status' => 'The service job cannot move from its current status to the selected status.',
                ]);
            }

            $wasCompleted = $job->status === 'completed';
            $job->status = $validated['status'];
            if ($job->status === 'completed' && $job->completed_at === null) {
                $job->completed_at = now();
            }
            $job->save();

            if (! $wasCompleted && $job->status === 'completed') {
                $serviceFeeAccrual->recordCompletedRepair($job, $request->user());
            }

            ServiceJobUpdate::query()->create([
                'service_job_id' => $job->id,
                'user_id' => $request->user()->id,
                'status' => $job->status,
                'notes' => $validated['notes'],
            ]);

            ActivityLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'services.job_updated',
                'subject_type' => ServiceJob::class,
                'subject_id' => $job->id,
                'details' => ['status' => $job->status],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return back()->with('status', 'Service job updated.');
    }

    public function recordPart(
        Request $request,
        ServiceJob $serviceJob,
        StockLedger $stockLedger,
        QuantityPrecision $quantityPrecision,
    ): RedirectResponse {
        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'notes' => ['required', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($validated, $serviceJob, $request, $stockLedger, $quantityPrecision): void {
            $job = ServiceJob::query()->lockForUpdate()->findOrFail($serviceJob->id);
            $this->authorizeJobAccess($job, $request->user());

            if (in_array($job->status, ['completed', 'released', 'cancelled'], true)) {
                throw ValidationException::withMessages([
                    'product_id' => 'Parts cannot be added to a closed service job.',
                ]);
            }

            $product = Product::query()->lockForUpdate()->findOrFail($validated['product_id']);
            $product->loadMissing('unit');
            $store = WarehouseLocation::query()
                ->where('location_type', WarehouseLocation::TYPE_STORE)
                ->lockForUpdate()
                ->firstOrFail();
            $quantityMilliUnits = (int) round((float) $validated['quantity'] * 1000);
            $stockMilliUnits = $stockLedger->availableMilliUnits($product, $store);

            if (! $product->is_active || ! $product->tracks_inventory) {
                throw ValidationException::withMessages([
                    'product_id' => 'Choose an active product that tracks inventory.',
                ]);
            }

            $quantityPrecision->assertValid(
                $product->unit->abbreviation,
                $validated['quantity'],
                'quantity',
            );
            if ($stockMilliUnits < $quantityMilliUnits) {
                throw ValidationException::withMessages([
                    'quantity' => 'There is not enough stock to record these parts.',
                ]);
            }

            $quantity = $quantityMilliUnits / 1000;
            $movement = $stockLedger->change(
                $product,
                $store,
                -$quantityMilliUnits,
                'service_part',
                $request->user(),
                $validated['notes'],
                ServiceJob::class,
                $job->id,
                fromLocation: $store,
            );

            $part = ServicePartUsed::query()->create([
                'service_job_id' => $job->id,
                'product_id' => $product->id,
                'inventory_movement_id' => $movement->id,
                'recorded_by' => $request->user()->id,
                'quantity' => $quantity,
                'unit_cost' => $product->purchase_price,
                'notes' => $validated['notes'],
            ]);

            ServiceJobUpdate::query()->create([
                'service_job_id' => $job->id,
                'user_id' => $request->user()->id,
                'status' => $job->status,
                'notes' => 'Parts used: '.number_format($quantity, 3).' × '.$product->name.'.',
                'metadata' => ['service_part_used_id' => $part->id],
            ]);

            ActivityLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'services.part_recorded',
                'subject_type' => ServiceJob::class,
                'subject_id' => $job->id,
                'details' => [
                    'product_id' => $product->id,
                    'quantity' => $quantity,
                    'stock_on_hand' => $product->stock_on_hand,
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return back()->with('status', 'Part usage recorded and inventory updated.');
    }

    public function bill(
        Request $request,
        ServiceJob $serviceJob,
        ServiceJobBillingService $billing,
    ): RedirectResponse {
        $validated = $request->validate([
            'payment_method' => ['required', Rule::in(['cash', 'card', 'bank_transfer', 'mobile_wallet'])],
            'amount_tendered' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'reference_number' => [
                Rule::requiredIf(in_array($request->input('payment_method'), ['card', 'bank_transfer', 'mobile_wallet'], true)),
                'nullable',
                'string',
                'max:120',
            ],
        ]);

        $sale = $billing->bill(
            $serviceJob,
            $validated['payment_method'],
            $validated['amount_tendered'],
            $validated['reference_number'] ?? null,
            $request->user(),
            $request->ip(),
            $request->userAgent(),
        );

        return redirect()
            ->route('sales.show', $sale)
            ->with('status', 'Service job billed and device released.');
    }

    private function authorizeJobAccess(ServiceJob $serviceJob, User $user): void
    {
        if ($user->hasPermission('services.assign')) {
            return;
        }

        abort_unless(
            $serviceJob->assignments()
                ->where('technician_id', $user->id)
                ->whereNull('ended_at')
                ->exists(),
            403,
        );
    }
}
