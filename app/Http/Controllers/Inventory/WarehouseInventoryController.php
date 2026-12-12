<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Models\WarehouseLocation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class WarehouseInventoryController extends Controller
{
    public function index(Request $request): View
    {
        return $this->inventory($request, false);
    }

    public function store(Request $request): View
    {
        return $this->inventory($request, true);
    }

    private function inventory(Request $request, bool $isStore): View
    {
        $warehouseIds = WarehouseLocation::query()
            ->where('location_type', WarehouseLocation::TYPE_WAREHOUSE)
            ->orderBy('code')
            ->pluck('id');
        $store = WarehouseLocation::query()
            ->where('location_type', WarehouseLocation::TYPE_STORE)
            ->firstOrFail();
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'warehouse_id' => ['nullable', 'integer', Rule::exists('warehouse_locations', 'id')],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'stock' => ['nullable', Rule::in(['all', 'low', 'out'])],
        ]);
        $search = trim($filters['search'] ?? '');
        $stockFilter = $filters['stock'] ?? 'all';
        $selectedWarehouseId = $filters['warehouse_id'] ?? null;

        if ($isStore && $selectedWarehouseId !== null) {
            abort(404);
        }

        if ($selectedWarehouseId !== null && ! $warehouseIds->contains((int) $selectedWarehouseId)) {
            abort(404);
        }

        $locations = $isStore
            ? collect([$store])
            : ($selectedWarehouseId === null
                ? WarehouseLocation::query()
                    ->whereIn('id', $warehouseIds)
                    ->orderBy('code')
                    ->get()
                : WarehouseLocation::query()->whereKey($selectedWarehouseId)->get());
        $visibleLocationIds = $isStore
            ? collect([$store->id])
            : ($selectedWarehouseId === null ? $warehouseIds : collect([(int) $selectedWarehouseId]));

        $products = Product::query()
            ->where('tracks_inventory', true)
            ->with([
                'unit:id,name,abbreviation',
                'category:id,name',
                'inventoryBalances' => fn ($query) => $query
                    ->whereIn('location_id', $visibleLocationIds)
                    ->with('location:id,code,name'),
            ])
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $query) use ($search): void {
                $query->where('name', 'like', '%'.$search.'%')
                    ->orWhere('sku', 'like', '%'.$search.'%')
                    ->orWhere('barcode', 'like', '%'.$search.'%');
            }))
            ->when(isset($filters['category_id']), fn (Builder $query) => $query
                ->where('category_id', $filters['category_id']))
            ->when($stockFilter === 'low', fn (Builder $query) => $query->whereHas(
                'inventoryBalances',
                fn (Builder $balances) => $balances
                    ->whereIn('location_id', $visibleLocationIds)
                    ->where('quantity', '>', 0)
                    ->whereColumn('inventory_balances.quantity', '<=', 'products.reorder_level'),
            ))
            ->when($stockFilter === 'out', fn (Builder $query) => $query->whereDoesntHave(
                'inventoryBalances',
                fn (Builder $balances) => $balances
                    ->whereIn('location_id', $visibleLocationIds)
                    ->where('quantity', '>', 0),
            ))
            ->orderBy('name')
            ->paginate(15)
            ->withQueryString();

        return view(
            $isStore ? 'inventory.store-inventory.index' : 'inventory.warehouse-inventory.index',
            [
                'products' => $products,
                'locations' => $locations,
                'warehouses' => $isStore ? collect() : WarehouseLocation::query()
                    ->whereIn('id', $warehouseIds)
                    ->orderBy('code')
                    ->get(['id', 'code', 'name']),
                'categories' => Category::query()->orderBy('name')->get(['id', 'name']),
                'search' => $search,
                'categoryFilter' => (string) ($filters['category_id'] ?? ''),
                'stockFilter' => $stockFilter,
                'warehouseFilter' => (string) ($selectedWarehouseId ?? ''),
                'isStore' => $isStore,
            ],
        );
    }
}
