<?php

namespace App\Http\Controllers\admin;

use App\Helpers\DatabaseSwitcher;
use App\Http\Controllers\Controller;
use App\Services\Fnf\FnfCalculator;
use App\Support\ZeroDate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FNF-01 (20 Nov 2026, tracker tab "FNF_Xeasy 20 Nov", section 7): FNF - employee-wise Finance clearance.
 * Employees whose HR clearance is done in ESS (HRIMS hrm_employee_separation.HR_NOC = 'Y') and whose Finance
 * clearance is pending are listed with: Focus / Xeasy ledger balance, payment hold, eligible expenses (rules of
 * section 8), HR recovery / payment and the final balance. Finance enters HR's recovery / payment figure, checks the
 * working and marks the Finance clearance done (the working is kept as it was at that moment).
 *
 * FNF-PRE-01 (1 Dec 2026, testing point 53): a third tab before them, "Pre-Finance clearance (LWD crossed)": the last
 * working day is past, HR clearance is not done and the resignation is not withdrawn. Finance starts the working
 * there (status, checklist, assigned executive, follow-ups); it is kept on the same fnf_clearances row, so when HR
 * clears the employee it shows on the Pending Finance clearance tab with nothing to enter again. An employee is on
 * one tab only: Pre (HR not done) / Pending (HR done, Finance not done) / Done.
 *
 * FNF-FILTER-01 (1 Dec 2026, testing point 52): one collapsible filter panel above the table for every tab.
 */
class FnfController extends Controller
{
    /** Pre-Finance working statuses (point 53), in order. */
    public const PRE_STATUSES = [
        'not_started' => 'Not started',
        'in_progress' => 'In progress',
        'expense_pending' => 'Expense pending',
        'ledger_pending' => 'Ledger reconciliation pending',
        'ready' => 'Ready for final Finance clearance',
    ];

    /** Finance working checklist (point 53, "Independent Finance working"). */
    public const CHECKLIST = [
        'expense_submission' => 'Employee expense submission follow-up',
        'expense_approval' => 'Pending expense approval follow-up',
        'reimbursement_recon' => 'Expense reimbursement reconciliation',
        'ledger_recon' => 'Employee ledger verification and reconciliation',
        'advance_imprest' => 'Outstanding advance and imprest verification',
        'payment_hold' => 'Payment hold verification',
        'liabilities' => 'Identification of outstanding financial liabilities',
        'prelim_settlement' => 'Preliminary settlement calculation',
    ];

    protected function hrims(): string
    {
        return DatabaseSwitcher::getHrimsConnection((int) session('company_id', 1)) ?: 'hrims';
    }

    /** True when HRIMS has the ESS separation table (a query, so a session's temporary table counts too). */
    private function hasTable(string $table): bool
    {
        static $known = [];
        $k = $this->hrims().'.'.$table;
        if (! array_key_exists($k, $known)) {
            try {
                DB::connection($this->hrims())->select('SELECT 1 FROM `'.$table.'` LIMIT 1');
                $known[$k] = true;
            } catch (\Throwable $e) {
                $known[$k] = false;
            }
        }

        return $known[$k];
    }

    private function hasSeparationTable(): bool
    {
        return $this->hasTable('hrm_employee_separation');
    }

    /** @return array<string, true> column names of an HRIMS table */
    private function columns(string $table): array
    {
        try {
            return array_fill_keys(array_map(fn ($c) => $c->Field, DB::connection($this->hrims())->select('SHOW COLUMNS FROM `'.$table.'`')), true);
        } catch (\Throwable $e) {
            return [];
        }
    }

    private static function day($v): ?string
    {
        return ZeroDate::has($v) && (string) $v > '2000-01-01' ? substr((string) $v, 0, 10) : null;
    }

