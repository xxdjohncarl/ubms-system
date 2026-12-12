<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\ExpenseRequest;
use App\Models\ActivityLog;
use App\Models\Expense;
use App\Support\FinancePeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ExpenseController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate(array_merge(FinancePeriod::validationRules(), [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['all', 'approved', 'voided'])],
        ]));
        $period = FinancePeriod::resolve($filters, (string) config('app.business_timezone'));
        $search = trim($filters['search'] ?? '');
        $status = $filters['status'] ?? 'all';

        $expenses = Expense::query()
            ->with('recorder:id,name')
            ->where('incurred_on', '>=', $period->from->toDateString())
            ->where('incurred_on', '<', $period->to->addDay()->toDateString())
            ->when($status !== 'all', fn (Builder $query): Builder => $query->where('status', $status))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('expense_number', 'like', '%'.$search.'%')
                        ->orWhere('category', 'like', '%'.$search.'%')
                        ->orWhere('description', 'like', '%'.$search.'%')
                        ->orWhere('supplier_name', 'like', '%'.$search.'%');
                });
            })
            ->orderByDesc('incurred_on')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        return view('finance.expenses.index', compact('period', 'expenses', 'search', 'status'));
    }

    public function create(): View
    {
        return view('finance.expenses.form', ['expense' => null]);
    }

    public function store(ExpenseRequest $request): RedirectResponse
    {
        $expense = DB::transaction(function () use ($request): Expense {
            $expense = Expense::query()->create([
                ...$request->safe()->only(['category', 'description', 'amount', 'incurred_on', 'supplier_name']),
                'expense_number' => 'EXP-'.now((string) config('app.business_timezone'))->format('Ymd').'-'.Str::upper((string) Str::ulid()),
                'status' => 'approved',
                'recorded_by' => $request->user()->id,
            ]);

            $this->logChange($request, $expense, 'finance.expense_created');

            return $expense;
        });

        return redirect()->route('finance.expenses')->with('status', "Expense {$expense->expense_number} recorded.");
    }

    public function edit(Expense $expense): View
    {
        abort_unless($expense->status === 'approved', 404);

        return view('finance.expenses.form', compact('expense'));
    }

    public function update(ExpenseRequest $request, Expense $expense): RedirectResponse
    {
        DB::transaction(function () use ($request, $expense): void {
            $lockedExpense = Expense::query()->lockForUpdate()->findOrFail($expense->id);
            abort_unless($lockedExpense->status === 'approved', 404);
            $lockedExpense->fill($request->safe()->only([
                'category',
                'description',
                'amount',
                'incurred_on',
                'supplier_name',
            ]));
            $lockedExpense->save();

            $this->logChange($request, $lockedExpense, 'finance.expense_updated');
        });

        return redirect()->route('finance.expenses')->with('status', "Expense {$expense->expense_number} updated.");
    }

    public function destroy(Request $request, Expense $expense): RedirectResponse
    {
        DB::transaction(function () use ($request, $expense): void {
            $lockedExpense = Expense::query()->lockForUpdate()->findOrFail($expense->id);
            abort_unless($lockedExpense->status === 'approved', 404);
            $lockedExpense->status = 'voided';
            $lockedExpense->save();

            $this->logChange($request, $lockedExpense, 'finance.expense_voided');
        });

        return redirect()->route('finance.expenses')->with('status', "Expense {$expense->expense_number} voided.");
    }

    private function logChange(Request $request, Expense $expense, string $action): void
    {
        ActivityLog::query()->create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'subject_type' => Expense::class,
            'subject_id' => $expense->id,
            'details' => [
                'expense_number' => $expense->expense_number,
                'category' => $expense->category,
                'amount' => $expense->amount,
                'status' => $expense->status,
            ],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
