@extends('layouts.app')

@section('title', 'Stock Movement History')

@section('content')
    <section class="warehouse-page">
        <nav class="warehouse-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('inventory.products.index') }}">Inventory</a><span aria-hidden="true">/</span><span>Stock Movement History</span></nav>
        <section class="page-heading"><div><p class="eyebrow">INVENTORY · AUDIT TRAIL</p><h1>Stock Movement History</h1><p>Trace receipts, transfers, adjustments, sales, and service usage back to their records.</p></div><a class="button button-secondary" href="{{ route('inventory.warehouses.index') }}">Warehouse overview</a></section>
        <section class="panel inventory-panel">
            <form class="inventory-filters warehouse-filters" method="GET" action="{{ route('inventory.movements.index') }}">
                <label class="search-control"><span aria-hidden="true">⌕</span><input type="search" name="search" value="{{ $search }}" placeholder="Search product or reference"></label>
                <select name="location_id" aria-label="Filter by location"><option value="">All locations</option>@foreach ($locations as $location)<option value="{{ $location->id }}" @selected($locationFilter === (string) $location->id)>{{ $location->code }} · {{ $location->name }}</option>@endforeach</select>
                <select name="movement_type" aria-label="Filter by movement type"><option value="">All movement types</option>@foreach ($movementTypes as $movementType)<option value="{{ $movementType }}" @selected($movementTypeFilter === $movementType)>{{ str($movementType)->replace('_', ' ')->title() }}</option>@endforeach</select>
                <label class="warehouse-date-field">From<input type="date" name="from" value="{{ $fromDate }}"></label>
                <label class="warehouse-date-field">To<input type="date" name="to" value="{{ $toDate }}"></label>
                <button class="button button-secondary" type="submit">Apply filters</button>
                @if ($search !== '' || $locationFilter !== '' || $movementTypeFilter !== '' || $fromDate !== '' || $toDate !== '')<a class="filter-reset" href="{{ route('inventory.movements.index') }}">Reset</a>@endif
            </form>
            <div class="table-scroll"><table class="data-table warehouse-inventory-table">
                <thead><tr><th>Reference</th><th>Date</th><th>Product</th><th>Movement type</th><th>Source</th><th>Destination</th><th>Quantity</th><th>Responsible user</th></tr></thead>
                <tbody>
                    @forelse ($movements as $movement)
                        @php($reference = $movement->reference)
                        <tr>
                            <td>
                                @if ($reference instanceof \App\Models\StockTransfer)
                                    <a class="table-action" href="{{ route('inventory.transfers.show', $reference) }}">{{ $reference->transfer_number }}</a>
                                @elseif ($reference instanceof \App\Models\PurchaseReceipt)
                                    <a class="table-action" href="{{ route('purchasing.orders.show', $reference->purchase_order_id) }}">{{ $reference->receipt_number }}</a>
                                @elseif ($reference instanceof \App\Models\Sale)
                                    <a class="table-action" href="{{ route('sales.show', $reference) }}">{{ $reference->sale_number }}</a>
                                @else
                                    <span>{{ $movement->reference_type ? class_basename($movement->reference_type).' #'.$movement->reference_id : 'Movement #'.$movement->id }}</span>
                                @endif
                            </td>
                            <td>{{ $movement->created_at->format('M j, Y g:i A') }}</td><td><strong>{{ $movement->product->name }}</strong><small>{{ $movement->product->sku }}</small></td><td>{{ str($movement->movement_type)->replace('_', ' ')->title() }}</td><td>{{ $movement->fromLocation?->name ?? '—' }}</td><td>{{ $movement->toLocation?->name ?? '—' }}</td><td>{{ number_format((float) $movement->quantity, 3) }} {{ $movement->product->unit->abbreviation }}</td><td>{{ $movement->performedBy?->name ?? 'System' }}</td>
                        </tr>
                    @empty
                        <tr><td class="table-empty" colspan="8">No stock movements match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table></div>
            @if ($movements->hasPages())
                <nav class="pagination-wrap" aria-label="Movement pages">@if ($movements->onFirstPage())<span class="page-button is-muted">Previous</span>@else<a class="page-button" href="{{ $movements->previousPageUrl() }}">Previous</a>@endif<span class="page-count">Page {{ $movements->currentPage() }} of {{ $movements->lastPage() }}</span>@if ($movements->hasMorePages())<a class="page-button" href="{{ $movements->nextPageUrl() }}">Next</a>@else<span class="page-button is-muted">Next</span>@endif</nav>
            @endif
        </section>
    </section>
@endsection
