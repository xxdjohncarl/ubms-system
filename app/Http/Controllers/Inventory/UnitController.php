<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Unit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class UnitController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $search = trim($filters['search'] ?? '');

        return view('inventory.references.units', [
            'units' => Unit::query()
                ->withCount('products')
                ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $query) use ($search): void {
                    $query->where('name', 'like', '%'.$search.'%')
                        ->orWhere('abbreviation', 'like', '%'.$search.'%');
                }))
                ->orderBy('name')
                ->paginate(15)
                ->withQueryString(),
            'search' => $search,
        ]);
    }

    public function create(): View
    {
        return view('inventory.references.units-form', ['unit' => null]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('units', 'name')],
            'abbreviation' => ['required', 'string', 'max:20', Rule::unique('units', 'abbreviation')],
        ]);
        $unit = Unit::query()->create($validated);

        return redirect()
            ->route('inventory.units.index')
            ->with('status', "{$unit->name} unit created.");
    }

    public function edit(Unit $unit): View
    {
        $unit->loadCount('products');

        return view('inventory.references.units-form', ['unit' => $unit]);
    }

    public function update(Request $request, Unit $unit): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('units', 'name')->ignore($unit)],
            'abbreviation' => ['required', 'string', 'max:20', Rule::unique('units', 'abbreviation')->ignore($unit)],
        ]);

        if ($unit->products()->exists() && $validated['abbreviation'] !== $unit->abbreviation) {
            throw ValidationException::withMessages([
                'abbreviation' => 'The abbreviation cannot change while products use this unit.',
            ]);
        }

        $unit->update($validated);

        return redirect()
            ->route('inventory.units.index')
            ->with('status', "{$unit->name} unit updated.");
    }
}
