<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Services\Finance\FinanceSummaryService;
use App\Support\FinancePeriod;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ReportController extends Controller
{
    public function index(Request $request, FinanceSummaryService $summaryService): Response
    {
        $period = FinancePeriod::resolve(
            $request->validate(FinancePeriod::validationRules()),
            (string) config('app.business_timezone'),
        );

        return response()
            ->view('finance.reports.index', [
                'period' => $period,
                'summary' => $summaryService->summarize($period),
            ])
            ->header('Cache-Control', 'no-store, private');
    }
}
