<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\Sale;
use App\Support\FinancePeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SalesRevenueController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate(array_merge(FinancePeriod::validationRules(), [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['all', 'completed', 'voided'])],
        ]));
        $period = FinancePeriod::resolve($filters, (string) config('app.business_timezone'));
        $search = trim($filters['search'] ?? '');
        $status = $filters['status'] ?? 'completed';

        $sales = Sale::query()
            ->select(['id', 'sale_number', 'customer_id', 'cashier_id', 'subtotal', 'total', 'status', 'completed_at'])
            ->with(['customer:id,name', 'cashier:id,name'])
            ->whereBetween('completed_at', [$period->fromUtc(), $period->toUtc()])
            ->when($status !== 'all', fn (Builder $query): Builder => $query->where('status', $status))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('sale_number', 'like', '%'.$search.'%')
                        ->orWhereHas('customer', fn (Builder $customers): Builder => $customers
                            ->where('name', 'like', '%'.$search.'%'));
                });
            })
            ->orderByDesc('completed_at')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        return view('finance.sales-revenue.index', compact('period', 'sales', 'search', 'status'));
    }
}
