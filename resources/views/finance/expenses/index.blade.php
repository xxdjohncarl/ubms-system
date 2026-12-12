@extends('layouts.app')

@section('title', 'Expenses')

@section('content')
    <div class="finance-page">
    <section class="page-heading">
        <div>
            <p class="eyebrow">FINANCE · OPERATING COSTS</p>
            <h1>Expenses</h1>
            <p>Approved expenses are included in Finance profit calculations.</p>
        </div>
        @if (auth()->user()->hasPermission('finance.manage'))
            <a class="button button-primary" href="{{ route('finance.expenses.create') }}">＋ Record expense</a>
        @endif
    </section>

    @if (session('status'))
        <div class="notice notice-success" role="status">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="notice notice-error" role="alert">{{ $errors->first() }}</div>
    @endif

    <section class="panel inventory-panel">
        <form class="inventory-filters" method="GET" action="{{ route('finance.expenses') }}">
            <label class="search-control">
                <span aria-hidden="true">⌕</span>
                <input type="search" name="search" value="{{ $search }}" placeholder="Search number, category, or description">
            </label>
            <select name="status" aria-label="Filter by expense status">
                @foreach (['all' => 'All statuses', 'approved' => 'Approved', 'voided' => 'Voided'] as $value => $label)
                    <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
                @endforeach
            </select>
            @include('finance.partials.period-fields', ['period' => $period])
            <button class="button button-secondary" type="submit">Apply filters</button>
        </form>

        <div class="table-scroll">
            <table class="data-table finance-table finance-table--wide">
                <thead><tr><th>Expense</th><th>Category / description</th><th>Supplier</th><th>Incurred</th><th class="finance-amount">Amount</th><th>Status</th><th>Actions</th></tr></thead>
                <tbody>
                    @forelse ($expenses as $expense)
                        <tr>
                            <td><strong>{{ $expense->expense_number }}</strong></td>
                            <td>{{ $expense->category }}<small>{{ $expense->description }}</small></td>
                            <td>{{ $expense->supplier_name ?? '—' }}</td>
                            <td>{{ $expense->incurred_on->format('M j, Y') }}</td>
                            <td class="finance-amount">₱{{ number_format((float) $expense->amount, 2) }}</td>
                            <td><span class="status-badge {{ $expense->status === 'approved' ? 'status-active' : 'status-inactive' }}">{{ str($expense->status)->title() }}</span></td>
                            <td>
                                @if (auth()->user()->hasPermission('finance.manage') && $expense->status === 'approved')
                                    <div class="inventory-actions">
                                        <a class="table-action" href="{{ route('finance.expenses.edit', $expense) }}">Edit</a>
                                        <form method="POST" action="{{ route('finance.expenses.destroy', $expense) }}" onsubmit="return confirm('Void this expense? It will remain in the audit history but no longer count toward expenses.')">
                                            @csrf
                                            @method('DELETE')
                                            <button class="table-action-danger" type="submit">Void</button>
                                        </form>
                                    </div>
                                @else
                                    <span>—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td class="table-empty" colspan="7">No expenses match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($expenses->hasPages())
            <nav class="pagination-wrap" aria-label="Expense pages">
                @if ($expenses->onFirstPage())
                    <span class="page-button is-muted">Previous</span>
                @else
                    <a class="page-button" href="{{ $expenses->previousPageUrl() }}">Previous</a>
                @endif
                <span class="page-count">Page {{ $expenses->currentPage() }} of {{ $expenses->lastPage() }}</span>
                @if ($expenses->hasMorePages())
                    <a class="page-button" href="{{ $expenses->nextPageUrl() }}">Next</a>
                @else
                    <span class="page-button is-muted">Next</span>
                @endif
            </nav>
        @endif
    </section>
    </div>
@endsection