    /**
     * Employees of one tab set:
     *  - 'hr_done': HR clearance done in ESS (Pending Finance clearance and Done tabs);
     *  - 'pre': last working day crossed, HR clearance not done, resignation not withdrawn (Pre-Finance tab);
     *  - 'any': either (one employee's working).
     * Each row carries lwd, resigned, hr_clear_date, location and the reporting manager.
     */
    private function employees(?int $only = null, string $set = 'hr_done')
    {
        $companyId = (int) session('company_id', 1);
        $h = DB::connection($this->hrims());
        $q = $h->table('hrm_employee as e')
            ->leftJoin('hrm_employee_general as g', 'g.EmployeeID', '=', 'e.EmployeeID')
            ->leftJoin('core_departments as d', 'd.id', '=', 'g.DepartmentId')
            ->where('e.CompanyId', $companyId);
        $cols = ['e.EmployeeID', 'e.EmpCode', 'e.CompanyId', 'e.EmpStatus', 'e.DateOfResignation', 'e.DateOfSepration', 'd.department_name',
            DB::raw("TRIM(CONCAT(e.Fname, ' ', COALESCE(e.Sname, ''), ' ', COALESCE(e.Lname, ''))) as name")];
        if ($this->hasTable('core_city_village_by_state')) {
            $q->leftJoin('core_city_village_by_state as vlg', 'vlg.id', '=', 'g.HqId');
            $cols[] = 'vlg.city_village_name as location';
        }
        $q->leftJoin('hrm_employee as m', 'm.EmployeeID', '=', 'g.RepEmployeeID');
        $cols[] = 'g.RepEmployeeID as rm_id';
        $cols[] = DB::raw("TRIM(CONCAT(COALESCE(m.EmpCode, ''), ' ', COALESCE(m.Fname, ''), ' ', COALESCE(m.Lname, ''))) as rm_name");

        $lookback = now()->subDays((int) config('fnf.pre_lookback_days', 365))->toDateString();
        if ($this->hasSeparationTable()) {
            $sc = $this->columns('hrm_employee_separation');
            $latest = $h->table('hrm_employee_separation')->selectRaw('EmployeeID, MAX(EmpSepId) as sid')->groupBy('EmployeeID');
            $q->joinSub($latest, 'ls', 'ls.EmployeeID', '=', 'e.EmployeeID')
                ->join('hrm_employee_separation as s', 's.EmpSepId', '=', 'ls.sid');
            foreach (['HR_NOC', 'Acc_NOC', 'Emp_ResignationDate', 'Emp_RelievingDate', 'Rep_RelievingDate', 'Hod_RelievingDate', 'HR_RelievingDate'] as $c) {
                $cols[] = isset($sc[$c]) ? 's.'.$c : DB::raw("NULL as {$c}");
            }
            // a withdrawn / cancelled resignation ('C' at any approval step) is not an exit
            foreach (['Rep_Approved', 'Hod_Approved', 'HR_Approved'] as $c) {
                if (isset($sc[$c])) {
                    $q->where(fn ($w) => $w->whereNull('s.'.$c)->orWhere('s.'.$c, '!=', 'C'));
                }
            }
            if ($this->hasTable('hrm_employee_separation_nochr') && isset($this->columns('hrm_employee_separation_nochr')['NocSubmitDate'])) {
                $q->leftJoin('hrm_employee_separation_nochr as hn', 'hn.EmpSepId', '=', 's.EmpSepId');
                $cols[] = 'hn.NocSubmitDate as hr_noc_date';
            }
            // Finance clearance done tab (15 Dec 2026): Accounts clearance date in ESS, where ESS keeps one
            if ($this->hasTable('hrm_employee_separation_nocacc') && isset($this->columns('hrm_employee_separation_nocacc')['NocSubmitDate'])) {
                $q->leftJoin('hrm_employee_separation_nocacc as ha', 'ha.EmpSepId', '=', 's.EmpSepId');
                $cols[] = 'ha.NocSubmitDate as acc_noc_date';
            }
            if ($set === 'hr_done') {
                $q->where('s.HR_NOC', 'Y');
            } elseif ($set === 'pre') {
                $q->where(fn ($w) => $w->whereNull('s.HR_NOC')->orWhere('s.HR_NOC', '!=', 'Y'));
            }
        } else {
            // staging: HRIMS here has no ESS separation table - separated employees of the last 180 days stand in
            if ($set === 'pre') {
                $q->where('e.DateOfSepration', '>=', $lookback)->where('e.DateOfSepration', '<', now()->toDateString());
            } else {
                $q->where('e.DateOfSepration', '>=', now()->subDays(180)->toDateString())->where('e.DateOfSepration', '<=', now()->addDays(30)->toDateString());
            }
            $cols[] = DB::raw("'' as HR_NOC");
        }
        if ($only) {
            $q->where('e.EmployeeID', $only);
        }
        $today = now()->toDateString();

        return $q->orderByDesc('e.DateOfSepration')->get($cols)->map(function ($e) {
            // the last working day: HR's relieving date, else HOD's / manager's / the employee's, else the HRIMS separation date
            $e->lwd = self::day($e->HR_RelievingDate ?? null) ?: self::day($e->Hod_RelievingDate ?? null) ?: self::day($e->Rep_RelievingDate ?? null)
                ?: self::day($e->Emp_RelievingDate ?? null) ?: self::day($e->DateOfSepration);
            $e->resigned = self::day($e->Emp_ResignationDate ?? null) ?: self::day($e->DateOfResignation);
            $e->hr_clear_date = self::day($e->hr_noc_date ?? null);
            $e->acc_clear_date = self::day($e->acc_noc_date ?? null);
            if (! self::day($e->DateOfSepration) && $e->lwd) {
                $e->DateOfSepration = $e->lwd;   // the F&F working reads the last working day from here
            }
            $e->rm_name = trim((string) ($e->rm_name ?? ''));
            $e->location = trim((string) ($e->location ?? ''));

            return $e;
        })->filter(function ($e) use ($set, $today, $lookback) {
            // Pre-Finance: the last working day is past (and within the look-back, so years-old ESS records stay out)
            return $set !== 'pre' || ($e->lwd && $e->lwd < $today && $e->lwd >= $lookback);
        })->values();
    }

