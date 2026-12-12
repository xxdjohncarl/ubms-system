@extends('layouts.app')

@section('title', $warehouse->name)

@section('content')
    <section class="warehouse-page">
        <nav class="warehouse-breadcrumb" aria-label="Breadcrumb">
            <a href="{{ route('inventory.products.index') }}">Inventory</a><span aria-hidden="true">/</span><a href="{{ route('inventory.warehouses.index') }}">Warehouses</a><span aria-hidden="true">/</span><span>{{ $warehouse->name }}</span>
        </nav>
        <section class="page-heading">
            <div><p class="eyebrow">WAREHOUSE · {{ $warehouse->code }}</p><h1>{{ $warehouse->name }}</h1><p>{{ $warehouse->address ?: 'Location not set' }}</p></div>
            <div class="page-heading-actions">
                <a class="button button-secondary" href="{{ route('inventory.warehouse-inventory.index', ['warehouse_id' => $warehouse->id]) }}">View inventory</a>
                @if (auth()->user()->hasPermission('inventory.manage'))
                    <a class="button button-primary" href="{{ route('inventory.warehouses.edit', $warehouse) }}">Edit warehouse</a>
                @endif
            </div>
        </section>
        @if (session('status'))
            <div class="notice notice-success" role="status">{{ session('status') }}</div>
        @endif
        @if ($errors->any())
            <div class="notice notice-error" role="alert"><span class="notice-title">The warehouse could not be deleted.</span><span>{{ $errors->first() }}</span></div>
        @endif
        <section class="warehouse-detail-grid">
            <article><span>Warehouse code</span><strong>{{ $warehouse->code }}</strong></article>
            <article><span>Assigned personnel</span><strong>{{ $warehouse->assignedTo?->name ?? 'Unassigned' }}</strong></article>
            <article><span>Products in stock</span><strong>{{ number_format($balances->total()) }}</strong></article>
            <article><span>Remarks</span><strong>{{ $warehouse->remarks ?: '—' }}</strong></article>
        </section>
        @if (auth()->user()->hasPermission('inventory.manage'))
            <form method="POST" action="{{ route('inventory.warehouses.destroy', $warehouse) }}" class="warehouse-delete-form" onsubmit="return confirm('Delete this warehouse? Locations with stock or transaction history cannot be deleted.')">
                @csrf
                @method('DELETE')
                <button class="table-action table-action-danger" type="submit">Delete warehouse</button>
            </form>
        @endif
        <section class="panel inventory-panel warehouse-table-panel">
            <div class="panel-heading"><div><span class="panel-kicker">CURRENT BALANCES</span><h2>Warehouse inventory</h2></div></div>
            <div class="table-scroll">
                <table class="data-table">
                    <thead><tr><th>Product code</th><th>Product</th><th>Category</th><th>Unit</th><th>Available stock</th><th>Reorder level</th><th>Action</th></tr></thead>
                    <tbody>
                        @forelse ($balances as $balance)
                            <tr>
                                <td>{{ $balance->product->sku }}</td><td><strong>{{ $balance->product->name }}</strong></td>
                                <td>{{ $balance->product->category?->name ?? 'Uncategorized' }}</td>
                                <td>{{ $balance->product->unit->abbreviation }}</td>
                                <td>{{ number_format((float) $balance->quantity, 3) }}</td>
                                <td>{{ number_format((float) $balance->product->reorder_level, 3) }}</td>
                                <td><a class="table-action" href="{{ route('inventory.products.show', $balance->product) }}">View product</a></td>
                            </tr>
                        @empty
                            <tr><td class="table-empty" colspan="7">No stock is currently recorded in this warehouse.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($balances->hasPages())
                <nav class="pagination-wrap" aria-label="Warehouse inventory pages">
                    @if ($balances->onFirstPage())<span class="page-button is-muted">Previous</span>@else<a class="page-button" href="{{ $balances->previousPageUrl() }}">Previous</a>@endif
                    <span class="page-count">Page {{ $balances->currentPage() }} of {{ $balances->lastPage() }}</span>
                    @if ($balances->hasMorePages())<a class="page-button" href="{{ $balances->nextPageUrl() }}">Next</a>@else<span class="page-button is-muted">Next</span>@endif
                </nav>
            @endif
        </section>
        <section class="panel warehouse-table-panel">
            <div class="panel-heading"><div><span class="panel-kicker">AUDIT TRAIL</span><h2>Recent stock movements</h2></div><a class="panel-link" href="{{ route('inventory.movements.index', ['location_id' => $warehouse->id]) }}">View all <span aria-hidden="true">→</span></a></div>
            <div class="table-scroll">
                <table class="data-table">
                    <thead><tr><th>Date</th><th>Product</th><th>Movement</th><th>Quantity</th><th>Responsible user</th></tr></thead>
                    <tbody>
                        @forelse ($movements as $movement)
                            <tr><td>{{ $movement->created_at->format('M j, Y g:i A') }}</td><td><strong>{{ $movement->product->name }}</strong><small>{{ $movement->product->sku }}</small></td><td>{{ str($movement->movement_type)->replace('_', ' ')->title() }}</td><td>{{ number_format((float) $movement->quantity, 3) }} {{ $movement->product->unit->abbreviation }}</td><td>{{ $movement->performedBy?->name ?? 'System' }}</td></tr>
                        @empty
                            <tr><td class="table-empty" colspan="5">No movements recorded for this warehouse.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </section>
@endsection
