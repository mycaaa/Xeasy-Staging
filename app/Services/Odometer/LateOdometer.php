<?php

namespace App\Services\Odometer;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * ODO-LATE-01 (2 Dec 2026, testing point 63): late odometer uploads.
 *
 * Upload date = CrDate of the running-km claim (the app sets it when the closing reading is uploaded), odometer
 * date = BillDate. Days late = the calendar days between the two (decided 2 Dec: a Sales odometer of 1 Nov uploaded
 * on 4 Nov is 3 days late). Supply Chain (HR function, decided 2 Dec) may upload the same day only; every other
 * department also the next day. Beyond that the upload is late.
 *
 * The employee is never stopped from uploading. A late upload from the go-live date on (odo_late_settings) is not
 * punched by the system (OdoAutoPunch) and is kept off Verify (Running Km): it waits on Verifier > Late Odometer -
 * Pending Manual Punching until a Finance verifier clicks Punch All (per employee and month), which punches each entry
 * exactly as Verify (Running Km) would (4 Dec, point 65). An entry with changed readings or an open odometer check is
 * not punched: it goes (alone) to Verify (Running Km) for individual verification - status 'to_verify'. After
 * punching the claim goes through the existing confirmation, verification, approval and payment unchanged.
 * Uploads before the go-live date are shown in the monthly analysis only.
 *
 * Works from the claims table, so it covers claims saved by any screen or app, VNR and VVNR alike. The hold is
 * recorded in odo_late_uploads (main database) by connection + year + ExpId; the year tables are not altered.
 * Sales' existing back-dated odometer approval (ODO-BD) is separate and still applies (decided 2 Dec).
 */
class LateOdometer
{
    private static ?object $settings = null;

    private static array $scmIds = [];

    public static function home(): string
    {
        return (string) config('database.default');
    }

