@extends('layouts.app')

@section('title', 'Stock Adjustments')

@section('content')
    <section class="warehouse-page">
        <nav class="warehouse-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('inventory.products.index') }}">Inventory</a><span aria-hidden="true">/</span><span>Stock Adjustments</span></nav>
        <section class="page-heading"><div><p class="eyebrow">INVENTORY · CORRECTIONS</p><h1>Stock Adjustments</h1><p>Review every recorded quantity correction and its reason.</p></div><div class="page-heading-actions">@if (auth()->user()->hasPermission('inventory.adjust'))<a class="button button-primary" href="{{ route('inventory.adjustments.create') }}">＋ New adjustment</a>@endif<a class="button button-secondary" href="{{ route('inventory.warehouse-inventory.index') }}">Warehouse inventory</a></div></section>
        @if (session('status'))<div class="notice notice-success" role="status">{{ session('status') }}</div>@endif
        <section class="panel inventory-panel">
            <form class="inventory-filters warehouse-filters" method="GET" action="{{ route('inventory.adjustments.index') }}">
                <label class="search-control"><span aria-hidden="true">⌕</span><input type="search" name="search" value="{{ $search }}" placeholder="Search product or reason"></label>
                <select name="location_id" aria-label="Filter by location"><option value="">All locations</option>@foreach ($locations as $location)<option value="{{ $location->id }}" @selected($locationFilter === (string) $location->id)>{{ $location->code }} · {{ $location->name }}</option>@endforeach</select>
                <label class="warehouse-date-field">From<input type="date" name="from" value="{{ $fromDate }}"></label>
                <label class="warehouse-date-field">To<input type="date" name="to" value="{{ $toDate }}"></label>
                <button class="button button-secondary" type="submit">Apply filters</button>
                @if ($search !== '' || $locationFilter !== '' || $fromDate !== '' || $toDate !== '')<a class="filter-reset" href="{{ route('inventory.adjustments.index') }}">Reset</a>@endif
            </form>
            <div class="table-scroll"><table class="data-table warehouse-inventory-table">
                <thead><tr><th>Date</th><th>Product</th><th>Warehouse / store</th><th>Previous</th><th>Change</th><th>Resulting</th><th>Reason</th><th>Responsible user</th></tr></thead>
                <tbody>
                    @forelse ($adjustments as $adjustment)
                        @php($location = $adjustment->fromLocation ?? $adjustment->toLocation)
                        <tr><td>{{ $adjustment->created_at->format('M j, Y g:i A') }}</td><td><strong>{{ $adjustment->product->name }}</strong><small>{{ $adjustment->product->sku }}</small></td><td>{{ $location?->name ?? '—' }}</td><td>{{ $adjustment->previous_quantity === null ? '—' : number_format((float) $adjustment->previous_quantity, 3) }}</td><td>{{ number_format((float) $adjustment->quantity, 3) }} {{ $adjustment->product->unit->abbreviation }}</td><td>{{ $adjustment->resulting_quantity === null ? '—' : number_format((float) $adjustment->resulting_quantity, 3) }}</td><td>{{ $adjustment->notes }}</td><td>{{ $adjustment->performedBy?->name ?? 'Unknown' }}</td></tr>
                    @empty
                        <tr><td class="table-empty" colspan="8">No stock adjustments match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table></div>
            @if ($adjustments->hasPages())
                <nav class="pagination-wrap" aria-label="Adjustment pages">@if ($adjustments->onFirstPage())<span class="page-button is-muted">Previous</span>@else<a class="page-button" href="{{ $adjustments->previousPageUrl() }}">Previous</a>@endif<span class="page-count">Page {{ $adjustments->currentPage() }} of {{ $adjustments->lastPage() }}</span>@if ($adjustments->hasMorePages())<a class="page-button" href="{{ $adjustments->nextPageUrl() }}">Next</a>@else<span class="page-button is-muted">Next</span>@endif</nav>
            @endif
        </section>
    </section>
@endsection
