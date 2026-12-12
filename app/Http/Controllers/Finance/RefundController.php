<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use Illuminate\View\View;

class RefundController extends Controller
{
    public function index(): View
    {
        return view('finance.refunds.index');
    }
}