    private function saved(array $ids)
    {
        return Schema::hasTable('fnf_clearances')
            ? DB::table('fnf_clearances')->where('company_id', (int) session('company_id', 1))->whereIn('employee_id', $ids ?: [0])->get()->keyBy('employee_id')
            : collect();
    }

    private static function preReady(): bool
    {
        return Schema::hasTable('fnf_clearances') && Schema::hasColumn('fnf_clearances', 'pre_status');
    }

    /** Finance users who can be assigned (payment section), by id => name. */
    private function executives(): array
    {
        try {
            $users = \App\Models\User::permission('payment_section')->orderBy('name')->get(['id', 'name']);
        } catch (\Throwable $e) {
            $users = collect();
        }
        if ($users->isEmpty()) {
            try {
                $users = \App\Models\User::role('Super Admin')->orderBy('name')->get(['id', 'name']);
            } catch (\Throwable $e) {
                $users = collect();
            }
        }

        return $users->pluck('name', 'id')->all();
    }

    /** Name of a user who is no longer in the Finance list (assigned earlier). */
    private function userName(int $id): string
    {
        static $names = [];

        return $names[$id] ??= (string) (\App\Models\User::whereKey($id)->value('name') ?: 'User #'.$id);
    }

    /** One status for filters and the table: cleared, else the Pre-Finance working status. */
    private static function financeStatus($s, $e): string
    {
        if (($s && $s->status === 'cleared') || (($e->Acc_NOC ?? '') === 'Y')) {
            return 'cleared';
        }

        return ($s && ! empty($s->pre_status) && isset(self::PRE_STATUSES[$s->pre_status])) ? $s->pre_status : 'not_started';
    }

    private static function checklist($s): array
    {
        $c = $s && ! empty($s->checklist_json) ? json_decode($s->checklist_json, true) : [];

        return is_array($c) ? array_intersect_key($c, self::CHECKLIST) : [];
    }

    /** Filters that need only the employee list (applied before the working is made). */
    private function filterEmployees($emps, Request $r)
    {
        $q = mb_strtolower(trim((string) $r->input('q', '')));
        $in = fn ($k) => array_values(array_filter((array) $r->input($k, []), fn ($v) => $v !== '' && $v !== null));
        $depts = $in('dept');
        $locs = $in('loc');
        $rms = $in('rm');
        $range = function ($v, $from, $to) {
            if (($from || $to) && ! $v) {
                return false;
            }

            return (! $from || $v >= $from) && (! $to || $v <= $to);
        };
        $today = now()->startOfDay();

        return $emps->filter(function ($e) use ($q, $depts, $locs, $rms, $r, $range, $today) {
            if ($q !== '' && ! str_contains(mb_strtolower($e->EmpCode.' '.$e->name), $q)) {
                return false;
            }
            if ($depts && ! in_array((string) $e->department_name, $depts, true)) {
                return false;
            }
            if ($locs && ! in_array((string) $e->location, $locs, true)) {
                return false;
            }
            if ($rms && ! in_array((string) $e->rm_id, $rms, true)) {
                return false;
            }
            if (! $range($e->resigned, $r->input('resign_from'), $r->input('resign_to'))
                || ! $range($e->lwd, $r->input('lwd_from'), $r->input('lwd_to'))
                || ! $range($e->hr_clear_date, $r->input('hrc_from'), $r->input('hrc_to'))) {
                return false;
            }
            $days = $e->lwd ? (int) \Carbon\Carbon::parse($e->lwd)->diffInDays($today, false) : null;
            if (($r->filled('days_min') && ($days === null || $days < (int) $r->input('days_min')))
                || ($r->filled('days_max') && ($days === null || $days > (int) $r->input('days_max')))) {
                return false;
            }

            return true;
        })->values();
    }

