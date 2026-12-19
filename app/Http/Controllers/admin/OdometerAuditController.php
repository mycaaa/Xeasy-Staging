<?php

namespace App\Http\Controllers\admin;

use App\Http\Controllers\Controller;
use App\Services\Odometer\OdometerAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * ODO-AUDIT-01 (18 Dec 2026, point 154): Odometer Audit & Exception Monitoring (phase 1). Read only.
 */
class OdometerAuditController extends Controller
{
    private const PER_PAGE = 200;

    public function index(Request $request)
    {
        @ini_set('memory_limit', '512M');
        @set_time_limit(180);
        $companies = match ((string) $request->input('company', 'all')) {
            '1' => [1], '11' => [11], default => [1, 11],
        };
        $month = $request->has('month') ? (int) $request->input('month') : (int) now('Asia/Kolkata')->month;   // 0 = the whole year
        $type = array_key_exists((string) $request->input('type'), OdometerAudit::TYPES) ? (string) $request->input('type') : null;
        $risk = in_array($request->input('risk'), ['High', 'Medium', 'Low'], true) ? (string) $request->input('risk') : null;
        $empText = trim((string) $request->input('emp', ''));
        $empId = null;
        if ($empText !== '') {
            // the exact code first (VVNR codes start with V: V1199); a plain number is a VNR code
            $find = fn (string $code) => (int) DB::connection('hrims')->table('hrm_employee')->where('EmpCode', $code)
                ->when(count($companies) === 1, fn ($q) => $q->where('CompanyId', $companies[0]))->orderByDesc('EmployeeID')->value('EmployeeID');
            $empId = $find(strtoupper($empText)) ?: (ctype_digit($empText) ? 0 : $find(ltrim($empText, 'Vv'))) ?: -1;
        }
        $years = OdometerAudit::years((string) (session('expense_connection') ?: 'expense'), (int) session('year_id'));

        // SCREEN-SPEED-19D: the checks read every odometer claim of the year (7-9 s); the result is kept 10 minutes, so
        // paging, filters and the CSV export are instant. 'Refresh' (refresh=1) runs it again.
        $cacheKey = 'odo-audit:'.md5(json_encode([$companies, $years, $month, $empId]));
        if ($request->boolean('refresh')) {
            \Illuminate\Support\Facades\Cache::forget($cacheKey);
        }
        $all = $empId === -1 ? [] : \Illuminate\Support\Facades\Cache::remember($cacheKey, 600,
            fn () => OdometerAudit::run($companies, $years, $month ?: null, $empId ?: null));
        $cards = array_fill_keys(array_keys(OdometerAudit::TYPES), 0);
        foreach ($all as $r) {
            $cards[$r['type']]++;
        }
        $rows = array_values(array_filter($all, fn ($r) => (! $type || $r['type'] === $type) && (! $risk || $r['risk'] === $risk)));
        unset($all);

        // names of the employees shown
        $names = [];
        $ids = array_unique(array_merge(array_column($rows, 'emp_id'), array_column($rows, 'm_emp_id')));
        foreach (array_chunk(array_filter($ids), 1000) as $chunk) {
            foreach (DB::connection('hrims')->table('hrm_employee as e')->leftJoin('hrm_employee_general as g', 'g.EmployeeID', '=', 'e.EmployeeID')
                ->leftJoin('core_departments as d', 'd.id', '=', 'g.DepartmentId')->whereIn('e.EmployeeID', $chunk)
                ->get(['e.EmployeeID', 'e.EmpCode', 'e.CompanyId', DB::raw("TRIM(CONCAT_WS(' ', e.Fname, e.Sname, e.Lname)) n"), 'd.department_name']) as $e) {
                $names[(int) $e->EmployeeID] = ['code' => (string) $e->EmpCode, 'name' => preg_replace('/\s+/', ' ', (string) $e->n), 'dept' => (string) $e->department_name];
            }
        }

        if ($request->input('export') === 'csv') {
            return $this->csv($rows, $names);
        }

        $page = max(1, (int) $request->input('page', 1));
        $total = count($rows);
        $rows = array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE);

        return view('admin.odometer_audit', [
            'rows' => $rows, 'names' => $names, 'cards' => $cards, 'total' => $total, 'page' => $page, 'pages' => (int) max(1, ceil($total / self::PER_PAGE)),
            'types' => OdometerAudit::TYPES, 'type' => $type, 'risk' => $risk, 'month' => $month, 'company' => (string) $request->input('company', 'all'),
            'emp' => $empText, 'empNotFound' => $empId === -1, 'fy' => DB::connection(session('expense_connection') ?: 'expense')->table('financialyear')->where('YearId', (int) session('year_id'))->value('Year'),
        ]);
    }

    private function csv(array $rows, array $names)
    {
        $head = ['Audit Exception ID', 'Exception Type', 'Risk Level', 'Employee Code', 'Employee Name', 'Company', 'Department', 'Vehicle Registration',
            'Expense ID', 'Bill Date', 'Upload Date', 'Opening', 'Closing', 'KM', 'Claim Status', 'Claimed Amount',
            'Matched Company', 'Matched Employee', 'Matched Expense ID', 'Matched Bill Date', 'Matched Readings', 'Details'];

        return response()->streamDownload(function () use ($rows, $names, $head) {
            $f = fopen('php://output', 'w');
            fwrite($f, "\xEF\xBB\xBF");
            fputcsv($f, $head);
            foreach ($rows as $r) {
                $e = $names[$r['emp_id']] ?? ['code' => $r['emp_id'], 'name' => '', 'dept' => ''];
                $m = $r['m_emp_id'] ? ($names[$r['m_emp_id']] ?? ['code' => $r['m_emp_id'], 'name' => '']) : null;
                fputcsv($f, [self::auditId($r), $r['type_label'], $r['risk'], $e['code'], $e['name'], $r['company'], $e['dept'], $r['vehicle'],
                    $r['exp_id'], $r['bill_date'], $r['upload_date'], $r['opening'], $r['closing'], $r['km'], $r['status'], $r['amount'],
                    $r['m_company'], $m ? trim($m['code'].' '.$m['name']) : '', $r['m_exp_id'] ?: '', $r['m_bill_date'], $r['m_readings'], $r['detail']]);
            }
            fclose($f);
        }, 'Odometer_Audit_'.now('Asia/Kolkata')->format('Y-m-d_His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** A stable id for an exception: type + company + ExpId (+ the matched ExpId). */
    public static function auditId(array $r): string
    {
        $t = ['duplicate_reading' => 'DR', 'same_photo_file' => 'PF', 'overlap' => 'OV', 'sequence' => 'SQ', 'ocr_mismatch' => 'PR'][$r['type']] ?? 'EX';

        return $t.'-'.$r['company'].'-'.$r['exp_id'].($r['m_exp_id'] ? '-'.$r['m_exp_id'] : '');
    }
}
