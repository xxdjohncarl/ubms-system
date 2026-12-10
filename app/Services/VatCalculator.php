<?php

namespace App\Services;

class VatCalculator
{
    public const RATE_PERCENT = 12;

    /**
     * @return array{subtotal_cents: int, tax_cents: int}
     */
    public function splitInclusiveAmount(int $grossCents): array
    {
        $denominator = 100 + self::RATE_PERCENT;
        $taxCents = intdiv(
            ($grossCents * self::RATE_PERCENT) + intdiv($denominator, 2),
            $denominator,
        );

        return [
            'subtotal_cents' => $grossCents - $taxCents,
            'tax_cents' => $taxCents,
        ];
    }
}
