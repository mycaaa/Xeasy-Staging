<?php

namespace App\Http\Controllers\admin;

use App\Http\Controllers\Controller;
use App\Services\Claims\PunchChangeTrack;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** PUNCH-TRACK-01: report of what was changed while punching claims (newest first), with Excel export. */
class PunchChangeReportController extends Controller
{
    private function query(Request $request)
    {
        $conn = (string) session('expense_connection');
        if (! Schema::connection($conn)->hasTable(PunchChangeTrack::TABLE)) {
            PunchChangeTrack::ensureTable($conn);
        }
        $co = (int) session('company_id', 1);
        $hr = \App\Helpers\DatabaseSwitcher::getHrimsDatabaseName($co);
        $from = $request->input('from') ?: now()->subDays(30)->toDateString();
        $to = $request->input('to') ?: now()->toDateString();
        $q = DB::connection($conn)->table(PunchChangeTrack::TABLE.' as p')
            ->leftJoin("{$hr}.hrm_employee as e", 'e.EmployeeID', '=', 'p.employee_id')
            ->leftJoin('claimtype as ct', 'ct.ClaimId', '=', 'p.claim_id')
            ->where('p.company_id', $co)
            ->whereBetween('p.created_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->select('p.*', 'e.EmpCode', DB::raw("TRIM(CONCAT_WS(' ', e.Fname, e.Lname)) AS emp_name"), 'ct.ClaimName');
        if ($s = trim((string) $request->input('emp'))) {
            $q->where(fn ($w) => $w->where('e.EmpCode', $s)->orWhere('e.Fname', 'like', "%{$s}%"));
        }
        if ($b = trim((string) $request->input('by'))) {
            $q->where('p.changed_by_name', 'like', "%{$b}%");
        }
        if ($m = $request->input('mode')) {
            $q->where('p.mode', $m);
        }
        if ($e = (int) $request->input('expid')) {
            $q->where('p.exp_id', $e);
        }

        return [$q->orderByDesc('p.created_at')->orderByDesc('p.id'), $from, $to];
    }

    /**
     * AMOUNT-ORIG-01 (17 Dec 2026, testing point 133): claims whose Filled Amount was changed while punching and now differs
     * from what the employee uploaded - original (first value before any punching change), revised (the claim's amount
     * now), difference, punching remark, who changed it last and when. From the punching change log (kept since 7 Nov 2026).
     */
    public function amountRows(Request $request): array
    {
        $conn = (string) session('expense_connection');
        $co = (int) session('company_id', 1);
        $y = (int) session('year_id');
        $from = $request->input('from') ?: now()->subDays(30)->toDateString();
        $to = $request->input('to') ?: now()->toDateString();
        if (! Schema::connection($conn)->hasTable(PunchChangeTrack::TABLE) || ! Schema::connection($conn)->hasTable("y{$y}_expenseclaims")) {
            return [[], $from, $to];
        }
        $db = DB::connection($conn);
        $ids = $db->table(PunchChangeTrack::TABLE)->where('company_id', $co)->where('year_id', $y)->where('field', 'Claim: FilledTAmt')
            ->whereBetween('created_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->groupBy('exp_id')->selectRaw('exp_id, MIN(id) first_id, MAX(id) last_id, COUNT(*) times')->get();
        if ($ids->isEmpty()) {
            return [[], $from, $to];
        }
        $logs = $db->table(PunchChangeTrack::TABLE)->whereIn('id', $ids->pluck('first_id')->merge($ids->pluck('last_id'))->unique()->all())->get()->keyBy('id');
        $claims = $db->table("y{$y}_expenseclaims")->whereIn('ExpId', $ids->pluck('exp_id')->all())
            ->get(['ExpId', 'CrBy', 'ClaimId', 'ClaimMonth', 'BillDate', 'FilledTAmt', 'OrigFilledTAmt', 'Remark', 'ClaimStatus'])->keyBy('ExpId');
        $hr = \App\Helpers\DatabaseSwitcher::getHrimsDatabaseName($co);
        $emps = DB::connection($conn)->table("{$hr}.hrm_employee")->whereIn('EmployeeID', $claims->pluck('CrBy')->unique()->all())
            ->get(['EmployeeID', 'EmpCode', 'Fname', 'Lname'])->keyBy('EmployeeID');
        $heads = $db->table('claimtype')->pluck('ClaimName', 'ClaimId');
        $emp = trim((string) $request->input('emp'));
        $out = [];
        foreach ($ids as $i) {
            $c = $claims[$i->exp_id] ?? null;
            if (! $c || $c->ClaimStatus === 'Deactivate') {
                continue;
            }
            $orig = (float) ($logs[$i->first_id]->old_value ?? $c->OrigFilledTAmt ?? 0);   // the value before the first punching change
            $now = (float) $c->FilledTAmt;
            if (abs($orig - $now) < 0.005) {
                continue;   // only claims whose amount now differs from what was uploaded
            }
            $e = $emps[$c->CrBy] ?? null;
            $name = $e ? trim($e->Fname.' '.$e->Lname) : '';
            if ($emp !== '' && ! (($e->EmpCode ?? '') === $emp || stripos($name, $emp) !== false)) {
                continue;
            }
            $last = $logs[$i->last_id] ?? null;
            $out[] = ['exp_id' => (int) $c->ExpId, 'emp_code' => $e->EmpCode ?? '', 'emp_name' => $name, 'head' => $heads[$c->ClaimId] ?? $c->ClaimId,
                'month' => (int) $c->ClaimMonth, 'bill_date' => $c->BillDate, 'original' => $orig, 'revised' => $now, 'difference' => $now - $orig,
                'remark' => trim((string) $c->Remark), 'times' => (int) $i->times, 'by' => $last->changed_by_name ?? '', 'at' => $last->created_at ?? null];
        }
        usort($out, fn ($a, $b) => strcmp((string) $b['at'], (string) $a['at']));

        return [$out, $from, $to];
    }

    public function amounts(Request $request)
    {
        [$rows, $from, $to] = $this->amountRows($request);

        return view('reports.punch-amount-changes', compact('rows', 'from', 'to'));
    }

    public function amountsExport(Request $request)
    {
        [$rows] = $this->amountRows($request);
        $data = array_map(fn ($r) => [$r['at'] ? \Carbon\Carbon::parse($r['at'])->format('d-m-Y H:i') : '', $r['emp_code'], $r['emp_name'], $r['exp_id'], $r['head'],
            $r['month'], $r['bill_date'], $r['original'], $r['revised'], $r['difference'], $r['remark'], $r['by'], $r['times']], $rows);
        $export = new class($data) implements \Maatwebsite\Excel\Concerns\FromArray, \Maatwebsite\Excel\Concerns\WithHeadings, \Maatwebsite\Excel\Concerns\ShouldAutoSize
        {
            public function __construct(private array $rows) {}

            public function array(): array
            {
                return $this->rows;
            }

            public function headings(): array
            {
                return ['Modified on', 'Emp code', 'Employee', 'ExpId', 'Head', 'Month', 'Bill date', 'Uploaded amount (employee)', 'Punched amount (now)',
                    'Difference', 'Reason / punching remark', 'Modified by', 'Times changed'];
            }
        };

        return \Maatwebsite\Excel\Facades\Excel::download($export, 'Punching_Amount_Changes_'.now()->format('Ymd_His').'.xlsx');
    }

    public function index(Request $request)
    {
        [$q, $from, $to] = $this->query($request);
        $rows = $q->paginate(100)->withQueryString();

        return view('reports.punch-change-report', compact('rows', 'from', 'to'));
    }

    public function export(Request $request)
    {
        [$q] = $this->query($request);
        $data = $q->limit(50000)->get()->map(fn ($r) => [
            \Carbon\Carbon::parse($r->created_at)->format('d-m-Y H:i'), $r->EmpCode, $r->emp_name, $r->exp_id, $r->ClaimName ?? $r->claim_id,
            $r->claim_month, $r->field, $r->old_value, $r->new_value, $r->mode === 'first_punch' ? 'First punch' : 'Re-punch', $r->changed_by_name,
        ])->all();
        $export = new class($data) implements \Maatwebsite\Excel\Concerns\FromArray, \Maatwebsite\Excel\Concerns\WithHeadings, \Maatwebsite\Excel\Concerns\ShouldAutoSize
        {
            public function __construct(private array $rows) {}

            public function array(): array
            {
                return $this->rows;
            }

            public function headings(): array
            {
                return ['Changed on', 'Emp code', 'Employee', 'ExpId', 'Head', 'Month', 'Field', 'Old value', 'New value', 'Type', 'Changed by'];
            }
        };

        return \Maatwebsite\Excel\Facades\Excel::download($export, 'Punching_Change_Track_'.now()->format('Ymd_His').'.xlsx');
    }
}