    public function index(Request $request)
    {
        abort_unless(Schema::hasTable('fnf_clearances'), 503, 'Run the database update (Admin > DB setup) first.');
        $tab = in_array($request->input('tab'), ['pre', 'pending', 'cleared'], true) ? $request->input('tab') : 'pending';
        $preReady = self::preReady();
        if ($tab === 'pre' && ! $preReady) {
            $tab = 'pending';
        }
        $companyId = (int) session('company_id', 1);

        // the two sets and the tab counts (an employee is on one tab only)
        $hrDone = $this->employees(null, 'hr_done');
        $pre = $preReady ? $this->employees(null, 'pre') : collect();
        $allIds = $hrDone->pluck('EmployeeID')->merge($pre->pluck('EmployeeID'))->map(fn ($x) => (int) $x)->unique()->values()->all();
        $saved = $this->saved($allIds);
        $isCleared = fn ($e) => (($s = $saved->get((int) $e->EmployeeID)) && $s->status === 'cleared') || (($e->Acc_NOC ?? '') === 'Y');
        $sets = [
            'pre' => $pre->reject($isCleared)->values(),
            'pending' => $hrDone->reject($isCleared)->values(),
            'cleared' => $hrDone->filter($isCleared)->values(),
        ];
        if (! $this->hasSeparationTable()) {
            // staging stand-in: the same separated employees would be on both tabs - keep them on Pre only once started there
            $sets['cleared'] = $hrDone->merge($pre)->unique('EmployeeID')->filter($isCleared)->values();
        }
        $counts = array_map(fn ($c) => $c->count(), $sets);

        $tabEmps = $sets[$tab];
        // filter options come from the whole tab, before filtering
        $options = [
            'dept' => $tabEmps->pluck('department_name')->filter()->unique()->sort()->values()->all(),
            'loc' => $tabEmps->pluck('location')->filter()->unique()->sort()->values()->all(),
            'rm' => $tabEmps->filter(fn ($e) => $e->rm_id && $e->rm_name !== '')->mapWithKeys(fn ($e) => [(string) $e->rm_id => $e->rm_name])->sort()->all(),
        ];
        $emps = $this->filterEmployees($tabEmps, $request);

        $conn = DatabaseSwitcher::getExpenseConnection($companyId) ?: 'expense';
        $prev = session('expense_connection');
        session(['expense_connection' => $conn]);
        $needLedger = $emps->reject(fn ($e) => (($e->Acc_NOC ?? '') === 'Y') && ! (($ss = $saved->get((int) $e->EmployeeID)) && $ss->status === 'cleared'))->pluck('EmployeeID')->map(fn ($x) => (int) $x)->all();
        $ledger = ! $needLedger ? [] : app(\App\Http\Controllers\ExpensePaymentController::class)->computeBatchEmployeeLedgerBalances($needLedger);
        session(['expense_connection' => $prev]);

        $execs = $preReady ? $this->executives() : [];
        $today = now()->toDateString();
        $rows = [];
        foreach ($emps as $e) {
            $s = $saved->get((int) $e->EmployeeID);
            if ($s && $s->status === 'cleared' && $s->working_json) {   // frozen at clearance
                $w = json_decode($s->working_json, true);
            } elseif (! ($s && $s->status === 'cleared') && (($e->Acc_NOC ?? '') === 'Y')) {
                // cleared by Accounts in ESS (old system), no working in Xeasy: nothing to work out (fast list of old exits)
                $w = ['ledger_balance' => 0, 'hold_amount' => 0, 'hold' => [], 'expense_current' => 0, 'expense_previous' => 0, 'expense_other' => 0,
                    'expense_total' => 0, 'months' => [], 'waiting' => 0, 'excluded' => 0, 'lwd' => $e->lwd, 'hard_copy_until' => null, 'ess' => true];
            } else {
                try {
                    $w = FnfCalculator::forEmployee($e, (float) ($ledger[(int) $e->EmployeeID]['total_balance'] ?? 0));
                } catch (\Throwable $ex) {   // one employee's data must not stop the list
                    report($ex);
                    $w = ['ledger_balance' => 0, 'hold_amount' => 0, 'hold' => [], 'expense_current' => 0, 'expense_previous' => 0, 'expense_other' => 0,
                        'expense_total' => 0, 'months' => [], 'waiting' => 0, 'excluded' => 0, 'lwd' => null, 'hard_copy_until' => null, 'error' => true];
                }
            }
            $hr = (float) ($s->hr_amount ?? 0);
            $row = ['e' => $e, 's' => $s, 'w' => $w, 'hr' => $hr, 'final' => FnfCalculator::finalBalance((float) $w['ledger_balance'], (float) $w['expense_total'], $hr),
                'fstatus' => self::financeStatus($s, $e), 'check' => self::checklist($s),
                // Finance clearance done tab (15 Dec 2026): the date Finance cleared (Xeasy), else the Accounts clearance date in ESS
                'fc_date' => ($s && $s->status === 'cleared') ? self::day($s->cleared_at ?? null) : ($e->acc_clear_date ?? null),
                'days' => $e->lwd ? (int) \Carbon\Carbon::parse($e->lwd)->diffInDays(now()->startOfDay(), false) : null,
                'exec' => ($s && ! empty($s->assigned_to)) ? ($execs[$s->assigned_to] ?? $this->userName((int) $s->assigned_to)) : null];
            // Pre-Finance: what is still open on the expense side (stage of every month after the last finished one)
            if ($tab === 'pre') {
                try {
                    $pm = FnfCalculator::pendingMonths($e);
                } catch (\Throwable $ex) {
                    report($ex);
                    $pm = [];
                }
                $row['sub_pending'] = count(array_filter($pm, fn ($p) => ($p['stage'] ?? '') === 'Submission pending'));
                $row['appr_pending'] = count(array_filter($pm, fn ($p) => in_array($p['stage'] ?? '', ['Approval pending', 'Verification pending', 'Hard copy pending'], true)));
                $row['pending_amount'] = array_sum(array_map(fn ($p) => ($p['stage'] ?? '') !== 'No claim submitted' ? (float) ($p['claim'] ?? 0) : 0, $pm));
            }
            $next = $s->next_followup_date ?? null;
            $row['fu'] = ! $next ? 'none' : ($next < $today ? 'overdue' : ($next === $today ? 'today' : 'upcoming'));
            $rows[] = $row;
        }

        // filters that need the working
        $fst = array_values(array_filter((array) $request->input('fstatus', [])));
        $rows = array_values(array_filter($rows, function ($r) use ($request, $fst, $tab) {
            if ($fst && ! in_array($r['fstatus'], $fst, true)) {
                return false;
            }
            if ($tab === 'pre') {
                $sub = $request->input('sub');
                if ($sub === 'pending' && $r['sub_pending'] === 0 || $sub === 'done' && $r['sub_pending'] > 0) {
                    return false;
                }
                $ap = $request->input('appr');
                if ($ap === 'pending' && $r['appr_pending'] === 0 || $ap === 'done' && $r['appr_pending'] > 0) {
                    return false;
                }
                $lr = $request->input('ledger');
                if ($lr === 'pending' && isset($r['check']['ledger_recon']) || $lr === 'done' && ! isset($r['check']['ledger_recon'])) {
                    return false;
                }
            }
            $ex = (string) $request->input('exec', '');
            if ($ex === 'none' && ! empty($r['s']->assigned_to) || ($ex !== '' && $ex !== 'none' && (string) ($r['s']->assigned_to ?? '') !== $ex)) {
                return false;
            }
            $fu = (string) $request->input('fu', '');
            if ($fu !== '' && $r['fu'] !== $fu) {
                return false;
            }
            $from = $request->input('fc_from');
            $to = $request->input('fc_to');
            if ($from || $to) {
                $fc = self::day($r['s']->cleared_at ?? null);
                if (! $fc || ($from && $fc < $from) || ($to && $fc > $to)) {
                    return false;
                }
            }

            return true;
        }));

        // Pre-Finance summary counts (point 53), over the whole tab
        $summary = null;
        if ($tab === 'pre') {
            $summary = ['total' => $counts['pre'], 'sub' => 0, 'appr' => 0, 'ledger' => 0, 'overdue' => 0, 'ready' => 0];
            foreach ($rows as $r) {
                $summary['sub'] += $r['sub_pending'] > 0 ? 1 : 0;
                $summary['appr'] += $r['appr_pending'] > 0 ? 1 : 0;
                $summary['ledger'] += isset($r['check']['ledger_recon']) ? 0 : 1;
                $summary['overdue'] += $r['fu'] === 'overdue' ? 1 : 0;
                $summary['ready'] += $r['fstatus'] === 'ready' ? 1 : 0;
            }
            $summary['filtered'] = count($rows) !== $counts['pre'];
        }

        if ($tab === 'cleared') {   // latest Finance clearance on top (15 Dec 2026); no date (old ESS clearances) last, by LWD
            usort($rows, fn ($a, $b) => [(string) ($b['fc_date'] ?? ''), (string) ($b['e']->lwd ?? '')] <=> [(string) ($a['fc_date'] ?? ''), (string) ($a['e']->lwd ?? '')]);
        }
        if ($request->input('export') === 'csv') {
            return $this->csv($rows, $tab);
        }

        return view('fnf.index', ['rows' => $rows, 'tab' => $tab, 'hrTable' => $this->hasSeparationTable(), 'counts' => $counts,
            'options' => $options, 'execs' => $execs, 'summary' => $summary, 'preReady' => $preReady,
            'statuses' => self::PRE_STATUSES + ['cleared' => 'Finance clearance done'], 'checklist' => self::CHECKLIST,
            'lookback' => (int) config('fnf.pre_lookback_days', 365)]);
    }

