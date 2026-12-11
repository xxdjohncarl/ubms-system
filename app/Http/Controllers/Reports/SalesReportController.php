<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\Sale;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SalesReportController extends Controller
{
    public function index(Request $request): View
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $from = CarbonImmutable::parse($validated['from'] ?? now()->startOfMonth()->toDateString())->startOfDay();
        $to = CarbonImmutable::parse($validated['to'] ?? now()->toDateString())->endOfDay();

        if ($from->greaterThan($to)) {
            throw ValidationException::withMessages([
                'from' => 'The start date must be on or before the end date.',
            ]);
        }

        $sales = Sale::query()
            ->where('status', 'completed')
            ->whereBetween('completed_at', [$from, $to]);

        $dailySales = (clone $sales)
            ->selectRaw('DATE(completed_at) as sale_date, COUNT(*) as sale_count, SUM(total) as sales_total')
            ->groupByRaw('DATE(completed_at)')
            ->orderBy('sale_date')
            ->get();
        $salesSummary = (clone $sales)
            ->selectRaw('COUNT(*) as sale_count, COALESCE(SUM(total), 0) as sales_total, COALESCE(AVG(total), 0) as average_sale')
            ->first();

        $paymentBreakdown = Payment::query()
            ->join('sales', 'sales.id', '=', 'payments.sale_id')
            ->where('sales.status', 'completed')
            ->whereBetween('sales.completed_at', [$from, $to])
            ->where('payments.status', 'completed')
            ->select('payments.method', DB::raw('COUNT(*) as payment_count'), DB::raw('SUM(payments.amount) as payment_total'))
            ->groupBy('payments.method')
            ->orderByDesc('payment_total')
            ->get();

        $topProducts = DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.status', 'completed')
            ->whereBetween('sales.completed_at', [$from, $to])
            ->where('sale_items.item_type', 'product')
            ->select(
                'sale_items.product_id',
                'sale_items.description',
                DB::raw('SUM(sale_items.quantity) as quantity_sold'),
                DB::raw('SUM(sale_items.line_total) as sales_total'),
            )
            ->groupBy('sale_items.product_id', 'sale_items.description')
            ->orderByDesc('quantity_sold')
            ->limit(10)
            ->get();

        return view('reports.sales.index', [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'saleCount' => (int) $salesSummary->sale_count,
            'salesTotal' => (float) $salesSummary->sales_total,
            'averageSale' => (float) $salesSummary->average_sale,
            'dailySales' => $dailySales,
            'paymentBreakdown' => $paymentBreakdown,
            'topProducts' => $topProducts,
        ]);
    }
}
