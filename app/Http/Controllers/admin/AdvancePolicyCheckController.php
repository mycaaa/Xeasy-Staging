<?php

namespace App\Http\Controllers\admin;

use App\Http\Controllers\Controller;
use App\Services\Advance\AdvancePolicy;

/** ADV-POL-01: Advance policy check - set-up and this year's advances against the written policy. */
class AdvancePolicyCheckController extends Controller
{
    public function index()
    {
        $conn = (string) (session('expense_connection') ?: 'expense');
        // CO-DB-01 (17 Dec 2026, testing point 123): VVNR has no advance request tables - say so instead of a 503
        if (! \Illuminate\Support\Facades\Schema::connection($conn)->hasTable('advance_requests')
            || ! \Illuminate\Support\Facades\Schema::connection($conn)->hasTable('advance_request_masters')) {
            return view('reports.advance-policy-check', ['sections' => [], 'policy' => config('advance_policy'),
                'notice' => 'Advance requests are not set up for '.(session('company_name') ?: 'this company').' in Xeasy, so there is nothing to check here. Switch to VNR from the top bar.']);
        }
        $sections = AdvancePolicy::report($conn, (int) session('year_id'));
        $names = \App\Services\Claims\BillDuplicate::names(collect($sections['auto']['rows'])->pluck('Employee')->map(fn ($x) => (int) $x)->all());
        foreach ($sections['auto']['rows'] as &$r) {
            $r['Employee'] = $names[(int) $r['Employee']] ?? $r['Employee'];
        }
        unset($r);

        return view('reports.advance-policy-check', ['sections' => $sections, 'policy' => config('advance_policy')]);
    }
}
