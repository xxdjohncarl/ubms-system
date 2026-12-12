<?php

namespace App\Services\Hr;

class PayrollCalculationService
{
    private const SSS_SOURCE = 'https://www.sss.gov.ph/sss-contribution-table/';

    private const PHILHEALTH_SOURCE = 'https://www.philhealth.gov.ph/partners/employers/ContributionTable_v2.pdf';

    private const PAGIBIG_SOURCE = 'https://www.pagibigfund.gov.ph/document/pdf/circulars/HDMF%20Circular%20No%20460.pdf';

    private const BIR_SOURCE = 'https://bir-cdn.bir.gov.ph/local/pdf/RR%20No.%2011-2018.pdf';

    public function toCents(int|float|string $amount): int
    {
        return (int) round((float) $amount * 100, 0, PHP_ROUND_HALF_UP);
    }

    public function fromCents(int $amount): string
    {
        return number_format($amount / 100, 2, '.', '');
    }

    public function semiMonthlyBasicPay(int|float|string $monthlySalary, int $cutoff): int
    {
        $monthlySalaryCents = $this->toCents($monthlySalary);
        $firstCutoffCents = intdiv($monthlySalaryCents, 2);

        return $cutoff === 1 ? $firstCutoffCents : $monthlySalaryCents - $firstCutoffCents;
    }

    /**
     * @return array{gross_pay: int, deductions: int, net_pay: int}
     */
    public function totals(
        int $basicPay,
        int $overtimePay,
        int $holidayPay,
        int $allowances,
        int $serviceFees,
        int $manualDeductions,
        int $advanceRepayments,
        int $statutoryDeductions = 0,
    ): array {
        $grossPay = $basicPay + $overtimePay + $holidayPay + $allowances + $serviceFees;
        $deductions = $manualDeductions + $advanceRepayments + $statutoryDeductions;

        return [
            'gross_pay' => $grossPay,
            'deductions' => $deductions,
            'net_pay' => $grossPay - $deductions,
        ];
    }

