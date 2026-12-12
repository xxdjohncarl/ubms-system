@extends('layouts.app')

@section('title', $unit ? 'Edit unit' : 'Add unit')

@section('content')
    <section class="warehouse-page">
        <nav class="warehouse-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('inventory.products.index') }}">Inventory</a><span aria-hidden="true">/</span><a href="{{ route('inventory.units.index') }}">Units of Measurement</a><span aria-hidden="true">/</span><span>{{ $unit ? 'Edit' : 'Add' }}</span></nav>
        <section class="page-heading"><div><p class="eyebrow">INVENTORY · MEASUREMENT</p><h1>{{ $unit ? 'Edit unit' : 'Add unit' }}</h1><p>Maintain the units used by the shared product catalog.</p></div><a class="button button-secondary" href="{{ route('inventory.units.index') }}">Back to units</a></section>
        @if ($errors->any())<div class="notice notice-error" role="alert"><span class="notice-title">Please review the unit details.</span><span>{{ $errors->first() }}</span></div>@endif
        <section class="panel warehouse-form-panel">
            <form method="POST" action="{{ $unit ? route('inventory.units.update', $unit) : route('inventory.units.store') }}" class="product-form warehouse-form">
                @csrf
                @if ($unit) @method('PUT') @endif
                <div class="form-grid">
                    <label>Unit name<input name="name" value="{{ old('name', $unit?->name) }}" maxlength="255" required></label>
                    <label>Abbreviation<input name="abbreviation" value="{{ old('abbreviation', $unit?->abbreviation) }}" maxlength="20" required></label>
                </div>
                @if ($unit && $unit->products_count > 0)<p class="product-field-hint">This unit is used by {{ $unit->products_count }} product(s); its abbreviation cannot be changed.</p>@endif
                <div class="warehouse-form-actions"><button class="button button-primary" type="submit">{{ $unit ? 'Save changes' : 'Create unit' }}</button><a class="button button-secondary" href="{{ route('inventory.units.index') }}">Cancel</a></div>
            </form>
        </section>
    </section>
@endsection