    public function show(int $id)
    {
        $e = $this->employees($id, 'any')->first();
        abort_unless($e, 404, 'Employee not in the FNF list.');
        $s = $this->saved([$id])->get($id);
        $w = $s && $s->status === 'cleared' && $s->working_json ? json_decode($s->working_json, true) : FnfCalculator::forEmployee($e);
        $hr = (float) ($s->hr_amount ?? 0);
        $hrDone = ! $this->hasSeparationTable() || ($e->HR_NOC ?? '') === 'Y';
        $stage = (($s && $s->status === 'cleared') || (($e->Acc_NOC ?? '') === 'Y')) ? 'cleared' : ($hrDone ? 'pending' : 'pre');

        // FNF-LIVE-01: claims' status today, month by month, beside the working; links to the month summary sheet
        try {
            $live = FnfCalculator::liveStatus($e, $w['months'] ?? []);
        } catch (\Throwable $ex) {
            report($ex);
            $live = [];
        }

        // FNF-PEND-01 (28 Nov 2026, testing point 47): every open month after the last verified one, stage and who has it
        try {
            $pending = FnfCalculator::pendingMonths($e);
        } catch (\Throwable $ex) {
            report($ex);
            $pending = [];
        }
        $followups = Schema::hasTable('fnf_followups')
            ? DB::table('fnf_followups')->where('company_id', (int) session('company_id', 1))->where('employee_id', $id)->orderByDesc('id')->limit(100)->get()
            : [];

        return response()->json(['e' => $e, 's' => $s, 'w' => $w, 'hr' => $hr, 'live' => $live, 'pending' => $pending, 'summary_url' => route('expense.print.details'), 'company' => (int) session('company_id', 1),   // FNF-SUM-01 (28 Nov 2026, testing point 45): the E-Home summary sheet
            'stage' => $stage, 'pre_ready' => self::preReady(), 'check' => self::checklist($s), 'followups' => $followups,
            'exec_name' => ($s && ! empty($s->assigned_to)) ? $this->userName((int) $s->assigned_to) : null,
            'final' => FnfCalculator::finalBalance((float) $w['ledger_balance'], (float) $w['expense_total'], $hr)]);
    }

