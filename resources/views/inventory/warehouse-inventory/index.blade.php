@extends('layouts.app')

@section('title', 'Warehouse Inventory')

@section('content')
    <section class="warehouse-page">
        <nav class="warehouse-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('inventory.products.index') }}">Inventory</a><span aria-hidden="true">/</span><a href="{{ route('inventory.warehouses.index') }}">Warehouses</a><span aria-hidden="true">/</span><span>Warehouse Inventory</span></nav>
        <section class="page-heading">
            <div><p class="eyebrow">INVENTORY · STOCK BY LOCATION</p><h1>Warehouse Inventory</h1><p>View each product's separate balance across registered warehouses.</p></div>
            <a class="button button-secondary" href="{{ route('inventory.warehouses.index') }}">Warehouse overview</a>
        </section>
        <section class="panel inventory-panel warehouse-inventory-panel">
            <form class="inventory-filters warehouse-filters" method="GET" action="{{ route('inventory.warehouse-inventory.index') }}">
                <label class="search-control"><span aria-hidden="true">⌕</span><input type="search" name="search" value="{{ $search }}" placeholder="Search product name or code"></label>
                <select name="warehouse_id" aria-label="Filter by warehouse">
                    <option value="">All warehouses</option>
                    @foreach ($warehouses as $warehouse)
                        <option value="{{ $warehouse->id }}" @selected($warehouseFilter === (string) $warehouse->id)>{{ $warehouse->code }} · {{ $warehouse->name }}</option>
                    @endforeach
                </select>
                <select name="category_id" aria-label="Filter by category">
                    <option value="">All categories</option>
                    @foreach ($categories as $category)
                        <option value="{{ $category->id }}" @selected($categoryFilter === (string) $category->id)>{{ $category->name }}</option>
                    @endforeach
                </select>
                <select name="stock" aria-label="Filter by stock status">
                    <option value="all" @selected($stockFilter === 'all')>All stock statuses</option>
                    <option value="low" @selected($stockFilter === 'low')>Low stock</option>
                    <option value="out" @selected($stockFilter === 'out')>Out of stock</option>
                </select>
                <button class="button button-secondary" type="submit">Apply filters</button>
                @if ($search !== '' || $warehouseFilter !== '' || $categoryFilter !== '' || $stockFilter !== 'all')
                    <a class="filter-reset" href="{{ route('inventory.warehouse-inventory.index') }}">Reset</a>
                @endif
            </form>
            <div class="table-scroll">
                <table class="data-table warehouse-inventory-table">
                    <thead>
                        <tr><th>Product code</th><th>Product name</th><th>Unit</th>
                            @foreach ($locations as $location)<th>{{ $location->name }}</th>@endforeach
                            <th>Total stock</th><th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($products as $product)
                            @php($balancesByLocation = $product->inventoryBalances->keyBy('location_id'))
                            @php($productTotal = 0)
                            <tr>
                                <td>{{ $product->sku }}</td><td><strong>{{ $product->name }}</strong><small>{{ $product->category?->name ?? 'Uncategorized' }}</small></td><td>{{ $product->unit->abbreviation }}</td>
                                @foreach ($locations as $location)
                                    @php($quantity = (float) ($balancesByLocation->get($location->id)?->quantity ?? 0))
                                    @php($productTotal += $quantity)
                                    <td>{{ number_format($quantity, 3) }}</td>
                                @endforeach
                                <td><strong>{{ number_format($productTotal, 3) }} {{ $product->unit->abbreviation }}</strong></td>
                                <td><a class="table-action" href="{{ route('inventory.products.show', $product) }}">View product</a></td>
                            </tr>
                        @empty
                            <tr><td class="table-empty" colspan="{{ $locations->count() + 5 }}">No inventory records match these filters.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($products->hasPages())
                <nav class="pagination-wrap" aria-label="Warehouse inventory pages">
                    @if ($products->onFirstPage())<span class="page-button is-muted">Previous</span>@else<a class="page-button" href="{{ $products->previousPageUrl() }}">Previous</a>@endif
                    <span class="page-count">Page {{ $products->currentPage() }} of {{ $products->lastPage() }}</span>
                    @if ($products->hasMorePages())<a class="page-button" href="{{ $products->nextPageUrl() }}">Next</a>@else<span class="page-button is-muted">Next</span>@endif
                </nav>
            @endif
        </section>
    </section>
@endsection