    /**
     * @return array{
     *     employee_deductions: array{sss: int, philhealth: int, pagibig: int, withholding_tax: int},
     *     employer_contributions: array{sss: int, sss_ec: int, philhealth: int, pagibig: int},
     *     taxable_compensation: int,
     *     calculation_data: array<string, array<string, int|string>>
     * }
     */
    public function statutoryForSemiMonthlyPay(int $monthlySalaryCents, int $grossPayCents, int $cutoff): array
    {
        $this->validateCutoff($cutoff);

        $monthlySalaryCents = max(0, $monthlySalaryCents);
        $sssSalaryCreditCents = min(
            3_500_000,
            max(500_000, intdiv($monthlySalaryCents + 25_000, 50_000) * 50_000),
        );
        $sssEmployeeMonthlyCents = $this->percentage($sssSalaryCreditCents, 5);
        $sssEmployerMonthlyCents = $this->percentage($sssSalaryCreditCents, 10);
        $sssEcMonthlyCents = $sssSalaryCreditCents > 1_500_000 ? 3_000 : 1_000;

        $philHealthBaseCents = min(10_000_000, max(1_000_000, $monthlySalaryCents));
        $philHealthPremiumCents = $this->percentage($philHealthBaseCents, 5);
        $philHealthEmployeeMonthlyCents = intdiv($philHealthPremiumCents, 2);
        $philHealthEmployerMonthlyCents = $philHealthPremiumCents - $philHealthEmployeeMonthlyCents;

        $pagibigBaseCents = min(1_000_000, $monthlySalaryCents);
        $pagibigEmployeeRate = $monthlySalaryCents <= 150_000 ? 1 : 2;
        $pagibigEmployeeMonthlyCents = $this->percentage($pagibigBaseCents, $pagibigEmployeeRate);
        $pagibigEmployerMonthlyCents = $this->percentage($pagibigBaseCents, 2);

        $employeeDeductions = [
            'sss' => $this->semiMonthlyAmount($sssEmployeeMonthlyCents, $cutoff),
            'philhealth' => $this->semiMonthlyAmount($philHealthEmployeeMonthlyCents, $cutoff),
            'pagibig' => $this->semiMonthlyAmount($pagibigEmployeeMonthlyCents, $cutoff),
        ];
        $taxableCompensationCents = max(0, $grossPayCents - array_sum($employeeDeductions));
        $withholdingTaxCents = $this->semiMonthlyWithholdingTax($taxableCompensationCents);
        $employeeDeductions['withholding_tax'] = $withholdingTaxCents;

        return [
            'employee_deductions' => $employeeDeductions,
            'employer_contributions' => [
                'sss' => $this->semiMonthlyAmount($sssEmployerMonthlyCents, $cutoff),
                'sss_ec' => $this->semiMonthlyAmount($sssEcMonthlyCents, $cutoff),
                'philhealth' => $this->semiMonthlyAmount($philHealthEmployerMonthlyCents, $cutoff),
                'pagibig' => $this->semiMonthlyAmount($pagibigEmployerMonthlyCents, $cutoff),
            ],
            'taxable_compensation' => $taxableCompensationCents,
            'calculation_data' => [
                'sss' => [
                    'monthly_salary' => $this->fromCents($monthlySalaryCents),
                    'monthly_salary_credit' => $this->fromCents($sssSalaryCreditCents),
                    'employee_rate_percent' => 5,
                    'employer_rate_percent' => 10,
                    'monthly_ec_contribution' => $this->fromCents($sssEcMonthlyCents),
                    'cutoff' => $cutoff,
                    'effective_from' => '2025-01-01',
                    'source' => self::SSS_SOURCE,
                ],
                'philhealth' => [
                    'monthly_salary_base' => $this->fromCents($philHealthBaseCents),
                    'monthly_premium' => $this->fromCents($philHealthPremiumCents),
                    'rate_percent' => 5,
                    'employee_monthly_share' => $this->fromCents($philHealthEmployeeMonthlyCents),
                    'employer_monthly_share' => $this->fromCents($philHealthEmployerMonthlyCents),
                    'cutoff' => $cutoff,
                    'source' => self::PHILHEALTH_SOURCE,
                ],
                'pagibig' => [
                    'monthly_salary_base' => $this->fromCents($pagibigBaseCents),
                    'employee_rate_percent' => $pagibigEmployeeRate,
                    'employer_rate_percent' => 2,
                    'employee_monthly_share' => $this->fromCents($pagibigEmployeeMonthlyCents),
                    'employer_monthly_share' => $this->fromCents($pagibigEmployerMonthlyCents),
                    'cutoff' => $cutoff,
                    'effective_from' => '2024-02-01',
                    'source' => self::PAGIBIG_SOURCE,
                ],
                'withholding_tax' => [
                    'taxable_compensation' => $this->fromCents($taxableCompensationCents),
                    'annualized_compensation' => $this->fromCents($taxableCompensationCents * 24),
                    'pay_periods_per_year' => 24,
                    'cutoff' => $cutoff,
                    'source' => self::BIR_SOURCE,
                ],
            ],
        ];
    }

    private function semiMonthlyWithholdingTax(int $taxableCompensationCents): int
    {
        $annualizedCompensationCents = $taxableCompensationCents * 24;
        $annualTaxCents = match (true) {
            $annualizedCompensationCents <= 25_000_000 => 0,
            $annualizedCompensationCents <= 40_000_000 => $this->percentage($annualizedCompensationCents - 25_000_000, 15),
            $annualizedCompensationCents <= 80_000_000 => 2_250_000 + $this->percentage($annualizedCompensationCents - 40_000_000, 20),
            $annualizedCompensationCents <= 200_000_000 => 10_250_000 + $this->percentage($annualizedCompensationCents - 80_000_000, 25),
            $annualizedCompensationCents <= 800_000_000 => 40_250_000 + $this->percentage($annualizedCompensationCents - 200_000_000, 30),
            default => 220_250_000 + $this->percentage($annualizedCompensationCents - 800_000_000, 35),
        };

        return intdiv($annualTaxCents + 12, 24);
    }

    private function percentage(int $amountCents, int $ratePercent): int
    {
        return intdiv(($amountCents * $ratePercent) + 50, 100);
    }

    private function semiMonthlyAmount(int $monthlyAmountCents, int $cutoff): int
    {
        $this->validateCutoff($cutoff);

        $firstCutoffCents = intdiv($monthlyAmountCents, 2);

        return $cutoff === 1 ? $firstCutoffCents : $monthlyAmountCents - $firstCutoffCents;
    }

    private function validateCutoff(int $cutoff): void
    {
        if (! in_array($cutoff, [1, 2], true)) {
            throw new \InvalidArgumentException('A semi-monthly payroll cutoff must be 1 or 2.');
        }
    }
}
