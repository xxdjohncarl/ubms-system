@extends('layouts.app')

@section('title', 'Finance reports')

@section('content')
    <div class="finance-page">
    <section class="page-heading">
        <div>
            <p class="eyebrow">FINANCE · REPORTING</p>
            <h1>Reports</h1>
            <p>Profit and loss from completed sales and approved expenses.</p>
        </div>
    </section>

    <form class="inventory-filters finance-period-filter" method="GET" action="{{ route('finance.reports') }}">
        @include('finance.partials.period-fields', ['period' => $period])
        <button class="button button-secondary" type="submit">Apply period</button>
    </form>

    <section class="panel inventory-panel">
        <div class="panel-heading finance-transactions-heading">
            <div>
                <span class="panel-kicker">PROFIT &amp; LOSS</span>
                <h2>{{ $period->from->format('M j, Y') }} – {{ $period->to->format('M j, Y') }}</h2>
                <p>Revenue excludes VAT. COGS uses historical product unit costs.</p>
            </div>
        </div>
        <div class="table-scroll">
            <table class="data-table finance-table finance-table--report">
                <thead><tr><th>Account</th><th class="finance-amount">Amount</th></tr></thead>
                <tbody>
                    <tr><td>Sales revenue · VAT excluded</td><td class="finance-amount">₱{{ number_format($summary['revenue'], 2) }}</td></tr>
                    <tr><td>Cost of goods sold</td><td class="finance-amount">₱{{ number_format($summary['cogs'], 2) }}</td></tr>
                    <tr><td><strong>Gross profit</strong></td><td class="finance-amount"><strong>₱{{ number_format($summary['gross_profit'], 2) }}</strong></td></tr>
                    <tr><td>Approved operating expenses</td><td class="finance-amount">₱{{ number_format($summary['operating_expenses'], 2) }}</td></tr>
                    <tr><td><strong>Net profit before untracked ledgers</strong></td><td class="finance-amount"><strong>₱{{ number_format($summary['net_profit'], 2) }}</strong></td></tr>
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel finance-cashflow-panel">
        <span class="panel-kicker">CASH FLOW</span>
        <h2>Coming soon</h2>
        <p>Cash flow requires an opening balance and recorded refund and supplier-payment transactions, which are not yet available.</p>
    </section>
    </div>
@endsection
