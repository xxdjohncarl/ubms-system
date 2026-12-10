<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\ServiceJob;
use App\Models\ServiceJobUpdate;
use App\Models\ServicePartUsed;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ServiceJobBillingService
{
    public function __construct(private VatCalculator $vatCalculator) {}

    public function estimateTotal(ServiceJob $serviceJob): float
    {
        $serviceJob->loadMissing('partsUsed.product');
        $totalCents = (int) round((float) $serviceJob->service_price * 100);

        foreach ($serviceJob->partsUsed as $part) {
            $totalCents += $this->lineTotalCents(
                (int) round((float) $part->quantity * 1000),
                (int) round((float) $part->product->selling_price * 100),
            );
        }

        return $totalCents / 100;
    }

    public function bill(
        ServiceJob $serviceJob,
        string $paymentMethod,
        string|int|float $amountTendered,
        ?string $referenceNumber,
        User $cashier,
        string $ipAddress,
        ?string $userAgent,
    ): Sale {
        return DB::transaction(function () use (
            $serviceJob,
            $paymentMethod,
            $amountTendered,
            $referenceNumber,
            $cashier,
            $ipAddress,
            $userAgent,
        ): Sale {
            $job = ServiceJob::query()->lockForUpdate()->findOrFail($serviceJob->id);

            if ($job->status !== 'completed' || $job->sale_id !== null || $job->payment_status === 'paid') {
                throw ValidationException::withMessages([
                    'billing' => 'Only completed, unpaid service jobs can be billed.',
                ]);
            }

            $parts = ServicePartUsed::query()
                ->where('service_job_id', $job->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $products = Product::query()
                ->whereKey($parts->pluck('product_id')->unique())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($products->count() !== $parts->pluck('product_id')->unique()->count()) {
                throw ValidationException::withMessages([
                    'billing' => 'A part on this service job is no longer available for billing.',
                ]);
            }

            /** @var list<array{item_type: string, service_id: int|null, product_id: int|null, description: string, quantity_milli_units: int, unit_price_cents: int, unit_cost_cents: int, line_total_cents: int}> $lineItems */
            $lineItems = [];
            $servicePriceCents = (int) round((float) $job->service_price * 100);
            $grossTotalCents = 0;

            if ($servicePriceCents > 0) {
                $lineItems[] = [
                    'item_type' => 'service',
                    'service_id' => $job->service_id,
                    'product_id' => null,
                    'description' => 'Service fee - '.$job->job_number,
                    'quantity_milli_units' => 1000,
                    'unit_price_cents' => $servicePriceCents,
                    'unit_cost_cents' => 0,
                    'line_total_cents' => $servicePriceCents,
                ];
                $grossTotalCents += $servicePriceCents;
            }

            foreach ($parts as $part) {
                $product = $products->get($part->product_id);
                $unitPriceCents = (int) round((float) $product->selling_price * 100);
                $unitCostCents = (int) round((float) $part->unit_cost * 100);
                $quantityMilliUnits = (int) round((float) $part->quantity * 1000);
                $lineTotalCents = $this->lineTotalCents($quantityMilliUnits, $unitPriceCents);

                $lineItems[] = [
                    'item_type' => 'product',
                    'service_id' => null,
                    'product_id' => $product->id,
                    'description' => $product->name,
                    'quantity_milli_units' => $quantityMilliUnits,
                    'unit_price_cents' => $unitPriceCents,
                    'unit_cost_cents' => $unitCostCents,
                    'line_total_cents' => $lineTotalCents,
                ];
                $grossTotalCents += $lineTotalCents;
            }

            if ($grossTotalCents === 0) {
                throw ValidationException::withMessages([
                    'billing' => 'The service job must have a positive billable total.',
                ]);
            }

            ['subtotal_cents' => $subtotalCents, 'tax_cents' => $taxCents] = $this->vatCalculator->splitInclusiveAmount($grossTotalCents);
            $tenderedCents = (int) round((float) $amountTendered * 100);
            $isCashPayment = $paymentMethod === 'cash';

            if ($tenderedCents < $grossTotalCents) {
                throw ValidationException::withMessages([
                    'amount_tendered' => 'The amount tendered must cover the service job total.',
                ]);
            }

            if (! $isCashPayment && $tenderedCents !== $grossTotalCents) {
                throw ValidationException::withMessages([
                    'amount_tendered' => 'Non-cash payments must match the service job total exactly.',
                ]);
            }

            $sale = Sale::query()->create([
                'sale_number' => 'PENDING-'.Str::ulid(),
                'customer_id' => $job->customer_id,
                'cashier_id' => $cashier->id,
                'status' => 'completed',
                'subtotal' => $subtotalCents / 100,
                'discount_amount' => 0,
                'tax_amount' => $taxCents / 100,
                'total' => $grossTotalCents / 100,
                'tendered_amount' => $tenderedCents / 100,
                'change_amount' => ($isCashPayment ? $tenderedCents - $grossTotalCents : 0) / 100,
                'payment_status' => 'paid',
                'completed_at' => now(),
            ]);
            $sale->sale_number = 'SVC-'.now()->format('Ymd').'-'.str_pad((string) $sale->id, 8, '0', STR_PAD_LEFT);
            $sale->save();

            foreach ($lineItems as $lineItem) {
                SaleItem::query()->create([
                    'sale_id' => $sale->id,
                    'item_type' => $lineItem['item_type'],
                    'service_id' => $lineItem['service_id'],
                    'product_id' => $lineItem['product_id'],
                    'description' => $lineItem['description'],
                    'quantity' => $lineItem['quantity_milli_units'] / 1000,
                    'unit_price' => $lineItem['unit_price_cents'] / 100,
                    'unit_cost' => $lineItem['unit_cost_cents'] / 100,
                    'discount_amount' => 0,
                    'line_total' => $lineItem['line_total_cents'] / 100,
                ]);
            }

            Payment::query()->create([
                'sale_id' => $sale->id,
                'method' => $paymentMethod,
                'amount' => $grossTotalCents / 100,
                'reference_number' => $referenceNumber,
                'status' => 'completed',
                'received_by' => $cashier->id,
                'paid_at' => now(),
            ]);

            $job->sale_id = $sale->id;
            $job->payment_status = 'paid';
            $job->status = 'released';
            $job->released_at = now();
            $job->save();

            ServiceJobUpdate::query()->create([
                'service_job_id' => $job->id,
                'user_id' => $cashier->id,
                'status' => 'released',
                'notes' => 'Full payment received and device released on '.$sale->sale_number.'.',
                'metadata' => ['sale_id' => $sale->id],
            ]);

            ActivityLog::query()->create([
                'user_id' => $cashier->id,
                'action' => 'sales.completed',
                'subject_type' => Sale::class,
                'subject_id' => $sale->id,
                'details' => [
                    'sale_number' => $sale->sale_number,
                    'total' => $sale->total,
                    'payment_method' => $paymentMethod,
                ],
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
            ]);

            ActivityLog::query()->create([
                'user_id' => $cashier->id,
                'action' => 'services.job_billed',
                'subject_type' => ServiceJob::class,
                'subject_id' => $job->id,
                'details' => [
                    'sale_id' => $sale->id,
                    'sale_number' => $sale->sale_number,
                    'total' => $sale->total,
                    'payment_method' => $paymentMethod,
                ],
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
            ]);

            return $sale;
        });
    }

    private function lineTotalCents(int $quantityMilliUnits, int $unitPriceCents): int
    {
        return (int) round($quantityMilliUnits * $unitPriceCents / 1000);
    }
}
