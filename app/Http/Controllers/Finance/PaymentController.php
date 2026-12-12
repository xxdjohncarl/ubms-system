<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Support\FinancePeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PaymentController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate(array_merge(FinancePeriod::validationRules(), [
            'search' => ['nullable', 'string', 'max:100'],
            'method' => ['nullable', Rule::in(['all', 'cash', 'card', 'bank_transfer', 'mobile_wallet'])],
        ]));
        $period = FinancePeriod::resolve($filters, (string) config('app.business_timezone'));
        $search = trim($filters['search'] ?? '');
        $method = $filters['method'] ?? 'all';

        $payments = Payment::query()
            ->select(['id', 'sale_id', 'method', 'amount', 'status', 'paid_at'])
            ->with(['sale:id,sale_number,customer_id', 'sale.customer:id,name'])
            ->where('payments.status', 'completed')
            ->whereBetween('paid_at', [$period->fromUtc(), $period->toUtc()])
            ->whereHas('sale', fn (Builder $sales): Builder => $sales
                ->whereIn('status', ['completed', 'pending_payment']))
            ->when($method !== 'all', fn (Builder $query): Builder => $query->where('method', $method))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->whereHas('sale', function (Builder $sales) use ($search): void {
                    $sales->where('sale_number', 'like', '%'.$search.'%')
                        ->orWhereHas('customer', fn (Builder $customers): Builder => $customers
                            ->where('name', 'like', '%'.$search.'%'));
                });
            })
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        return view('finance.payments.index', compact('period', 'payments', 'search', 'method'));
    }
}
