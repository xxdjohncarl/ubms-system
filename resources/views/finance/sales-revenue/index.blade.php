@extends('layouts.app')

@section('title', 'Sales revenue')

@section('content')
    <div class="finance-page">
    <section class="page-heading">
        <div>
            <p class="eyebrow">FINANCE · SALES</p>
            <h1>Sales revenue</h1>
            <p>Completed sales and VAT-exclusive revenue from recorded transactions.</p>
        </div>
    </section>

    <section class="panel inventory-panel">
        <form class="inventory-filters" method="GET" action="{{ route('finance.sales-revenue') }}">
            <label class="search-control">
                <span aria-hidden="true">⌕</span>
                <input type="search" name="search" value="{{ $search }}" placeholder="Search sale or customer">
            </label>
            <select name="status" aria-label="Filter by sale status">
                @foreach (['completed' => 'Completed', 'voided' => 'Voided', 'all' => 'All statuses'] as $value => $label)
                    <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
                @endforeach
            </select>
            @include('finance.partials.period-fields', ['period' => $period])
            <button class="button button-secondary" type="submit">Apply filters</button>
        </form>

        <div class="table-scroll">
            <table class="data-table finance-table finance-table--wide">
                <thead><tr><th>Sale</th><th>Customer</th><th>Cashier</th><th>Completed</th><th class="finance-amount">Revenue · Ex VAT</th><th class="finance-amount">Total · Inc VAT</th><th>Status</th></tr></thead>
                <tbody>
                    @forelse ($sales as $sale)
                        <tr>
                            <td><strong>{{ $sale->sale_number }}</strong></td>
                            <td>{{ $sale->customer?->name ?? 'Walk-in customer' }}</td>
                            <td>{{ $sale->cashier->name }}</td>
                            <td>{{ $sale->completed_at?->setTimezone(config('app.business_timezone'))->format('M j, Y g:i A') ?? '—' }}</td>
                            <td class="finance-amount">₱{{ number_format((float) $sale->subtotal, 2) }}</td>
                            <td class="finance-amount">₱{{ number_format((float) $sale->total, 2) }}</td>
                            <td><span class="status-badge {{ $sale->status === 'completed' ? 'status-active' : 'status-inactive' }}">{{ str($sale->status)->title() }}</span></td>
                        </tr>
                    @empty
                        <tr><td class="table-empty" colspan="7">No sales match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($sales->hasPages())
            <nav class="pagination-wrap" aria-label="Sales revenue pages">
                @if ($sales->onFirstPage())
                    <span class="page-button is-muted">Previous</span>
                @else
                    <a class="page-button" href="{{ $sales->previousPageUrl() }}">Previous</a>
                @endif
                <span class="page-count">Page {{ $sales->currentPage() }} of {{ $sales->lastPage() }}</span>
                @if ($sales->hasMorePages())
                    <a class="page-button" href="{{ $sales->nextPageUrl() }}">Next</a>
                @else
                    <span class="page-button is-muted">Next</span>
                @endif
            </nav>
        @endif
    </section>
    </div>
@endsection
