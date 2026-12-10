<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\Sale;
use App\Models\ServiceJob;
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
            ->whereBetween('completed_at', [$weekStart, $weekEnd])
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

        $salesHistoryByDate = Sale::query()
            ->where('status', 'completed')
            ->whereBetween('completed_at', [$historyStart, $historyEnd])
            ->selectRaw('DATE(completed_at) as sales_date, SUM(total) as total')
            ->groupBy('sales_date')
            ->get();
        $historicalSalesTotal = (float) $salesHistoryByDate->sum('total');
        $salesForecast = $historicalSalesTotal > 0
            ? round($historicalSalesTotal / self::SALES_HISTORY_DAYS * self::SALES_FORECAST_DAYS, 2)
            : null;

        $usageByProduct = InventoryMovement::query()
            ->whereIn('movement_type', ['sale', 'service_part'])
            ->where('quantity', '<', 0)
            ->whereBetween('created_at', [$historyStart, $historyEnd])
            ->selectRaw('product_id, SUM(ABS(quantity)) as units_used')
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');

        $stockoutForecast = Product::query()
            ->whereIn('id', $usageByProduct->keys())
            ->where('is_active', true)
            ->where('tracks_inventory', true)
            ->get(['id', 'name', 'sku', 'stock_on_hand'])
            ->map(function (Product $product) use ($usageByProduct): array {
                $unitsUsed = (float) $usageByProduct->get($product->id)->units_used;
                $daysUntilStockout = (int) ceil((float) $product->stock_on_hand * self::SALES_HISTORY_DAYS / $unitsUsed);

                return [
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'stock_on_hand' => (float) $product->stock_on_hand,
                    'days_until_stockout' => $daysUntilStockout,
                ];
            })
            ->filter(fn (array $product): bool => $product['days_until_stockout'] <= self::STOCKOUT_FORECAST_DAYS)
            ->sortBy('days_until_stockout')
            ->take(5)
            ->values();

        $maxDailySales = max(1, (float) $weeklySales->max('total'));

        return view('dashboard', [
            'todaySales' => Sale::query()
                ->where('status', 'completed')
                ->whereDate('completed_at', $today)
                ->sum('total'),
            'totalProducts' => Product::query()->where('is_active', true)->count(),
            'lowStockProducts' => Product::query()
                ->where('is_active', true)
                ->where('tracks_inventory', true)
                ->whereColumn('stock_on_hand', '<=', 'reorder_level')
                ->orderBy('stock_on_hand')
                ->limit(5)
                ->get(),
            'lowStockCount' => Product::query()
                ->where('is_active', true)
                ->where('tracks_inventory', true)
                ->whereColumn('stock_on_hand', '<=', 'reorder_level')
                ->count(),
            'activeEmployees' => Employee::query()->where('status', 'active')->count(),
            'customerCount' => Customer::query()->count(),
            'openJobs' => ServiceJob::query()
                ->whereNotIn('status', ['completed', 'released', 'cancelled'])
                ->count(),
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
