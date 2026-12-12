@extends('layouts.app')

@section('title', $warehouse ? 'Edit warehouse' : 'Add warehouse')

@section('content')
    <section class="warehouse-page">
        <nav class="warehouse-breadcrumb" aria-label="Breadcrumb">
            <a href="{{ route('inventory.products.index') }}">Inventory</a><span aria-hidden="true">/</span><a href="{{ route('inventory.warehouses.index') }}">Warehouses</a><span aria-hidden="true">/</span><span>{{ $warehouse ? 'Edit' : 'Add' }}</span>
        </nav>
        <section class="page-heading">
            <div><p class="eyebrow">INVENTORY · WAREHOUSE SETUP</p><h1>{{ $warehouse ? 'Edit warehouse' : 'Add warehouse' }}</h1><p>Warehouse codes are generated automatically and cannot be duplicated.</p></div>
            <a class="button button-secondary" href="{{ $warehouse ? route('inventory.warehouses.show', $warehouse) : route('inventory.warehouses.index') }}">Back</a>
        </section>
        @if ($errors->any())
            <div class="notice notice-error" role="alert"><span class="notice-title">Please review the warehouse details.</span><span>{{ $errors->first() }}</span></div>
        @endif
        <section class="panel warehouse-form-panel">
            <form method="POST" action="{{ $warehouse ? route('inventory.warehouses.update', $warehouse) : route('inventory.warehouses.store') }}" class="product-form warehouse-form">
                @csrf
                @if ($warehouse)
                    @method('PUT')
                    <div class="warehouse-code-readonly"><span>Warehouse code</span><strong>{{ $warehouse->code }}</strong></div>
                @endif
                <div class="form-grid">
                    <label>Warehouse name<input name="name" value="{{ old('name', $warehouse?->name) }}" maxlength="255" required></label>
                    <label>Address or location<input name="address" value="{{ old('address', $warehouse?->address) }}" maxlength="500" placeholder="Street, city, or branch location"></label>
                    <label>Assigned personnel <span class="optional">(optional)</span>
                        <select name="assigned_to">
                            <option value="">Unassigned</option>
                            @foreach ($personnel as $person)
                                <option value="{{ $person->id }}" @selected((string) old('assigned_to', $warehouse?->assigned_to) === (string) $person->id)>{{ $person->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="warehouse-wide-field">Remarks <span class="optional">(optional)</span><textarea name="remarks" rows="4" maxlength="2000">{{ old('remarks', $warehouse?->remarks) }}</textarea></label>
                </div>
                <div class="warehouse-form-actions"><button class="button button-primary" type="submit">{{ $warehouse ? 'Save changes' : 'Create warehouse' }}</button><a class="button button-secondary" href="{{ $warehouse ? route('inventory.warehouses.show', $warehouse) : route('inventory.warehouses.index') }}">Cancel</a></div>
            </form>
        </section>
    </section>
@endsection
