<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\Sale;
use App\Models\ServiceJob;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DashboardController extends Controller
{
    private const SALES_HISTORY_DAYS = 28;

    private const SALES_FORECAST_DAYS = 7;

    private const STOCKOUT_FORECAST_DAYS = 30;

    public function __invoke(): View
    {
        $now = now();
        $today = $now->toDateString();
        $weekStart = $now->copy()->subDays(6)->startOfDay();
        $weekEnd = $now->copy()->endOfDay();
        $historyStart = $now->copy()->subDays(self::SALES_HISTORY_DAYS)->startOfDay();
        $historyEnd = $now->copy()->subDay()->endOfDay();

        $salesByDate = Sale::query()
            ->where('status', 'completed')
            ->whereBetween('completed_at', [$historyStart, $weekEnd])
            ->selectRaw('DATE(completed_at) as sales_date, SUM(total) as total')
            ->groupBy('sales_date')
            ->get()
            ->keyBy('sales_date');

        $weeklySales = collect(range(0, 6))->map(function (int $offset) use ($weekStart, $salesByDate): array {
            $date = $weekStart->copy()->addDays($offset);
            $total = (float) ($salesByDate->get($date->toDateString())?->total ?? 0);

            return [
                'label' => $date->format('D'),
                'date' => $date->toDateString(),
                'total' => $total,
            ];
        });

        $salesHistoryByDate = $salesByDate->filter(
            fn ($sale, string $date): bool => $date >= $historyStart->toDateString()
                && $date <= $historyEnd->toDateString(),
        );
        $historicalSalesTotal = (float) $salesHistoryByDate->sum('total');
        $salesForecast = $historicalSalesTotal > 0
            ? round($historicalSalesTotal / self::SALES_HISTORY_DAYS * self::SALES_FORECAST_DAYS, 2)
            : null;

        $usageByProduct = InventoryMovement::query()
            ->whereIn('movement_type', ['sale', 'service_part'])
            ->where('quantity', '<', 0)
            ->whereBetween('created_at', [$historyStart, $historyEnd])
            ->select('product_id')
            ->selectRaw('SUM(ABS(quantity)) as units_used')
            ->groupBy('product_id');

        $stockoutForecast = Product::query()
            ->joinSub($usageByProduct, 'recent_usage', fn ($join) => $join->on('products.id', '=', 'recent_usage.product_id'))
            ->where('is_active', true)
            ->where('tracks_inventory', true)
            ->whereRaw('recent_usage.units_used * ? >= products.stock_on_hand * ?', [
                self::STOCKOUT_FORECAST_DAYS,
                self::SALES_HISTORY_DAYS,
            ])
            ->get(['products.id', 'products.name', 'products.sku', 'products.stock_on_hand', 'recent_usage.units_used'])
            ->map(function (Product $product): array {
                $unitsUsed = (float) $product->units_used;
                $daysUntilStockout = (int) ceil((float) $product->stock_on_hand * self::SALES_HISTORY_DAYS / $unitsUsed);

                return [
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'stock_on_hand' => (float) $product->stock_on_hand,
                    'days_until_stockout' => $daysUntilStockout,
                ];
            })
            ->sortBy('days_until_stockout')
            ->take(5)
            ->values();

        $stats = DB::query()
            ->selectSub(
                Product::query()->where('is_active', true)->selectRaw('COUNT(*)'),
                'total_products',
            )
            ->selectSub(
                Product::query()
                    ->where('is_active', true)
                    ->where('tracks_inventory', true)
                    ->whereColumn('stock_on_hand', '<=', 'reorder_level')
                    ->selectRaw('COUNT(*)'),
                'low_stock_count',
            )
            ->selectSub(Employee::query()->where('status', 'active')->selectRaw('COUNT(*)'), 'active_employees')
            ->selectSub(Customer::query()->selectRaw('COUNT(*)'), 'customer_count')
            ->selectSub(
                ServiceJob::query()
                    ->whereNotIn('status', ['completed', 'released', 'cancelled'])
                    ->selectRaw('COUNT(*)'),
                'open_jobs',
            )
            ->first();

        $maxDailySales = max(1, (float) $weeklySales->max('total'));

        return view('dashboard', [
            'todaySales' => (float) ($salesByDate->get($today)?->total ?? 0),
            'totalProducts' => (int) $stats->total_products,
            'lowStockProducts' => Product::query()
                ->where('is_active', true)
                ->where('tracks_inventory', true)
                ->whereColumn('stock_on_hand', '<=', 'reorder_level')
                ->orderBy('stock_on_hand')
                ->limit(5)
                ->get(),
            'lowStockCount' => (int) $stats->low_stock_count,
            'activeEmployees' => (int) $stats->active_employees,
            'customerCount' => (int) $stats->customer_count,
            'openJobs' => (int) $stats->open_jobs,
            'recentJobs' => ServiceJob::query()
                ->with('customer')
                ->whereNotIn('status', ['released', 'cancelled'])
                ->latest()
                ->limit(5)
                ->get(),
            'recentActivity' => ActivityLog::query()
                ->with('user')
                ->latest()
                ->limit(5)
                ->get(),
            'weeklySales' => $weeklySales,
            'maxDailySales' => $maxDailySales,
            'salesForecast' => $salesForecast,
            'salesHistoryDays' => $salesHistoryByDate->count(),
            'salesForecastDays' => self::SALES_FORECAST_DAYS,
            'stockoutForecast' => $stockoutForecast,
            'stockoutForecastDays' => self::STOCKOUT_FORECAST_DAYS,
        ]);
    }
}
