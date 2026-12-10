<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseReceipt;
use App\Models\PurchaseReceiptItem;
use App\Models\Supplier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PurchaseOrderController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'in:all,ordered,partially_received,received'],
        ]);
        $search = trim($filters['search'] ?? '');
        $status = $filters['status'] ?? 'all';

        $orders = PurchaseOrder::query()
            ->with('supplier')
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('order_number', 'like', '%'.$search.'%')
                        ->orWhereHas('supplier', fn (Builder $suppliers) => $suppliers
                            ->where('name', 'like', '%'.$search.'%'));
                });
            })
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        return view('purchasing.orders.index', [
            'orders' => $orders,
            'search' => $search,
            'status' => $status,
            'openOrderCount' => PurchaseOrder::query()->whereIn('status', ['ordered', 'partially_received'])->count(),
            'receivedValue' => PurchaseOrder::query()->where('status', 'received')->sum('total'),
        ]);
    }

    public function create(): View
    {
        return view('purchasing.orders.create', [
            'suppliers' => Supplier::query()->where('is_active', true)->orderBy('name')->get(),
            'products' => Product::query()
                ->where('is_active', true)
                ->where('tracks_inventory', true)
                ->orderBy('name')
                ->get(['id', 'sku', 'name', 'purchase_price']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'expected_at' => ['nullable', 'date', 'after_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:40'],
            'items.*' => ['required', 'array:product_id,quantity,unit_cost'],
            'items.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
        ]);

        $purchaseOrder = DB::transaction(function () use ($validated, $request): PurchaseOrder {
            $supplier = Supplier::query()->lockForUpdate()->findOrFail($validated['supplier_id']);

            if (! $supplier->is_active) {
                throw ValidationException::withMessages([
                    'supplier_id' => 'This supplier is not active.',
                ]);
            }

            $products = Product::query()
                ->whereKey(collect($validated['items'])->pluck('product_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($products->count() !== count($validated['items'])) {
                throw ValidationException::withMessages([
                    'items' => 'A selected product is no longer available.',
                ]);
            }

            $lines = [];
            $subtotalCents = 0;

            foreach ($validated['items'] as $index => $item) {
                $product = $products->get((int) $item['product_id']);

                if (! $product->is_active || ! $product->tracks_inventory) {
                    throw ValidationException::withMessages([
                        "items.{$index}.product_id" => 'Choose an active product that tracks inventory.',
                    ]);
                }

                $quantityMilliUnits = (int) round((float) $item['quantity'] * 1000);
                $unitCostCents = (int) round((float) $item['unit_cost'] * 100);
                $lineTotalCents = (int) round($quantityMilliUnits * $unitCostCents / 1000);
                $subtotalCents += $lineTotalCents;
                $lines[] = [
                    'product' => $product,
                    'quantity_milli_units' => $quantityMilliUnits,
                    'unit_cost_cents' => $unitCostCents,
                    'line_total_cents' => $lineTotalCents,
                ];
            }

            $purchaseOrder = PurchaseOrder::query()->create([
                'order_number' => 'PO-'.now()->format('Ymd').'-'.Str::upper((string) Str::ulid()),
                'supplier_id' => $supplier->id,
                'ordered_by' => $request->user()->id,
                'status' => 'ordered',
                'ordered_at' => today(),
                'expected_at' => $validated['expected_at'] ?? null,
                'subtotal' => $subtotalCents / 100,
                'tax_amount' => 0,
                'total' => $subtotalCents / 100,
                'notes' => $validated['notes'] ?? null,
            ]);

            foreach ($lines as $line) {
                PurchaseOrderItem::query()->create([
                    'purchase_order_id' => $purchaseOrder->id,
                    'product_id' => $line['product']->id,
                    'quantity_ordered' => $line['quantity_milli_units'] / 1000,
                    'quantity_received' => 0,
                    'unit_cost' => $line['unit_cost_cents'] / 100,
                    'line_total' => $line['line_total_cents'] / 100,
                ]);
            }

            ActivityLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'purchasing.order_created',
                'subject_type' => PurchaseOrder::class,
                'subject_id' => $purchaseOrder->id,
                'details' => [
                    'order_number' => $purchaseOrder->order_number,
                    'supplier_id' => $supplier->id,
                    'total' => $purchaseOrder->total,
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return $purchaseOrder;
        });

        return redirect()
            ->route('purchasing.orders.show', $purchaseOrder)
            ->with('status', 'Purchase order created.');
    }

    public function show(PurchaseOrder $purchaseOrder): View
    {
        $purchaseOrder->load([
            'supplier',
            'orderedBy',
            'items.product',
            'receipts.items.product',
            'receipts.items.purchaseOrderItem',
        ]);

        return view('purchasing.orders.show', ['purchaseOrder' => $purchaseOrder]);
    }

    public function receive(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $validated = $request->validate([
            'received' => ['required', 'array', 'min:1', 'max:40'],
            'received.*' => ['required', 'numeric', 'min:0', 'decimal:0,3'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($validated, $purchaseOrder, $request): void {
            $lockedOrder = PurchaseOrder::query()->lockForUpdate()->findOrFail($purchaseOrder->id);

            if (! in_array($lockedOrder->status, ['ordered', 'partially_received'], true)) {
                throw ValidationException::withMessages([
                    'received' => 'This purchase order is not open for receiving.',
                ]);
            }

            $orderItems = PurchaseOrderItem::query()
                ->where('purchase_order_id', $lockedOrder->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $requestedItemIds = array_map('intval', array_keys($validated['received']));

            if (array_diff($requestedItemIds, $orderItems->keys()->map(fn ($id): int => (int) $id)->all()) !== []) {
                throw ValidationException::withMessages([
                    'received' => 'A selected line does not belong to this purchase order.',
                ]);
            }

            $receivingLines = [];
            foreach ($validated['received'] as $itemId => $quantity) {
                $quantityMilliUnits = (int) round((float) $quantity * 1000);

                if ($quantityMilliUnits === 0) {
                    continue;
                }

                $orderItem = $orderItems->get((int) $itemId);
                $remainingMilliUnits = (int) round(
                    ((float) $orderItem->quantity_ordered - (float) $orderItem->quantity_received) * 1000,
                );

                if ($quantityMilliUnits > $remainingMilliUnits) {
                    throw ValidationException::withMessages([
                        "received.{$itemId}" => 'The received quantity cannot exceed the remaining quantity.',
                    ]);
                }

                $receivingLines[] = [
                    'order_item' => $orderItem,
                    'quantity_milli_units' => $quantityMilliUnits,
                ];
            }

            if ($receivingLines === []) {
                throw ValidationException::withMessages([
                    'received' => 'Enter a quantity greater than zero for at least one item.',
                ]);
            }

            $receipt = PurchaseReceipt::query()->create([
                'receipt_number' => 'RCV-'.now()->format('Ymd').'-'.Str::upper((string) Str::ulid()),
                'purchase_order_id' => $lockedOrder->id,
                'received_by' => $request->user()->id,
                'received_at' => now(),
                'notes' => $validated['notes'] ?? null,
            ]);

            foreach ($receivingLines as $line) {
                /** @var PurchaseOrderItem $orderItem */
                $orderItem = $line['order_item'];
                $product = Product::query()->lockForUpdate()->findOrFail($orderItem->product_id);

                if (! $product->is_active || ! $product->tracks_inventory) {
                    throw ValidationException::withMessages([
                        'received' => "Inventory tracking is unavailable for {$product->name}.",
                    ]);
                }

                $quantity = $line['quantity_milli_units'] / 1000;
                $product->stock_on_hand = ((int) round((float) $product->stock_on_hand * 1000)
                    + $line['quantity_milli_units']) / 1000;
                $product->purchase_price = $orderItem->unit_cost;
                $product->save();

                $orderItem->quantity_received = ((int) round((float) $orderItem->quantity_received * 1000)
                    + $line['quantity_milli_units']) / 1000;
                $orderItem->save();

                PurchaseReceiptItem::query()->create([
                    'purchase_receipt_id' => $receipt->id,
                    'purchase_order_item_id' => $orderItem->id,
                    'product_id' => $product->id,
                    'quantity' => $quantity,
                    'unit_cost' => $orderItem->unit_cost,
                ]);

                InventoryMovement::query()->create([
                    'product_id' => $product->id,
                    'movement_type' => 'purchase_receipt',
                    'quantity' => $quantity,
                    'unit_cost' => $orderItem->unit_cost,
                    'reference_type' => PurchaseReceipt::class,
                    'reference_id' => $receipt->id,
                    'performed_by' => $request->user()->id,
                    'notes' => 'Received for '.$lockedOrder->order_number.'.',
                ]);
            }

            $lockedOrder->status = $orderItems->every(
                fn (PurchaseOrderItem $item): bool => (float) $item->quantity_received >= (float) $item->quantity_ordered,
            ) ? 'received' : 'partially_received';
            $lockedOrder->save();

            ActivityLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'purchasing.receipt_recorded',
                'subject_type' => PurchaseReceipt::class,
                'subject_id' => $receipt->id,
                'details' => [
                    'receipt_number' => $receipt->receipt_number,
                    'purchase_order_id' => $lockedOrder->id,
                    'status' => $lockedOrder->status,
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return redirect()
            ->route('purchasing.orders.show', $purchaseOrder)
            ->with('status', 'Receipt recorded and inventory updated.');
    }
}
