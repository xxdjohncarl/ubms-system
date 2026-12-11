<?php

namespace App\Services\Analytics;

class SalesForecastService
{
    public const HISTORY_DAYS = 28;

    public const FORECAST_DAYS = 7;

    public const BACKTEST_DAYS = 84;

    public const MIN_ACTIVE_SALES_DAYS = 7;

    private const MIN_BACKTEST_WINDOWS = 4;

    private const MOVING_AVERAGE = '28-day moving average';

    private const PREVIOUS_WEEK = 'Previous-week baseline';

    private const WEIGHTED_AVERAGE = 'Weighted four-week average';

    /**
     * @param  list<int>  $dailySalesCents  Complete daily totals in chronological order.
     * @return array{
     *     forecast_cents: int|null,
     *     active_sales_days: int,
     *     method: string,
     *     backtest_windows: int,
     *     backtest_available: bool,
     *     comparisons: list<array{method: string, mae: float, rmse: float, mape: float|null}>
     * }
     */
    public function forecast(array $dailySalesCents): array
    {
        $recentSales = array_slice($dailySalesCents, -self::HISTORY_DAYS);
        $activeSalesDays = count(array_filter($recentSales, fn (int $salesCents): bool => $salesCents > 0));
        $backtest = $this->backtest($dailySalesCents);
        $method = $backtest['available']
            ? $backtest['selected_method']
            : self::MOVING_AVERAGE;

        return [
            'forecast_cents' => $activeSalesDays >= self::MIN_ACTIVE_SALES_DAYS
                ? $this->predict($recentSales, $method)
                : null,
            'active_sales_days' => $activeSalesDays,
            'method' => $method,
            'backtest_windows' => $backtest['windows'],
            'backtest_available' => $backtest['available'],
            'comparisons' => $backtest['comparisons'],
        ];
    }

    /**
     * @param  list<int>  $dailySalesCents
     * @return array{
     *     available: bool,
     *     windows: int,
     *     selected_method: string,
     *     comparisons: list<array{method: string, mae: float, rmse: float, mape: float|null}>
     * }
     */
    private function backtest(array $dailySalesCents): array
    {
        $methods = [
            self::MOVING_AVERAGE,
            self::PREVIOUS_WEEK,
            self::WEIGHTED_AVERAGE,
        ];
        $errors = array_fill_keys($methods, [
            'absolute' => [],
            'squared' => [],
            'percentage' => [],
        ]);
        $windows = 0;
        $trainingDays = self::HISTORY_DAYS;
        $testingDays = self::FORECAST_DAYS;

        for ($trainingStart = 0; $trainingStart + $trainingDays + $testingDays <= count($dailySalesCents); $trainingStart += $testingDays) {
            $training = array_slice($dailySalesCents, $trainingStart, $trainingDays);
            $actualSales = array_slice($dailySalesCents, $trainingStart + $trainingDays, $testingDays);
            $actual = array_sum($actualSales);

            if (
                count(array_filter($training, fn (int $salesCents): bool => $salesCents > 0)) < self::MIN_ACTIVE_SALES_DAYS
                || $actual <= 0
            ) {
                continue;
            }

            $windows++;

            foreach ($methods as $method) {
                $errorCents = $this->predict($training, $method) - $actual;
                $errors[$method]['absolute'][] = abs($errorCents);
                $errors[$method]['squared'][] = $errorCents ** 2;

                if ($actual > 0) {
                    $errors[$method]['percentage'][] = abs($errorCents) / $actual;
                }
            }
        }

        $comparisons = [];
        $bestMethod = self::MOVING_AVERAGE;
        $bestMaeCents = null;

        foreach ($methods as $method) {
            $absoluteErrors = $errors[$method]['absolute'];
            $meanAbsoluteErrorCents = $absoluteErrors === []
                ? 0.0
                : array_sum($absoluteErrors) / count($absoluteErrors);

            if ($bestMaeCents === null || $meanAbsoluteErrorCents < $bestMaeCents) {
                $bestMaeCents = $meanAbsoluteErrorCents;
                $bestMethod = $method;
            }

            $squaredErrors = $errors[$method]['squared'];
            $percentageErrors = $errors[$method]['percentage'];
            $comparisons[] = [
                'method' => $method,
                'mae' => round($meanAbsoluteErrorCents / 100, 2),
                'rmse' => $squaredErrors === []
                    ? 0.0
                    : round(sqrt(array_sum($squaredErrors) / count($squaredErrors)) / 100, 2),
                'mape' => $percentageErrors === []
                    ? null
                    : round(array_sum($percentageErrors) / count($percentageErrors) * 100, 2),
            ];
        }

        return [
            'available' => $windows >= self::MIN_BACKTEST_WINDOWS,
            'windows' => $windows,
            'selected_method' => $bestMethod,
            'comparisons' => $comparisons,
        ];
    }

    /**
     * @param  list<int>  $training
     */
    private function predict(array $training, string $method): int
    {
        return match ($method) {
            self::PREVIOUS_WEEK => array_sum(array_slice($training, -self::FORECAST_DAYS)),
            self::WEIGHTED_AVERAGE => $this->weightedFourWeekAverage($training),
            default => (int) round(array_sum($training) / self::HISTORY_DAYS * self::FORECAST_DAYS),
        };
    }

    /**
     * @param  list<int>  $training
     */
    private function weightedFourWeekAverage(array $training): int
    {
        $weightedTotal = 0;

        foreach (array_chunk($training, self::FORECAST_DAYS) as $weekIndex => $week) {
            $weightedTotal += array_sum($week) * ($weekIndex + 1);
        }

        return (int) round($weightedTotal / 10);
    }
}