    /**
     * Save HR's recovery / payment figure (+ payable to the employee, - recoverable) or mark the Finance clearance;
     * FNF-PRE-01: 'pre' saves the Pre-Finance working (status, assigned executive, checklist), 'followup' adds a follow-up.
     */
    public function save(Request $request, int $id)
    {
        $v = $request->validate([
            'hr_amount' => 'nullable|numeric|between:-99999999,99999999',
            'hr_remark' => 'nullable|string|max:500',
            'action' => 'required|in:save,clear,reopen,pre,followup',
            'remark' => 'nullable|string|max:500',
            'pre_status' => 'nullable|in:'.implode(',', array_keys(self::PRE_STATUSES)),
            'assigned_to' => 'nullable|integer|min:1',
            'checklist' => 'nullable|array',
            'checklist.*' => 'string|in:'.implode(',', array_keys(self::CHECKLIST)),
            'note' => 'required_if:action,followup|nullable|string|max:1000',
            'next_date' => 'nullable|date',
        ]);
        $e = $this->employees($id, 'any')->first();
        abort_unless($e, 404, 'Employee not in the FNF list.');
        $companyId = (int) session('company_id', 1);
        $s = DB::table('fnf_clearances')->where('company_id', $companyId)->where('employee_id', $id)->first();
        if ($s && $s->status === 'cleared' && $v['action'] !== 'reopen') {
            return response()->json(['success' => false, 'message' => 'Finance clearance is already done; reopen it first.'], 422);
        }
        $hrDone = ! $this->hasSeparationTable() || ($e->HR_NOC ?? '') === 'Y';
        if ($v['action'] === 'clear' && ! $hrDone) {
            return response()->json(['success' => false, 'message' => 'HR clearance is not done in ESS yet. The employee moves to Pending Finance clearance once HR clears; the final Finance clearance is done there.'], 422);
        }
        if (in_array($v['action'], ['pre', 'followup'], true) && ! self::preReady()) {
            return response()->json(['success' => false, 'message' => 'Run the database update (Admin > DB setup, change 0040) first.'], 503);
        }
        $user = auth()->user();
        $row = ['company_id' => $companyId, 'employee_id' => $id, 'emp_code' => $e->EmpCode, 'emp_name' => $e->name,
            // FNF-FIX-01 (21 Nov 2026, testing point 2): a blank separation date in HRIMS is 0000-00-00, which the table refuses
            'separation_date' => self::day($e->DateOfSepration),
            'updated_by' => $user->id, 'updated_at' => now()];
        $msg = ['save' => 'Saved.', 'clear' => 'Finance clearance done.', 'reopen' => 'Reopened.', 'pre' => 'Pre-Finance working saved.', 'followup' => 'Follow-up added.'][$v['action']];
        if (in_array($v['action'], ['save', 'clear'], true)) {
            $row['hr_amount'] = round((float) ($v['hr_amount'] ?? ($s->hr_amount ?? 0)), 2);
            $row['hr_remark'] = $v['hr_remark'] ?? ($s->hr_remark ?? null);
        }
        if ($v['action'] === 'clear') {
            try {
                $w = FnfCalculator::forEmployee($e);
            } catch (\Throwable $ex) {
                report($ex);

                return response()->json(['success' => false, 'message' => 'The F&F working could not be made - '.mb_substr($ex->getMessage(), 0, 300)], 500);
            }
            if ($w['waiting'] > 0) {
                return response()->json(['success' => false, 'message' => 'Hard copies are still awaited (until '.date('d-m-Y', strtotime($w['hard_copy_until'])).'); clear after that date.'], 422);
            }
            $row += ['status' => 'cleared', 'cleared_by' => $user->id, 'cleared_at' => now(), 'clear_remark' => $v['remark'] ?? null,
                'ledger_balance' => $w['ledger_balance'], 'hold_amount' => $w['hold_amount'], 'expense_total' => $w['expense_total'],
                'final_balance' => FnfCalculator::finalBalance($w['ledger_balance'], $w['expense_total'], $row['hr_amount']),
                'working_json' => json_encode($w)];
        } elseif ($v['action'] === 'reopen') {
            abort_unless($user->hasRole('Super Admin') || $user->can('payment_section'), 403, 'Only Finance can reopen a clearance.');
            $row += ['status' => 'pending', 'cleared_by' => null, 'cleared_at' => null, 'working_json' => null,
                'clear_remark' => trim('Reopened by '.$user->name.'. '.($v['remark'] ?? ''))];
        } elseif ($v['action'] === 'pre') {
            // checklist: keep when each item was ticked and by whom; unticking removes it
            $old = self::checklist($s);
            $new = [];
            foreach ((array) ($v['checklist'] ?? []) as $k) {
                $new[$k] = $old[$k] ?? (now()->format('Y-m-d H:i').'|'.$user->name);
            }
            $row += ['pre_status' => $v['pre_status'] ?? ($s->pre_status ?? 'not_started'), 'assigned_to' => $v['assigned_to'] ?? null,
                'checklist_json' => json_encode($new), 'pre_started_at' => $s->pre_started_at ?? now()];
            $row['status'] = $s->status ?? 'pending';
        } elseif ($v['action'] === 'followup') {
            $note = trim((string) $v['note']);
            $row += ['last_followup_at' => now(), 'last_followup_note' => mb_substr($note, 0, 1000), 'next_followup_date' => $v['next_date'] ?? null,
                'followup_count' => (int) ($s->followup_count ?? 0) + 1, 'pre_started_at' => $s->pre_started_at ?? now()];
            if (empty($s->pre_status) || $s->pre_status === 'not_started') {
                $row['pre_status'] = 'in_progress';
            }
            $row['status'] = $s->status ?? 'pending';
        } else {
            $row['status'] = $s->status ?? 'pending';
        }
        try {
            DB::transaction(function () use ($s, $row, $v, $companyId, $id, $user) {
                $s ? DB::table('fnf_clearances')->where('id', $s->id)->update($row) : DB::table('fnf_clearances')->insert($row + ['created_at' => now(), 'status' => $row['status'] ?? 'pending']);
                if ($v['action'] === 'followup') {
                    DB::table('fnf_followups')->insert(['company_id' => $companyId, 'employee_id' => $id, 'note' => mb_substr(trim((string) $v['note']), 0, 1000),
                        'next_date' => $v['next_date'] ?? null, 'created_by' => $user->id, 'created_by_name' => $user->name, 'created_at' => now()]);
                }
            });
        } catch (\Throwable $ex) {
            report($ex);
            \Illuminate\Support\Facades\Log::error('FNF save failed', ['employee' => $id, 'action' => $v['action'], 'error' => $ex->getMessage()]);

            return response()->json(['success' => false, 'message' => 'Not saved - '.mb_substr(preg_replace('/\(Connection:.*$/s', '', $ex->getMessage()), 0, 300)], 500);
        }

        return response()->json(['success' => true, 'message' => $msg]);
    }

