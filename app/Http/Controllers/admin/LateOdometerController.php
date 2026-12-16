<?php

namespace App\Http\Controllers\admin;

use App\Http\Controllers\Controller;
use App\Services\Odometer\LateOdometer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * ODO-LATE-01 (2 Dec 2026, testing point 63): Verifier > Late Odometer - Pending Manual Punching.
 * Monthly, employee-wise view of late odometer uploads (1 / 2 / 3 / 4+ days late) with Punch All per employee.
 * See App\Services\Odometer\LateOdometer for the rule.
 */
class LateOdometerController extends Controller
{
    private function ctx(): array
    {
        $companyId = (int) session('company_id', 1);
        $conn = (string) (session('expense_connection') ?: \App\Helpers\DatabaseSwitcher::getExpenseConnection($companyId));
        $yearId = (int) session('year_id');
        $fyStart = (int) substr((string) session('year_value', ''), 0, 4) ?: (int) (now()->month >= 4 ? now()->year : now()->year - 1);

        return [$companyId, $conn, $yearId, $fyStart];
    }

    /** The 12 months of the session's financial year: [month => 'Apr 2026', ...] in order. */
    private function months(int $fyStart): array
    {
        $out = [];
        for ($i = 0; $i < 12; $i++) {
            $d = \Carbon\Carbon::create($fyStart, 4, 1)->addMonths($i);
            $out[(int) $d->month] = $d->format('M Y');
        }

        return $out;
    }

