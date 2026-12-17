<?php

namespace App\Http\Controllers\admin;

use App\Http\Controllers\Controller;
use App\Support\EligibilityLink;
use Illuminate\Http\Request;

/**
 * ELIG-LINK-01 (17 Dec 2026, testing point 140): opens HRIMS Employee Eligibility with a fresh signed link.
 * Who may open it: the same permission as the Eligibility button on the verifier screens.
 */
class EligibilityLinkController extends Controller
{
    public function employee(Request $request, int $empid)
    {
        $this->authorizeView();
        $url = EligibilityLink::employee($empid);
        if (! $url) {
            return response('Employee Eligibility is not set up in Xeasy yet (the HRIMS signing key is missing from the settings). Please tell the IT team.', 503)
                ->header('Content-Type', 'text/plain; charset=utf-8');
        }

        return redirect()->away($url);
    }

    public function list(Request $request)
    {
        $this->authorizeView();
        $url = EligibilityLink::list($request->only(['cid', 'function_id', 'vertical_id', 'deptid', 'sub_dept_id', 'bu_id', 'zone_id', 'region_id', 'grade_id']));
        if (! $url) {
            return response('Employee Eligibility is not set up in Xeasy yet (the HRIMS signing key is missing from the settings). Please tell the IT team.', 503)
                ->header('Content-Type', 'text/plain; charset=utf-8');
        }

        return redirect()->away($url);
    }

    private function authorizeView(): void
    {
        $u = auth()->user();
        $ok = $u && ($u->hasRole('Super Admin') || $u->can('pending_claims_view_eligibility') || $u->can('Verifier Verifier Screen'));
        abort_unless($ok, 403, 'You do not have access to Employee Eligibility.');
    }
}