    private function csv(array $rows, string $tab)
    {
        $name = 'fnf_'.($tab === 'pre' ? 'pre_finance_clearance' : 'finance_clearance').'_'.now()->format('Ymd_His').'.csv';
        $st = self::PRE_STATUSES + ['cleared' => 'Finance clearance done'];
        $dmy = fn ($d) => $d ? date('d-m-Y', strtotime($d)) : '';

        return response()->streamDownload(function () use ($rows, $tab, $st, $dmy) {
            $o = fopen('php://output', 'w');
            $head = ['Emp code', 'Employee', 'Department', 'Location', 'Reporting manager', 'Resignation date', 'Last working day', 'Days since LWD', 'HR clearance date',
                'Ledger balance (held)', 'Payment hold', 'Current month eligible', 'Previous month eligible', 'Other eligible', 'Total expense / payment', 'HR recovery (-) / payment (+)', 'Final balance (+ pay / - recover)',
                'Finance status', 'Assigned executive', 'Checklist done (of '.count(self::CHECKLIST).')', 'Follow-ups', 'Last follow-up', 'Next follow-up', 'Last remark'];
            if ($tab === 'pre') {
                array_splice($head, 17, 0, ['Months not submitted', 'Months awaiting approval / verification', 'Pending claim amount']);
            } elseif ($tab === 'cleared') {
                array_splice($head, 9, 0, ['Finance clearance date']);
            }
            fputcsv($o, $head);
            foreach ($rows as $r) {
                $w = $r['w'];
                $e = $r['e'];
                $s = $r['s'];
                $line = [$e->EmpCode, $e->name, $e->department_name, $e->location, $e->rm_name, $dmy($e->resigned), $dmy($e->lwd), $r['days'], $dmy($e->hr_clear_date),
                    $w['ledger_balance'], $w['hold_amount'], $w['expense_current'], $w['expense_previous'], $w['expense_other'], $w['expense_total'], $r['hr'], $r['final'],
                    $st[$r['fstatus']] ?? $r['fstatus'], $r['exec'], count($r['check']), (int) ($s->followup_count ?? 0), $dmy(self::day($s->last_followup_at ?? null)), $dmy($s->next_followup_date ?? null), $s->last_followup_note ?? ''];
                if ($tab === 'pre') {
                    array_splice($line, 17, 0, [$r['sub_pending'], $r['appr_pending'], $r['pending_amount']]);
                } elseif ($tab === 'cleared') {
                    array_splice($line, 9, 0, [$dmy($r['fc_date'] ?? null)]);
                }
                fputcsv($o, $line);
            }
            fclose($o);
        }, $name, ['Content-Type' => 'text/csv']);
    }
}
