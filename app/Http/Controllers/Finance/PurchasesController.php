<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\PurchaseOrder;
use App\Support\FinancePeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PurchasesController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate(array_merge(FinancePeriod::validationRules(), [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['all', 'draft', 'ordered', 'partially_received', 'received'])],
        ]));
        $period = FinancePeriod::resolve($filters, (string) config('app.business_timezone'));
        $search = trim($filters['search'] ?? '');
        $status = $filters['status'] ?? 'all';

        $purchases = PurchaseOrder::query()
            ->with('supplier:id,name')
            ->where('ordered_at', '>=', $period->from->toDateString())
            ->where('ordered_at', '<', $period->to->addDay()->toDateString())
            ->when($status !== 'all', fn (Builder $query): Builder => $query->where('status', $status))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('order_number', 'like', '%'.$search.'%')
                        ->orWhereHas('supplier', fn (Builder $suppliers): Builder => $suppliers
                            ->where('name', 'like', '%'.$search.'%'));
                });
            })
            ->orderByDesc('ordered_at')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        return view('finance.purchases.index', compact('period', 'purchases', 'search', 'status'));
    }
}