    public static function ready(): bool
    {
        try {
            return Schema::connection(self::home())->hasTable('odo_late_uploads') && (bool) (self::settings()->is_active ?? false);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function settings(): ?object
    {
        if (self::$settings === null) {
            try {
                self::$settings = DB::connection(self::home())->table('odo_late_settings')->orderBy('id')->first() ?: (object) [];
            } catch (\Throwable $e) {
                self::$settings = (object) [];
            }
        }

        return self::$settings ?: null;
    }

    /** Clear the per-request cache (tests). */
    public static function flush(): void
    {
        self::$settings = null;
        self::$scmIds = [];
        self::$deptDays = [];
    }

    public static function effectiveDate(): ?string
    {
        return self::settings()->effective_date ?? null;
    }

    public static function allowedDays(string $group): int
    {
        $s = self::settings();

        return $group === 'scm' ? (int) ($s->scm_allowed_days ?? 0) : (int) ($s->other_allowed_days ?? 1);
    }

    public static function hrims(): string
    {
        return \App\Helpers\DatabaseSwitcher::getHrimsDatabaseName();
    }

    /** HR function ids that count as Supply Chain (core_functions by name or code, from settings). */
    public static function scmFunctionIds(): array
    {
        if (self::$scmIds) {
            return self::$scmIds;
        }
        $names = array_filter(array_map('trim', explode(',', (string) (self::settings()->scm_functions ?? 'Supply Chain'))));
        $ids = [];
        try {
            $ids = DB::connection('hrims')->table(self::hrims().'.core_functions')
                ->where(fn ($q) => $q->whereIn('function_name', $names)->orWhereIn('function_code', $names))
                ->pluck('id')->map(fn ($v) => (int) $v)->all();
        } catch (\Throwable $e) {
        }

        return self::$scmIds = $ids ?: [2];
    }

    /**
     * Point 99 (15 Dec 2026, your answer: Raj Kumar Kundu): the final approver of late / back-dated odometer uploads of
     * Supply Chain employees (HR function, not a department). 0 = not set (then the department rule applies as before).
     */
    public static function scmApprover(): int
    {
        return (int) (self::settings()->scm_approver_emp ?? 0);
    }

    /** Is the employee in a Supply Chain HR function? */
    public static function isScm(int $employeeId): bool
    {
        if ($employeeId <= 0) {
            return false;
        }
        try {
            $f = (int) DB::connection('hrims')->table(self::hrims().'.hrm_employee_general')->where('EmployeeID', $employeeId)->value('EmpFunction');
        } catch (\Throwable $e) {
            return false;
        }

        return $f > 0 && in_array($f, self::scmFunctionIds(), true);
    }

    private static array $deptDays = [];

    /**
     * Point 99 (13 Dec 2026): department-wise permitted upload days from Odometer Policy & Approval Settings
     * (odo_backdate_settings.auto_punch_days of the company's expense database, active rows only). A department set to
     * "manual punching not required" never holds a late upload (it is punched like an in-time one). Departments
     * without a value keep the defaults above (Supply Chain same day, others next day).
     *
     * @return array<int,int> department_id => allowed days
     */
    public static function deptDays(string $conn): array
    {
        if (isset(self::$deptDays[$conn])) {
            return self::$deptDays[$conn];
        }
        $out = [];
        try {
            if (Schema::connection($conn)->hasColumn('odo_backdate_settings', 'auto_punch_days')) {
                foreach (DB::connection($conn)->table('odo_backdate_settings')->where('is_active', 1)
                    ->where(fn ($q) => $q->whereNotNull('auto_punch_days')->orWhere('manual_punch_required', 0))
                    ->get(['department_id', 'auto_punch_days', 'manual_punch_required']) as $r) {
                    $out[(int) $r->department_id] = (int) $r->manual_punch_required === 0 ? 3650 : (int) $r->auto_punch_days;
                }
            }
        } catch (\Throwable $e) {
        }

        return self::$deptDays[$conn] = $out;
    }

    /** SQL fragments: the department group of g (hrm_employee_general) and the allowed days for it. */
    private static function groupSql(?string $conn = null): array
    {
        $ids = implode(',', array_map('intval', self::scmFunctionIds()));
        $scm = "COALESCE(g.EmpFunction,0) IN ({$ids})";
        $byDept = '';
        foreach ($conn ? self::deptDays($conn) : [] as $dept => $days) {
            $byDept .= ' WHEN g.DepartmentId = '.(int) $dept.' THEN '.(int) $days;
        }

        return [
            "CASE WHEN {$scm} THEN 'scm' ELSE 'other' END",
            "CASE{$byDept} WHEN {$scm} THEN ".self::allowedDays('scm').' ELSE '.self::allowedDays('other').' END',
        ];
    }

    private static array $bdCol = [];

    /** Does the year table have the back-dated (late-upload) approval column? */
    public static function hasApprovalCol(string $conn, int $yearId): bool
    {
        try {
            return self::$bdCol["{$conn}|{$yearId}"] ??= Schema::connection($conn)->hasColumn("y{$yearId}_expenseclaims", 'Backdate_Odometer_Status');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Running-km claims of the year (optionally a month / some ExpIds), with their lateness.
     * Each row: ExpId, CrBy, BillDate, CrDate, ClaimStatus, odomtr_opening, odomtr_closing, TotKm, gap, grp, allowed, DepartmentId.
     */
    public static function claims(string $conn, int $yearId, ?int $month = null, ?array $expIds = null, bool $lateOnly = true, ?string $uploadedFrom = null)
    {
        [$grp, $allowed] = self::groupSql($conn);
        // point 164: an entry covered by a special relaxation marked 'treat as on time' counts as uploaded in time
        $notRelaxed = OdoRelaxation::notCoveredSql($conn, 'late');
        if ($notRelaxed !== '1=1') {
            $allowed = "(CASE WHEN {$notRelaxed} THEN ({$allowed}) ELSE 3650 END)";
        }
        $q = DB::connection($conn)->table("y{$yearId}_expenseclaims as e")
            ->leftJoin(self::hrims().'.hrm_employee_general as g', 'g.EmployeeID', '=', 'e.CrBy')
            ->where('e.ClaimId', 7)
            ->whereNotIn('e.ClaimStatus', ['Deactivate', 'Deactivat'])
            ->whereNotNull('e.BillDate')->where('e.BillDate', '>', '2000-01-01')
            ->whereNotNull('e.CrDate')->where('e.CrDate', '>', '2000-01-01')
            ->when($month, fn ($w) => $w->whereMonth('e.BillDate', $month))
            ->when($expIds !== null, fn ($w) => $w->whereIn('e.ExpId', array_map('intval', $expIds)))
            ->when($uploadedFrom, fn ($w) => $w->where('e.CrDate', '>=', $uploadedFrom))
            ->select(['e.ExpId', 'e.CrBy', 'e.BillDate', 'e.CrDate', 'e.ClaimStatus', 'e.v_verify', 'e.odomtr_opening', 'e.odomtr_closing', 'e.TotKm',
                'g.DepartmentId', DB::raw('DATEDIFF(e.CrDate, e.BillDate) as gap'), DB::raw("{$grp} as grp"), DB::raw("{$allowed} as allowed"),
                // point 99: late-upload approval status (P pending, A approved, R rejected) where the table has it
                self::hasApprovalCol($conn, $yearId) ? 'e.Backdate_Odometer_Status as approval' : DB::raw('NULL as approval')]);
        if ($lateOnly) {
            $q->whereRaw("DATEDIFF(e.CrDate, e.BillDate) > {$allowed}");
        }

        return $q->get();
    }

    /**
     * Hold the late uploads (from the go-live date) that are not yet verified: one pending row each.
     * A pending row follows the claim (a later closing upload moves the upload date). Returns the number of new holds.
     */
    public static function sync(string $conn, int $yearId, ?int $month = null, ?array $expIds = null): int
    {
        if (! self::ready() || ($expIds !== null && ! $expIds)) {
            return 0;
        }
        $from = self::effectiveDate();
        $home = DB::connection(self::home());
        $new = 0;
        try {
            if (! $from) {
                return 0;
            }
            $late = self::claims($conn, $yearId, $month, $expIds, true, $from);
            if ($late->isEmpty()) {
                return 0;
            }
            $have = $home->table('odo_late_uploads')->where('conn', $conn)->where('year_id', $yearId)
                ->whereIn('exp_id', $late->pluck('ExpId')->all())->get()->keyBy('exp_id');
            foreach ($late as $c) {
                $row = $have[$c->ExpId] ?? null;
                $data = ['emp_id' => (int) $c->CrBy, 'bill_date' => substr((string) $c->BillDate, 0, 10), 'uploaded_on' => substr((string) $c->CrDate, 0, 10),
                    'days_late' => (int) $c->gap, 'dept_group' => $c->grp, 'updated_at' => now()];
                if ($row) {
                    if ($row->status === 'pending' && ($row->uploaded_on !== $data['uploaded_on'] || (int) $row->days_late !== $data['days_late'])) {
                        $home->table('odo_late_uploads')->where('id', $row->id)->update($data);
                    }
                    // point 103 (13 Dec 2026): an entry Punch All sent to Verify (Running Km) only because its late-upload
                    // approval was still pending comes back here (not punched yet) - after approval it is punched with
                    // Punch All like the others, instead of waiting in Verify (Running Km) for individual verification
                    if ((($row->status === 'to_verify' && str_starts_with((string) $row->last_error, 'back-dated odometer approval'))
                            || ($row->status === 'rejected' && strtoupper((string) ($c->approval ?? '')) === 'A'))
                        && strtoupper((string) ($c->v_verify ?? '')) !== 'Y' && in_array((string) $c->ClaimStatus, ['Draft', 'Submitted', 'Saved', 'Pending', ''], true)) {
                        $home->table('odo_late_uploads')->where('id', $row->id)->update(['status' => 'pending', 'punched_by' => null, 'punched_at' => null,
                            'last_error' => strtoupper((string) ($c->approval ?? '')) === 'P' ? 'waiting for late-upload approval' : null] + $data);
                    }
                    continue;
                }
                // already punched (Verify Running Km) or further on: nothing to hold
                if (strtoupper((string) ($c->v_verify ?? '')) === 'Y' || ! in_array((string) $c->ClaimStatus, ['Draft', 'Submitted', 'Saved', 'Pending', ''], true)) {
                    continue;
                }
                $home->table('odo_late_uploads')->insertOrIgnore(['conn' => $conn, 'year_id' => $yearId, 'exp_id' => (int) $c->ExpId, 'status' => 'pending',
                    'created_at' => now()] + $data);
                $new++;
            }
        } catch (\Throwable $e) {
            Log::warning('ODO-LATE-01 sync failed', ['conn' => $conn, 'year' => $yearId, 'e' => $e->getMessage()]);
        }

        return $new;
    }

    /** ExpIds (of these) waiting for manual punching. Holds new late uploads first. */
    public static function pendingIds(string $conn, int $yearId, array $expIds): array
    {
        if (! self::ready() || ! $expIds) {
            return [];
        }
        self::sync($conn, $yearId, null, $expIds);

        return DB::connection(self::home())->table('odo_late_uploads')->where('conn', $conn)->where('year_id', $yearId)
            ->whereIn('exp_id', array_map('intval', $expIds))->where('status', 'pending')->pluck('exp_id')->map(fn ($v) => (int) $v)->all();
    }

    public static function bucket(int $days): string
    {
        return $days >= 4 ? '4' : (string) max(1, $days);
    }

    /**
     * Punch the pending late uploads of one employee for one month (Punch All). The readings already in the claim are
     * used. Returns ['ok' => [ExpId...], 'failed' => [ExpId => reason], 'skipped' => [ExpId => reason]].
     */
    public static function punchAll(string $conn, int $yearId, int $empId, int $month, int $actorUserId, int $actorEmp): array
    {
        $out = ['ok' => [], 'failed' => [], 'skipped' => [], 'to_verify' => []];
        if (! self::ready()) {
            return $out;
        }
        self::sync($conn, $yearId, $month);
        $home = DB::connection(self::home());
        $rows = $home->table('odo_late_uploads')->where('conn', $conn)->where('year_id', $yearId)->where('emp_id', $empId)
            ->where('status', 'pending')->whereMonth('bill_date', $month)->orderBy('bill_date')->get();
        if ($rows->isEmpty()) {
            return $out;
        }
        $claims = DB::connection($conn)->table("y{$yearId}_expenseclaims")->whereIn('ExpId', $rows->pluck('exp_id')->all())
            ->get(array_merge(['ExpId', 'CrBy', 'ClaimStatus', 'v_verify'], self::hasApprovalCol($conn, $yearId) ? ['Backdate_Odometer_Status'] : []))->keyBy('ExpId');
        foreach ($rows as $r) {
            $c = $claims[$r->exp_id] ?? null;
            if (! $c || in_array((string) $c->ClaimStatus, ['Deactivate', 'Deactivat'], true)) {
                $home->table('odo_late_uploads')->where('id', $r->id)->update(['status' => 'not_needed', 'last_error' => 'Claim removed by the employee', 'updated_at' => now()]);
                $out['skipped'][(int) $r->exp_id] = 'claim removed by the employee';
                continue;
            }
            if (strtoupper((string) $c->v_verify) === 'Y') {
                $home->table('odo_late_uploads')->where('id', $r->id)->update(['status' => 'not_needed', 'last_error' => 'Already verified on Verify (Running Km)', 'updated_at' => now()]);
                $out['skipped'][(int) $r->exp_id] = 'already verified on Verify (Running Km)';
                continue;
            }
            // point 99 / 103 (13 Dec 2026): a late upload that needs approval is punched only once approved - until then it
            // stays here, pending approval (it is not sent to Verify (Running Km)); a rejected one is not punched
            $approval = strtoupper((string) ($c->Backdate_Odometer_Status ?? ''));
            if ($approval === 'P') {
                $home->table('odo_late_uploads')->where('id', $r->id)->update(['last_error' => 'waiting for late-upload approval', 'updated_at' => now()]);
                $out['failed'][(int) $r->exp_id] = 'waiting for late-upload approval';
                continue;
            }
            if ($approval === 'R') {
                $home->table('odo_late_uploads')->where('id', $r->id)->update(['status' => 'rejected', 'last_error' => 'late upload rejected by the approver', 'updated_at' => now()]);
                $out['skipped'][(int) $r->exp_id] = 'late upload rejected by the approver';
                continue;
            }
            if ($actorEmp > 0 && (int) $c->CrBy === $actorEmp) {
                // stays pending: someone else punches it
                $home->table('odo_late_uploads')->where('id', $r->id)->update(['last_error' => 'your own entry - another verifier has to punch it', 'updated_at' => now()]);
                $out['failed'][(int) $r->exp_id] = 'your own entry - another verifier has to punch it';
                continue;
            }
            // ODO-AUTO-01 (point 65): the real punching, as Verify (Running Km) does it, without individual verification
            [$ok, $why, $kind] = OdoAutoPunch::punch($conn, $yearId, (int) $r->exp_id, OdoAutoPunch::LATE, $actorUserId ?: null, $actorEmp ?: null);
            if (! $ok && $kind !== 'check') {
                // not allowed / technical: not punched, stays here with the reason
                $home->table('odo_late_uploads')->where('id', $r->id)->update(['last_error' => mb_substr((string) $why, 0, 255), 'updated_at' => now()]);
                $out['failed'][(int) $r->exp_id] = (string) $why;
                continue;
            }
            if ($ok) {
                $home->table('odo_late_uploads')->where('id', $r->id)
                    ->update(['status' => 'punched', 'last_error' => null, 'punched_by' => $actorUserId ?: null, 'punched_at' => now(), 'updated_at' => now()]);
                $out['ok'][] = (int) $r->exp_id;
            } else {
                // changed readings or an open odometer check: this entry alone goes to Verify (Running Km)
                $home->table('odo_late_uploads')->where('id', $r->id)
                    ->update(['status' => 'to_verify', 'last_error' => mb_substr((string) $why, 0, 255), 'punched_by' => $actorUserId ?: null, 'punched_at' => now(), 'updated_at' => now()]);
                $out['to_verify'][(int) $r->exp_id] = (string) $why;
            }
        }
        Log::info('ODO-LATE-01 punch all', ['conn' => $conn, 'year' => $yearId, 'emp' => $empId, 'month' => $month, 'by' => $actorUserId,
            'ok' => count($out['ok']), 'to_verify' => count($out['to_verify']), 'failed' => count($out['failed'])]);

        return $out;
    }
}
