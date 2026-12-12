<?php

namespace App\Services\Inventory;

use Illuminate\Validation\ValidationException;

class QuantityPrecision
{
    public function assertValid(string $unitAbbreviation, string|int|float $quantity, string $attribute): void
    {
        if (strtolower($unitAbbreviation) === 'm') {
            return;
        }

        $fraction = explode('.', (string) $quantity, 2)[1] ?? '';

        if (trim($fraction, '0') !== '') {
            throw ValidationException::withMessages([
                $attribute => 'Quantities for this unit must be whole numbers.',
            ]);
        }
    }
}