    private function departments(): array
    {
        try {
            return DB::connection('hrims')->table(LateOdometer::hrims().'.core_departments')->where('is_active', '1')
                ->orderBy('department_name')->pluck('department_name', 'id')->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** Filtered data for the month: [cards, rows (one per employee), employee list]. */
    private function build(Request $request, string $conn, int $yearId, int $month): array
    {
        $dept = (string) $request->input('dept', 'all');
        $emp = (int) $request->input('emp', 0);
        $hrims = LateOdometer::hrims();
        $all = LateOdometer::claims($conn, $yearId, $month, null, false);
        $depts = $this->departments();
        $inDept = function ($c) use ($dept) {
            if ($dept === 'scm') {
                return $c->grp === 'scm';
            }
            if ($dept === 'other') {
                return $c->grp === 'other';
            }
            if (str_starts_with($dept, 'd')) {
                return (int) $c->DepartmentId === (int) substr($dept, 1);
            }

            return true;
        };
        $scoped = $all->filter($inDept);
        $empIds = $scoped->pluck('CrBy')->unique()->values()->all();
        $people = $empIds ? DB::connection('hrims')->table($hrims.'.hrm_employee')->whereIn('EmployeeID', $empIds)
            ->get(['EmployeeID', 'EmpCode', DB::raw("TRIM(CONCAT(COALESCE(Fname,''), ' ', COALESCE(Sname,''), ' ', COALESCE(Lname,''))) as name")])
            ->keyBy('EmployeeID') : collect();
        $employeeList = $people->sortBy('name')->map(fn ($p) => ['id' => (int) $p->EmployeeID, 'label' => trim($p->EmpCode.' - '.preg_replace('/\s+/', ' ', $p->name))])->values()->all();
        if ($emp) {
            $scoped = $scoped->where('CrBy', $emp);
        }
        $late = $scoped->filter(fn ($c) => (int) $c->gap > (int) $c->allowed);
        $holds = $late->isEmpty() ? collect() : DB::connection(LateOdometer::home())->table('odo_late_uploads')->where('conn', $conn)->where('year_id', $yearId)
            ->whereIn('exp_id', $late->pluck('ExpId')->all())->get()->keyBy('exp_id');
        $from = LateOdometer::effectiveDate();
        $rows = [];
        foreach ($late->groupBy('CrBy') as $eid => $list) {
            $p = $people[$eid] ?? null;
            $first = $list->first();
            $b = ['1' => 0, '2' => 0, '3' => 0, '4' => 0];
            $details = [];
            $pending = 0;
            $waiting = 0;
            foreach ($list->sortBy('BillDate') as $c) {
                $b[LateOdometer::bucket((int) $c->gap)]++;
                $h = $holds[$c->ExpId] ?? null;
                $appr = strtoupper((string) ($c->approval ?? ''));
                // point 99 (13 Dec 2026): every late entry stays visible here with its approval stage; Punch All punches
                // only those that need no approval or are approved
                if ($h && $h->status === 'pending' && $appr === 'P') {
                    $waiting++;
                    $st = ['Late upload - pending approval', 'wait'];
                } elseif ($h && $h->status === 'pending') {
                    $pending++;
                    $st = [$appr === 'A' ? 'Late upload - approved, pending manual punching' : 'Pending manual punching', 'pend'];
                } elseif ($h && $h->status === 'rejected') {
                    $st = ['Late upload - rejected', 'muted'];
                } elseif ($h && $h->status === 'punched') {
                    $st = ['Punched '.\Carbon\Carbon::parse($h->punched_at)->format('d-m-Y H:i'), 'done'];
                } elseif ($h && $h->status === 'to_verify') {
                    // ODO-AUTO-01 (point 65): a check failed at Punch All - this entry alone went to Verify (Running Km)
                    $st = ['Sent to Verify (Running Km): '.$h->last_error, 'pend'];
                } elseif ($h) {
                    $st = ['Not needed ('.lcfirst((string) ($h->last_error ?: 'claim removed')).')', 'muted'];
                } elseif (! $from || substr((string) $c->CrDate, 0, 10) < $from) {
                    $st = ['Before the control started', 'muted'];
                } else {
                    $st = ['Already '.strtolower((string) $c->ClaimStatus), 'muted'];
                }
                $details[] = ['exp' => (int) $c->ExpId, 'travel' => \Carbon\Carbon::parse($c->BillDate)->format('d-M-Y'), 'upload' => \Carbon\Carbon::parse($c->CrDate)->format('d-M-Y'),
                    'days' => (int) $c->gap, 'km' => (int) round((float) $c->TotKm), 'status' => $st[0], 'tone' => $st[1],
                    'error' => $h && $h->status === 'pending' && $appr !== 'P' ? $h->last_error : null];
            }
            $rows[] = ['emp' => (int) $eid, 'code' => $p->EmpCode ?? $eid, 'name' => $p ? preg_replace('/\s+/', ' ', $p->name) : 'Employee '.$eid,
                'dept' => $first->grp === 'scm' ? 'Supply Chain'.(($depts[(int) $first->DepartmentId] ?? '') ? ' - '.$depts[(int) $first->DepartmentId] : '') : ($depts[(int) $first->DepartmentId] ?? '-'),
                'total' => $list->count(), 'b' => $b, 'pending' => $pending, 'waiting' => $waiting, 'details' => $details];
        }
        // most late uploads on top
        usort($rows, fn ($a, $b) => [$b['total'], $b['pending']] <=> [$a['total'], $a['pending']] ?: strcmp($a['name'], $b['name']));
        $cards = ['employees' => $scoped->pluck('CrBy')->unique()->count(), 'late_employees' => count($rows), 'late_uploads' => $late->count(),
            'pending' => array_sum(array_column($rows, 'pending')), 'waiting' => array_sum(array_column($rows, 'waiting'))];

        return [$cards, $rows, $employeeList];
    }

    public function index(Request $request)
    {
        if (! LateOdometer::ready()) {   // 16 Dec 2026: say why instead of a bare 503
            $db = '';
            try {
                $db = (string) \Illuminate\Support\Facades\DB::connection(LateOdometer::home())->getDatabaseName();
                \Illuminate\Support\Facades\DB::connection(LateOdometer::home())->getPdo();
                $has = \Illuminate\Support\Facades\Schema::connection(LateOdometer::home())->hasTable('odo_late_uploads');
                [$why, $fix] = ! $has ? ['The late odometer tables are not in the database yet.', 'Run Settings > DB setup.']
                    : ['Late odometer handling is switched off (odo_late_settings is not active).', 'Switch it on in Odometer Policy & Approval Settings > defaults, or ask IT.'];
            } catch (\Throwable $e) {
                [$why, $fix] = ['The database could not be reached just now.', 'Try again in a minute; if it keeps happening, tell IT (database connection).'];
            }

            return response()->view('admin.odo_unavailable', ['title' => 'Late odometer uploads', 'why' => $why, 'fix' => $fix,
                'company' => [1 => 'VNR', 3 => 'Nursery', 11 => 'VVNR'][(int) session('company_id', 1)] ?? 'company', 'db' => $db ?: LateOdometer::home()]);
        }
        [$companyId, $conn, $yearId, $fyStart] = $this->ctx();
        $months = $this->months($fyStart);
        $month = (int) $request->input('month', 0);
        if (! isset($months[$month])) {
            $month = isset($months[(int) now()->month]) && now()->between(\Carbon\Carbon::create($fyStart, 4, 1), \Carbon\Carbon::create($fyStart + 1, 3, 31)->endOfDay())
                ? (int) now()->month : 3;
        }
        LateOdometer::sync($conn, $yearId, $month);
        [$cards, $rows, $employees] = $this->build($request, $conn, $yearId, $month);
        $settings = LateOdometer::settings();

        return view('verifier.late_odometer', [
            'months' => $months, 'month' => $month, 'cards' => $cards, 'rows' => $rows, 'employees' => $employees, 'departments' => $this->departments(),
            'dept' => (string) $request->input('dept', 'all'), 'emp' => (int) $request->input('emp', 0), 'settings' => $settings,
        ]);
    }

    /** Employees for the employee filter when the department changes. */
    public function employees(Request $request)
    {
        abort_unless(LateOdometer::ready(), 503);
        [, $conn, $yearId, $fyStart] = $this->ctx();
        $month = (int) $request->input('month', now()->month);
        $request->merge(['emp' => 0]);
        [, , $employees] = $this->build($request, $conn, $yearId, $month);

        return response()->json(['employees' => $employees]);
    }

    /** Punch All for one or more employees for the month. */
    public function punch(Request $request)
    {
        abort_unless(LateOdometer::ready(), 503);
        $v = $request->validate(['month' => 'required|integer|min:1|max:12', 'emp' => 'required|array|min:1|max:200', 'emp.*' => 'integer|min:1']);
        [, $conn, $yearId] = $this->ctx();
        \App\Services\Retention\RecordRetention::assertWritable($conn, $yearId, 'Punching late odometer uploads');
        $actorEmp = (int) (session('employee_id') ?? session('EmployeeID') ?? 0);
        $result = [];
        foreach (array_unique(array_map('intval', $v['emp'])) as $empId) {
            $r = LateOdometer::punchAll($conn, $yearId, $empId, (int) $v['month'], (int) auth()->id(), $actorEmp);
            $result[] = ['emp' => $empId, 'ok' => $r['ok'], 'failed' => $r['failed'], 'skipped' => $r['skipped'], 'to_verify' => $r['to_verify'] ?? []];
        }

        return response()->json(['success' => true, 'result' => $result,
            'punched' => array_sum(array_map(fn ($x) => count($x['ok']), $result)), 'failed' => array_sum(array_map(fn ($x) => count($x['failed']), $result)),
            'to_verify' => array_sum(array_map(fn ($x) => count($x['to_verify']), $result))]);
    }
}
