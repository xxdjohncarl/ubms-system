<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\WarehouseLocation;
use App\Services\Inventory\StockAdjustmentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class StockAdjustmentController extends Controller
{
    public function create(Request $request): View
    {
        $filters = $request->validate([
            'product_id' => ['nullable', 'integer', 'exists:products,id'],
            'location_id' => ['nullable', 'integer', 'exists:warehouse_locations,id'],
        ]);

        return view('inventory.adjustments.create', [
            'products' => Product::query()
                ->where('tracks_inventory', true)
                ->with('unit:id,name,abbreviation')
                ->orderBy('name')
                ->get(['id', 'name', 'sku', 'unit_id']),
            'locations' => $this->adjustableLocations(),
            'selectedProductId' => (string) ($filters['product_id'] ?? ''),
            'selectedLocationId' => (string) ($filters['location_id'] ?? ''),
        ]);
    }

    public function store(Request $request, StockAdjustmentService $stockAdjustmentService): RedirectResponse
    {
        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'location_id' => ['required', 'integer', 'exists:warehouse_locations,id'],
            'direction' => ['required', Rule::in(['increase', 'decrease'])],
            'quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'notes' => ['required', 'string', 'max:1000'],
        ]);

        $product = Product::query()->findOrFail($validated['product_id']);
        $location = WarehouseLocation::query()->findOrFail($validated['location_id']);
        $stockAdjustmentService->adjust(
            $product,
            $location,
            $validated['direction'],
            $validated['quantity'],
            $request->user(),
            $validated['notes'],
            $request->ip(),
            $request->userAgent(),
        );

        return redirect()
            ->route('inventory.adjustments.index')
            ->with('status', 'Stock adjustment saved.');
    }

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'location_id' => ['nullable', 'integer', 'exists:warehouse_locations,id'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $search = trim($filters['search'] ?? '');
        $adjustments = InventoryMovement::query()
            ->where('movement_type', 'adjustment')
            ->with([
                'product:id,name,sku,unit_id',
                'product.unit:id,name,abbreviation',
                'fromLocation:id,code,name',
                'toLocation:id,code,name',
                'performedBy:id,name',
                'reference',
            ])
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $query) use ($search): void {
                $query->whereHas('product', fn (Builder $products) => $products
                    ->where('name', 'like', '%'.$search.'%')
                    ->orWhere('sku', 'like', '%'.$search.'%'))
                    ->orWhere('notes', 'like', '%'.$search.'%');
            }))
            ->when(isset($filters['location_id']), fn (Builder $query) => $query->where(function (Builder $query) use ($filters): void {
                $query->where('from_location_id', $filters['location_id'])
                    ->orWhere('to_location_id', $filters['location_id']);
            }))
            ->when(isset($filters['from']), fn (Builder $query) => $query
                ->whereDate('created_at', '>=', $filters['from']))
            ->when(isset($filters['to']), fn (Builder $query) => $query
                ->whereDate('created_at', '<=', $filters['to']))
            ->latest('created_at')
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        return view('inventory.adjustments.index', [
            'adjustments' => $adjustments,
            'locations' => $this->adjustableLocations(),
            'search' => $search,
            'locationFilter' => (string) ($filters['location_id'] ?? ''),
            'fromDate' => $filters['from'] ?? '',
            'toDate' => $filters['to'] ?? '',
        ]);
    }

    /**
     * @return Collection<int, WarehouseLocation>
     */
    private function adjustableLocations(): Collection
    {
        return WarehouseLocation::query()
            ->whereIn('location_type', [
                WarehouseLocation::TYPE_WAREHOUSE,
                WarehouseLocation::TYPE_STORE,
            ])
            ->orderBy('location_type')
            ->orderBy('code')
            ->get(['id', 'code', 'name']);
    }
}
