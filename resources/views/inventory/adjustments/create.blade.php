@extends('layouts.app')

@section('title', 'New stock adjustment')

@section('content')
    <section class="warehouse-page">
        <nav class="warehouse-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('inventory.products.index') }}">Inventory</a><span aria-hidden="true">/</span><a href="{{ route('inventory.adjustments.index') }}">Stock Adjustments</a><span aria-hidden="true">/</span><span>New adjustment</span></nav>
        <section class="page-heading"><div><p class="eyebrow">INVENTORY · STOCK CONTROL</p><h1>New stock adjustment</h1><p>Increase or decrease a product's stock at a selected warehouse or the retail store.</p></div><a class="button button-secondary" href="{{ route('inventory.adjustments.index') }}">Back to adjustments</a></section>
        @if ($errors->any())<div class="notice notice-error" role="alert"><span class="notice-title">Please review the adjustment details.</span><span>{{ $errors->first() }}</span></div>@endif
        <section class="panel warehouse-form-panel">
            <form method="POST" action="{{ route('inventory.adjustments.store') }}" class="product-form warehouse-form">
                @csrf
                <div class="form-grid">
                    <label>Product
                        <select name="product_id" required>
                            <option value="">Choose product</option>
                            @foreach ($products as $product)
                                <option value="{{ $product->id }}" @selected((string) old('product_id', $selectedProductId) === (string) $product->id)>{{ $product->name }} · {{ $product->sku }} ({{ $product->unit->abbreviation }})</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Warehouse or store
                        <select name="location_id" required>
                            <option value="">Choose location</option>
                            @foreach ($locations as $location)
                                <option value="{{ $location->id }}" @selected((string) old('location_id', $selectedLocationId) === (string) $location->id)>{{ $location->code }} · {{ $location->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Adjustment type
                        <select name="direction" required>
                            <option value="increase" @selected(old('direction', 'increase') === 'increase')>Stock In</option>
                            <option value="decrease" @selected(old('direction') === 'decrease')>Stock Out</option>
                        </select>
                    </label>
                    <label>Quantity<input name="quantity" type="number" step="0.001" min="0.001" value="{{ old('quantity') }}" required></label>
                    <label class="warehouse-wide-field">Reason<textarea name="notes" rows="3" maxlength="1000" required placeholder="Explain why the stock is being adjusted">{{ old('notes') }}</textarea></label>
                </div>
                <p class="product-field-hint">Every adjustment updates the location balance and creates a movement history record. Stock cannot be reduced below zero.</p>
                <div class="warehouse-form-actions"><button class="button button-primary" type="submit">Save adjustment</button><a class="button button-secondary" href="{{ route('inventory.adjustments.index') }}">Cancel</a></div>
            </form>
        </section>
    </section>
@endsection
