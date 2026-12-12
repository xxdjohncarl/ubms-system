@extends('layouts.app')

@section('title', 'Stock Transfers')

@section('content')
    <section class="warehouse-page">
        <nav class="warehouse-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('inventory.products.index') }}">Inventory</a><span aria-hidden="true">/</span><span>Stock Transfers</span></nav>
        <section class="page-heading"><div><p class="eyebrow">INVENTORY · LOCATION TRANSFERS</p><h1>Stock Transfers</h1><p>Track requested, approved, dispatched, and received stock transfers.</p></div>@if (auth()->user()->hasPermission('inventory.manage'))<a class="button button-primary" href="{{ route('inventory.transfers.create') }}">＋ New transfer</a>@endif</section>
        @if (session('status'))<div class="notice notice-success" role="status">{{ session('status') }}</div>@endif
        <section class="panel inventory-panel">
            <form class="inventory-filters warehouse-filters" method="GET" action="{{ route('inventory.transfers.index') }}">
                <label class="search-control"><span aria-hidden="true">⌕</span><input type="search" name="search" value="{{ $search }}" placeholder="Search transfer reference"></label>
                <select name="status" aria-label="Filter by transfer status">
                    @foreach (['all' => 'All statuses', 'pending' => 'Pending', 'approved' => 'Approved', 'in_transit' => 'In transit', 'received' => 'Received', 'completed' => 'Completed', 'cancelled' => 'Cancelled'] as $value => $label)
                        <option value="{{ $value }}" @selected($statusFilter === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <button class="button button-secondary" type="submit">Apply filters</button>
                @if ($search !== '' || $statusFilter !== 'all')<a class="filter-reset" href="{{ route('inventory.transfers.index') }}">Reset</a>@endif
            </form>
            <div class="table-scroll"><table class="data-table">
                <thead><tr><th>Reference</th><th>Date</th><th>Source</th><th>Destination</th><th>Products</th><th>Requested by</th><th>Status</th><th>Action</th></tr></thead>
                <tbody>
                    @forelse ($transfers as $transfer)
                        <tr><td><strong>{{ $transfer->transfer_number }}</strong></td><td>{{ $transfer->transfer_date->format('M j, Y') }}</td><td>{{ $transfer->source->name }}</td><td>{{ $transfer->destination->name }}</td><td>{{ number_format($transfer->items_count) }}</td><td>{{ $transfer->requestedBy?->name ?? 'Unknown' }}</td><td><span class="status-badge {{ in_array($transfer->status, ['completed', 'received'], true) ? 'status-active' : ($transfer->status === 'cancelled' ? 'status-inactive' : 'status-pending') }}">{{ str($transfer->status)->replace('_', ' ')->title() }}</span></td><td><a class="table-action" href="{{ route('inventory.transfers.show', $transfer) }}">Open</a></td></tr>
                    @empty
                        <tr><td class="table-empty" colspan="8">No transfers match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table></div>
            @if ($transfers->hasPages())
                <nav class="pagination-wrap" aria-label="Transfer pages">
                    @if ($transfers->onFirstPage())<span class="page-button is-muted">Previous</span>@else<a class="page-button" href="{{ $transfers->previousPageUrl() }}">Previous</a>@endif
                    <span class="page-count">Page {{ $transfers->currentPage() }} of {{ $transfers->lastPage() }}</span>
                    @if ($transfers->hasMorePages())<a class="page-button" href="{{ $transfers->nextPageUrl() }}">Next</a>@else<span class="page-button is-muted">Next</span>@endif
                </nav>
            @endif
        </section>
    </section>
@endsection
