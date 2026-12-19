<?php

namespace App\Services\Odometer;

use Illuminate\Support\Facades\DB;

/**
 * LATE-REASON-01 (18 Dec 2026, point 149): why a late odometer upload is still in the employee's Drafts, in words the
 * employee can act on - shown in the app's Drafts and on E-Home. Read only: it changes no rule, hold or approval.
 *
 *   "Late upload – uploaded 2 days after the odometer date. Pending for approval of HOD (name)."
 *
 * The approver follows the existing rule (BackdateApproval / point 99): the reporting manager first where the two-step
 * approval applies, then the Supply Chain approver (Supply Chain staff) or the BU General Manager / HOD set for the
 * department on Odometer Policy & Approval Settings. Finance's Punch All is never named (your instruction).
 */
class LateReason
{
    /** The app reaches the same databases through 'mobile_*' connections. */
    public static function canon(string $conn): string
    {
        return (string) preg_replace('/^mobile_/', '', $conn);
    }

    /**
     * @param  int[]  $expIds  running-km ExpIds of the employee's drafts
     * @return array<int,string> ExpId => reason, only for late uploads that are still waiting
     */
    public static function forExpIds(string $conn, int $yearId, array $expIds): array
    {
        $expIds = array_values(array_unique(array_filter(array_map('intval', $expIds))));
        if (! $expIds || ! LateOdometer::ready()) {
            return [];
        }
        $from = LateOdometer::effectiveDate();
        try {
            $rows = LateOdometer::claims($conn, $yearId, null, $expIds, true)
                ->filter(fn ($r) => strtoupper((string) $r->v_verify) !== 'Y'
                    && (! $from || substr((string) $r->CrDate, 0, 10) >= $from)
                    && in_array((string) $r->ClaimStatus, ['Submitted', 'Draft', 'Saved', 'Pending', ''], true));
        } catch (\Throwable $e) {
            return [];
        }
        if ($rows->isEmpty()) {
            return [];
        }
        $ids = $rows->pluck('ExpId')->map(fn ($v) => (int) $v)->all();
        $base = self::canon($conn);
        try {
            $holds = DB::connection(LateOdometer::home())->table('odo_late_uploads')
                ->whereIn('conn', array_values(array_unique([$conn, $base, 'mobile_'.$base])))->where('year_id', $yearId)->whereIn('exp_id', $ids)
                ->orderByDesc('id')->get(['exp_id', 'status'])->groupBy('exp_id');
        } catch (\Throwable $e) {
            $holds = collect();
        }
        $rmCols = BackdateApproval::hasRmColumns($conn, "y{$yearId}_expenseclaims");
        $rmStatus = $rmCols ? DB::connection($conn)->table("y{$yearId}_expenseclaims")->whereIn('ExpId', $ids)->pluck('Backdate_RM_Status', 'ExpId')->all() : [];

        $out = [];
        foreach ($rows as $r) {
            $days = max(0, (int) $r->gap);
            $head = 'Late upload – uploaded '.$days.' day'.($days === 1 ? '' : 's').' after the odometer date.';
            $approval = strtoupper((string) ($r->approval ?? ''));
            $hold = (string) optional(($holds[$r->ExpId] ?? collect())->firstWhere('status', '!=', 'not_needed'))->status;
            if ($approval === 'P') {
                $step = BackdateApproval::stepOf((object) ['CrBy' => $r->CrBy, 'CrDate' => $r->CrDate, 'Backdate_RM_Status' => $rmStatus[$r->ExpId] ?? null], $rmCols);
                $who = $step === 'rm' ? 'your Reporting Manager'.self::name(BackdateApproval::rmOf((int) $r->CrBy)) : self::finalApprover($conn, (int) $r->CrBy);
                $out[(int) $r->ExpId] = "{$head} Pending for approval of {$who}.";
            } elseif ($approval === 'R' || $hold === 'rejected') {
                $out[(int) $r->ExpId] = "{$head} Not approved by ".self::finalApprover($conn, (int) $r->CrBy).'.';
            } elseif ($approval === 'A') {
                $out[(int) $r->ExpId] = "{$head} Approved by ".self::finalApprover($conn, (int) $r->CrBy).'; being processed.';
            } elseif (OdoRelaxation::covers($conn, 'approval', (string) $r->BillDate, (string) $r->CrDate, (int) $r->CrBy, isset($r->DepartmentId) ? (int) $r->DepartmentId : null)) {
                // point 164: special relaxation - no approval needed
                $out[(int) $r->ExpId] = "{$head} No approval needed (special relaxation); being processed.";
            } elseif ($hold === 'to_verify') {
                $out[(int) $r->ExpId] = "{$head} The readings are being checked.";
            } else {
                // no approval step is set for the employee's department: the entry is processed without an approver
                $out[(int) $r->ExpId] = "{$head} Under late-upload review.";
            }
        }

        return $out;
    }

    /** "GM (name)", "HOD (name)" or the Supply Chain approver, by the existing rule. */
    public static function finalApprover(string $conn, int $claimantId): string
    {
        $scm = LateOdometer::scmApprover();
        if ($scm > 0 && LateOdometer::isScm($claimantId)) {
            return 'Supply Chain approver'.self::name($scm);
        }
        $g = BackdateApproval::general($claimantId);
        $s = $g ? BackdateApproval::setting($conn, (int) $g->DepartmentId) : null;
        $label = ($s && ($s->approval_type ?? '') === 'bu_level') ? 'GM' : 'HOD';
        $id = 0;
        $seen = [$claimantId => true];
        $next = (int) ($g->RepEmployeeID ?? 0);
        for ($i = 0; $i < 8 && $next > 0 && ! isset($seen[$next]); $i++) {
            if (BackdateApproval::isFinalApproverFor($conn, $next, $claimantId)) {
                $id = $next;
                break;
            }
            $seen[$next] = true;
            $next = (int) (BackdateApproval::general($next)->RepEmployeeID ?? 0);
        }

        return $label.self::name($id);
    }

    private static function name(int $employeeId): string
    {
        if ($employeeId <= 0) {
            return '';
        }
        try {
            $n = DB::connection('hrims')->table('hrm_employee')->where('EmployeeID', $employeeId)
                ->selectRaw("TRIM(CONCAT_WS(' ', Fname, Sname, Lname)) as n")->value('n');
        } catch (\Throwable $e) {
            return '';
        }

        return $n ? ' ('.preg_replace('/\s+/', ' ', $n).')' : '';
    }
}
