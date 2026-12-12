@extends('layouts.app')

@section('title', $expense ? 'Edit expense' : 'Record expense')

@section('content')
    <div class="finance-page">
    <section class="page-heading">
        <div>
            <p class="eyebrow">FINANCE · OPERATING COSTS</p>
            <h1>{{ $expense ? 'Edit expense' : 'Record expense' }}</h1>
            <p>Only approved expense records are included in profit calculations.</p>
        </div>
        <a class="button button-secondary" href="{{ route('finance.expenses') }}">← Expenses</a>
    </section>

    @if ($errors->any())
        <div class="notice notice-error" role="alert">
            <span class="notice-title">Please review the expense details.</span>
            <span>{{ $errors->first() }}</span>
        </div>
    @endif

    <section class="panel form-panel">
        <div class="panel-heading">
            <div><span class="panel-kicker">EXPENSE DETAILS</span><h2>{{ $expense ? $expense->expense_number : 'New expense' }}</h2></div>
        </div>
        <form method="POST" action="{{ $expense ? route('finance.expenses.update', $expense) : route('finance.expenses.store') }}" class="product-form">
            @csrf
            @if ($expense)
                @method('PUT')
            @endif
            <div class="form-grid">
                <label>Category
                    <input type="text" name="category" value="{{ old('category', $expense?->category) }}" maxlength="80" required>
                </label>
                <label>Amount
                    <input type="number" name="amount" value="{{ old('amount', $expense?->amount) }}" min="0.01" max="999999999999.99" step="0.01" required>
                </label>
                <label>Incurred on
                    <input type="date" name="incurred_on" value="{{ old('incurred_on', $expense?->incurred_on?->toDateString() ?? now(config('app.business_timezone'))->toDateString()) }}" required>
                </label>
                <label>Supplier <span class="optional">(optional)</span>
                    <input type="text" name="supplier_name" value="{{ old('supplier_name', $expense?->supplier_name) }}" maxlength="255">
                </label>
                <label class="settings-full-field">Description
                    <input type="text" name="description" value="{{ old('description', $expense?->description) }}" maxlength="255" required>
                </label>
            </div>
            <div class="inventory-actions">
                <button class="button button-primary" type="submit">{{ $expense ? 'Save changes' : 'Record expense' }}</button>
                <a class="button button-secondary" href="{{ route('finance.expenses') }}">Cancel</a>
            </div>
        </form>
    </section>
    </div>
@endsection
