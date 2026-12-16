<?php

namespace App\Services\Btc;

use App\Models\BtcCase;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * BTC-FOCUS-01 (20 Nov 2026, tracker tab "Data Punching Form & Finance approval screens", items 7 and 8).
 *
 *  jv   - Focus JV import for the vendor bill (one row per employee / pax, amount split), DocNo JV/BTC/<FY>/0001
 *  ejv  - Focus Employee JV import (expense booking to the ledger), DocNo EJV/BTC/<FY>/0001, made with the vendor JV
 *         at Focus Export on the Punch Screen; none for a guest's share (BTC-JV-34, 27 Nov 2026)
 *  bank - Focus Bank Payment (non cheque) import of the payments Treasury recorded, DocNo BP/BTC/<FY>/0001
 *
 * Employee values come from HRIMS by employee code (never by name); ledger / sub-ledger codes from config
 * btc.focus_export (the codes written in the tracker). A case that fails a check is listed with the reason and gets
 * no document number; nothing is guessed.
 */
class BtcFocusExport
{
    // BTC-FOCUS-03 (20 Nov 2026): columns exactly as the samples Finance shared ("Jv import template Dt.09.10.26",
    // "employee jv import Dt.09.10.26", Treasury "Advance Sheet 22-10-2026" > Payment Export)
    // BTC-FOCUS-05 (25 Nov 2026, testing point 19): the Focus import sheet in this column order
    public const JV_COLS = ['DocNo', 'Date', 'Time', 'Business Entity', 'TDS JVNo', 'Reverse Charge [Yn]', 'Bill No', 'Bill Date', 'Department', 'Cost Center',
        'Business Unit', 'Activity', 'Location', 'State', 'Category', 'Crop', 'Region', 'Function', 'FC-Vertical', 'Sub Department', 'Zone',
        'DrAccount', 'CrAccount', 'Amount', 'Narration', 'Reference', 'TDS Bill Amount', 'TDS', 'TDS Per.'];

    public const EJV_COLS = ['DocNo', 'Date', 'Account (EC)', 'Business Entity', 'Region', 'Business Unit', 'sNarration', 'ActMonths', 'LB', 'Crop',
        'Department', 'Location', 'Activity', 'Category', 'Subledger', 'State', 'Function', 'FC-Vertical', 'Sub Department', 'Zone', 'LEDGER', 'Amount'];

    public const BANK_COLS = ['DocNo', 'Date', 'Time', 'CashBankAC', 'TDS JVNo', 'Narration', 'Cheque No', 'Transactiontype Code', 'Activity', 'Category',
        'Region', 'Crop', 'Farm', 'Business Entity', 'Cost Center', 'Department', 'PMT Category', 'Business Unit', 'Location', 'State', 'Function',
        'FC-Vertical', 'Sub Department', 'Zone', 'Account', 'Amount', 'Reference', 'Remarks', 'TDS Bill Amount', 'TDS', 'BRSUser'];

    /** Date formats per file, as in the samples. */
    public const DATE_FORMATS = ['jv' => ['Date' => 'dd/mm/yy', 'Bill Date' => 'dd/mm/yyyy'], 'ejv' => ['Date' => 'dd/mm/yyyy'], 'bank' => ['Date' => 'dd-mm-yyyy']];

    private static array $empCache = [];

    public static function ready(): bool
    {
        return Schema::hasColumn('btc_cases', 'focus_jv_doc') && Schema::hasTable('btc_doc_series');
    }

    /** Point 96 section 24: Focus export control (batches and each bill's accounting status) is in the database. */
    public static function hasControl(): bool
    {
        return Schema::hasColumn('btc_cases', 'focus_status') && Schema::hasTable('btc_focus_batches');
    }

    public const STATUSES = ['generated' => 'Generated (DocNo given)', 'exported' => 'Exported (in a downloaded file)', 'posted' => 'Posted in Focus',
        'failed' => 'Failed in Focus', 'reversed' => 'Reversed'];

    /**
     * Point 96 section 24 (15 Dec 2026): a downloaded Focus import file kept as a batch - its bills, rows, amount and
     * DocNos; the bills in it become "exported" (never "posted": only Finance confirms posting). A posted or reversed
     * bill keeps its status.
     */
    public static function recordBatch(string $kind, string $file, $cases, array $rows, array $cols, bool $redownload): ?int
    {
        if (! self::hasControl() || ! $rows) {
            return null;
        }
        $cases = collect($cases)->filter()->unique('id')->values();
        $ai = array_search('Amount', $cols, true);
        $di = array_search('DocNo', $cols, true);
        $u = auth()->user();
        $id = DB::table('btc_focus_batches')->insertGetId(['company_id' => (int) ($cases->first()->company_id ?? session('company_id', 1)), 'kind' => $kind,
            'file_name' => mb_substr($file, 0, 120), 'cases_count' => $cases->count(), 'rows_count' => count($rows),
            'amount' => $ai === false ? 0 : round(array_sum(array_map(fn ($r) => (float) ($r[$ai] ?? 0), $rows)), 2),
            'case_ids' => json_encode($cases->pluck('id')->all()), 'docs' => json_encode($di === false ? [] : array_values(array_unique(array_filter(array_map(fn ($r) => (string) ($r[$di] ?? ''), $rows))))),
            'redownload' => $redownload, 'created_by' => $u->id ?? null, 'created_by_name' => $u->name ?? 'system', 'created_at' => now(), 'updated_at' => now()]);
        $ejvDocs = array_search('LEDGER', $cols, true) !== false || $kind === 'day' || $kind === 'ejv';
        foreach ($cases as $c) {
            $upd = ['focus_batch_id' => $id];
            if ($ejvDocs && $c->focus_ejv_doc && Schema::hasColumn('btc_cases', 'ejv_status') && ! in_array($c->ejv_status, ['posted'], true)) {
                $upd += ['ejv_status' => 'exported', 'ejv_status_at' => now()];   // point 97: the Employee JV is in the file too
            }
            if (! in_array($c->focus_status, ['posted', 'reversed'], true)) {
                $upd += ['focus_status' => 'exported', 'focus_status_at' => now(), 'focus_status_by' => $u->name ?? 'system'];
            }
            BtcCase::whereKey($c->id)->update($upd);
            \App\Models\BtcCaseLog::create(['btc_case_id' => $c->id, 'action' => 'focus_file', 'from_status' => $c->status, 'to_status' => $c->status,
                'remark' => 'In Focus file '.$file.' (batch '.$id.($redownload ? ', downloaded again - same DocNo' : '').')', 'user_id' => $u->id ?? null, 'user_name' => $u->name ?? 'system']);
        }

        return $id;
    }

    /**
     * Point 96 section 24: Finance records what happened in Focus - posted, failed (with the reason, to correct and
     * download again with the same DocNo) or reversed (with the reason). Returns how many bills changed.
     */
    public static function setStatus(array $ids, string $status, string $note, $user): int
    {
        if (! self::hasControl() || ! isset(self::STATUSES[$status]) || in_array($status, ['generated', 'exported'], true)) {
            throw new \RuntimeException('Choose posted, failed or reversed.');
        }
        if ($status !== 'posted' && trim($note) === '') {
            throw new \RuntimeException('Give the reason.');
        }
        $from = ['posted' => ['exported', 'failed'], 'failed' => ['exported', 'generated'], 'reversed' => ['posted']][$status];
        $n = 0;
        foreach (BtcCase::whereIn('id', $ids)->whereNotNull('focus_jv_doc')->get() as $c) {
            if (! in_array((string) $c->focus_status, $from, true)) {
                continue;
            }
            BtcCase::whereKey($c->id)->update(['focus_status' => $status, 'focus_status_at' => now(), 'focus_status_by' => $user->name ?? 'system',
                'focus_status_note' => mb_substr(trim($note), 0, 500) ?: null]);
            \App\Models\BtcCaseLog::create(['btc_case_id' => $c->id, 'action' => 'focus_'.$status, 'from_status' => $c->status, 'to_status' => $c->status,
                'remark' => 'Focus '.$c->focus_jv_doc.': '.self::STATUSES[$status].(trim($note) !== '' ? ' - '.trim($note) : ''), 'user_id' => $user->id ?? null, 'user_name' => $user->name ?? 'system']);
            $n++;
        }

        return $n;
    }

    /** Financial year label "2026-27" for a date (April to March). */
    public static function fy($date): string
    {
        $d = Carbon::parse($date ?: now());
        $y = $d->month >= 4 ? $d->year : $d->year - 1;

        return $y.'-'.substr((string) ($y + 1), -2);
    }

    /** Next number of a series, e.g. JV/BTC/2026-27/0007 (locked, so two exports never share a number). */
    public static function nextDoc(string $pattern, $date, int $companyId): string
    {
        $series = str_replace('{fy}', self::fy($date), $pattern);

        return DB::transaction(function () use ($series, $companyId) {
            $row = DB::table('btc_doc_series')->where('company_id', $companyId)->where('series', $series)->lockForUpdate()->first();
            if (! $row) {
                DB::table('btc_doc_series')->insert(['company_id' => $companyId, 'series' => $series, 'last_no' => 0, 'created_at' => now(), 'updated_at' => now()]);
                $row = DB::table('btc_doc_series')->where('company_id', $companyId)->where('series', $series)->lockForUpdate()->first();
            }
            $n = (int) $row->last_no + 1;
            DB::table('btc_doc_series')->where('id', $row->id)->update(['last_no' => $n, 'updated_at' => now()]);

            return $series.str_pad((string) $n, 4, '0', STR_PAD_LEFT);
        });
    }

    /** "26-27" for a date. */
    public static function fyShort($date): string
    {
        [$a, $b] = explode('-', self::fy($date));

        return substr($a, -2).'-'.$b;
    }

    /**
     * BTC-FOCUS-05: JV/BTC/26-27/2511/0026 - financial year, day and month of the import, then a number that runs through
     * the whole financial year (the day part does not restart it).
     */
    public static function nextJvDoc($date, int $companyId): string
    {
        $pattern = (string) config('btc.focus_export.vendor_doc', 'JV/BTC/{fys}/{ddmm}/');
        $series = 'JVBTC/'.self::fy($date).'/';   // one counter per financial year
        $n = substr(self::nextDoc($series, $date, $companyId), -4);

        return strtr($pattern, ['{fys}' => self::fyShort($date), '{fy}' => self::fy($date), '{ddmm}' => Carbon::parse($date ?: now())->format('dm')]).$n;
    }

    /**
     * Point 96 section 17 (15 Dec 2026): Employee BTC account = "BTC-" + the employee's own Focus code - E-series
     * (VNR) as E + 4 digits (BTC-E0423), V-series (VVNR) as V + the number unpadded (BTC-V2551, BTC-V321), as in the
     * Travel Desk import sheet and the posted JVs. A V-series employee is never turned into E-series.
     */
    public static function employeeAccount(string $empCode, ?string $entity = null): string
    {
        $raw = strtoupper(trim($empCode));
        if (preg_match('/^([EV])\d+$/', $raw, $m)) {
            $entity = $m[1] === 'V' ? 'VVNR' : 'VNR';
        } elseif ($entity === null) {
            $entity = (self::$empCache[trim($empCode)]['entity'] ?? null) ?: ((new self)->employee($empCode)['entity'] ?? 'VNR');
        }
        $code = ltrim(preg_replace('/\D/', '', $raw), '0') ?: '0';
        $cfg = config('btc.focus_export.employee_account');
        $pat = is_array($cfg) ? (string) ($cfg[$entity] ?? $cfg['VNR'] ?? 'BTC-E{code4}') : (string) ($cfg ?: 'BTC-E{code4}');

        return strtoupper(strtr($pat, ['{code4}' => str_pad($code, 4, '0', STR_PAD_LEFT), '{code}' => $code]));
    }

    /** The employee's own Focus code (E0423 / V2551) - "BTC-" taken off the Employee BTC account. */
    public static function employeeCodeE(string $code, ?string $entity = null): string
    {
        return substr(self::employeeAccount($code, $entity), 4);
    }

    /** Point 96 section 20: key of one allocation row (bill line + person), for Finance's ledger choice of that row. */
    public static function allocKey(array $e): string
    {
        return substr(md5(($e['line'] ?? '').'|'.($e['kind'] ?? '').'|'.(($e['code'] ?? '') !== '' ? $e['code'] : ($e['name'] ?? ''))), 0, 12);
    }

    /** The entity of an allocation row: the employee's company; a guest's share the requester's. */
    public function entityOf(BtcCase $c, array $e): string
    {
        if (($e['kind'] ?? '') === 'employee' && ($m = $this->employee((string) $e['code']))) {
            return $m['entity'];
        }
        $m = $c->emp_code ? $this->employee((string) $c->emp_code) : null;

        return $m['entity'] ?? ((int) $c->company_id === 11 ? 'VVNR' : 'VNR');
    }

    /**
     * Point 96 section 20 (15 Dec 2026): the expense ledger and sub-ledger of an allocation row - Finance's choice for
     * the row, else Finance's choice for the bill, else the Focus ledgers' suggestion for the line's type of expense
     * (and activity). Finance's choice is checked against the Focus ledgers of the entity; nothing is substituted.
     *
     * @return array{0: ?string, 1: ?string, 2: ?string, 3: string} ledger, sub-ledger, error, source (row / bill / suggested)
     */
    public static function chosenLedger(BtcCase $c, array $e, string $entity): array
    {
        $p = json_decode((string) ($c->punch_json ?? ''), true) ?: [];
        $row = (array) ($p['_alloc'][self::allocKey($e)] ?? []);
        foreach ([[$row['l'] ?? '', $row['s'] ?? '', 'row'], [$p['_ledger'] ?? '', $p['_sub'] ?? '', 'bill']] as [$l, $sub, $src]) {
            $l = trim((string) $l);
            if ($l === '') {
                continue;
            }
            $pair = FocusLedgers::pairFor($entity, $l, (string) $sub);
            if (! $pair) {
                return [null, null, "Ledger {$l} / sub ledger ".(trim((string) $sub) ?: 'N/A')." is not a {$entity} ledger in the Focus ledgers (BTC Settings) - choose another on the Accounting Details tab", $src];
            }

            return [$pair[0], $pair[1], null, $src];
        }
        [$l, $sub, $err] = self::ledger($c->replicate()->forceFill(['focus_expense_type' => $e['type'] ?? self::expenseType($c)]), $entity);

        return [$l, $sub, $err ? $err.' Or choose the ledger and sub ledger on the Accounting Details tab.' : null, 'suggested'];
    }

    /** Employee master values (HRIMS) by employee code; null when the code is not in the master. */
    public function employee(string $empCode): ?array
    {
        $empCode = trim($empCode);
        if ($empCode === '') {
            return null;
        }
        if (array_key_exists($empCode, self::$empCache)) {
            return self::$empCache[$empCode];
        }
        $r = null;
        try {
            $h = DB::connection('hrims');
            $r = $h->table('hrm_employee as e')->leftJoin('hrm_employee_general as g', 'g.EmployeeID', '=', 'e.EmployeeID')
                ->leftJoin('core_departments as d', 'd.id', '=', 'g.DepartmentId')
                ->leftJoin('core_sub_department_master as sd', 'sd.id', '=', 'g.SubDepartmentId')
                ->leftJoin('core_business_unit as bu', 'bu.id', '=', 'g.BUId')
                ->leftJoin('core_regions as r', 'r.id', '=', 'g.RegionId')
                ->leftJoin('core_zones as z', 'z.id', '=', 'g.ZoneId')
                ->leftJoin('core_functions as f', 'f.id', '=', 'g.EmpFunction')
                ->leftJoin('core_verticals as v', 'v.id', '=', 'g.EmpVertical')
                ->leftJoin('core_city_village_by_state as hq', 'hq.id', '=', 'g.HqId')
                ->leftJoin('core_states as st', 'st.id', '=', 'hq.state_id')
                ->where('e.EmpCode', $empCode)->orderByRaw("e.EmpStatus = 'A' DESC")->orderByDesc('e.EmployeeID')
                ->first(['e.EmployeeID', 'e.EmpCode', 'e.Fname', 'e.Sname', 'e.Lname', 'e.CompanyId', 'd.department_code', 'sd.focus_code as sub_dept', 'sd.sub_department_name',
                    'bu.business_unit_code', 'r.focus_code as region', 'r.region_name', 'z.focus_code as zone_focus', 'z.zone_code', 'f.function_code', 'v.vertical_code',
                    'hq.city_village_name as location', 'st.state_code', 'st.state_name', 'g.HQ', 'g.Category']);
        } catch (\Throwable $e) {
            report($e);
        }
        $v = fn ($x) => trim((string) $x) !== '' ? trim((string) $x) : 'N/A';

        return self::$empCache[$empCode] = $r ? [
            'employee_id' => (int) $r->EmployeeID,
            'code' => (string) $r->EmpCode,
            'name' => trim(preg_replace('/\s+/', ' ', $r->Fname.' '.$r->Sname.' '.$r->Lname)),
            'entity' => ((int) $r->CompanyId === 11) ? 'VVNR' : 'VNR',
            'department' => $v($r->department_code), 'sub_department' => $v($r->sub_dept), 'business_unit' => $v($r->business_unit_code),
            'region' => $v($r->region), 'zone' => $v($r->zone_focus ?: $r->zone_code), 'function' => $v($r->function_code), 'vertical' => $v($r->vertical_code),
            'location' => $v(strtoupper((string) ($r->location ?: $r->HQ))), 'state' => $v($r->state_code), 'state_name' => (string) $r->state_name,
            // BTC-FOCUS-05: no crop on the employee master yet; point 96 section 21: the defaults in BTC Settings
            'category' => trim((string) ($r->Category ?? '')) !== '' ? trim((string) $r->Category) : (string) config('btc.focus_export.category_default', 'N/A'),
            'crop' => (string) config('btc.focus_export.crop_default', 'All Crop'),
        ] : null;
    }

    /** Employees on the bill: the requester plus any co-travellers (by code, no duplicates). */
    public static function pax(BtcCase $c): array
    {
        $list = [];
        if ($c->emp_code) {
            $list[(string) $c->emp_code] = (string) $c->emp_name;
        }
        $t = json_decode((string) ($c->travellers ?? ''), true);
        foreach (is_array($t) ? $t : [] as $p) {
            $code = trim((string) ($p['code'] ?? ''));
            if ($code !== '' && ! isset($list[$code])) {
                $list[$code] = (string) ($p['name'] ?? '');
            }
        }

        return $list;
    }

    public static function expenseType(BtcCase $c): string
    {
        return (string) ($c->focus_expense_type ?: config('btc.focus_export.expense_type_by_category.'.$c->category, 'Misc.'));
    }

    /** [ledger, sub-ledger, error] for the case and entity - from the Focus ledgers Finance keeps in BTC Settings. */
    public static function ledger(BtcCase $c, string $entity): array
    {
        return FocusLedgers::lookup((string) ($c->focus_activity_type ?? ''), self::expenseType($c), $entity);
    }

    /** Activity column: the Focus code of the Activity Head, else "All Activity". */
    public static function activity(BtcCase $c): string
    {
        return FocusLedgers::headCode($c->focus_activity_head) ?: (string) config('btc.focus_export.activity_default', 'All Activity');
    }

    private static function punch(BtcCase $c, string $k): ?string
    {
        $p = json_decode((string) ($c->punch_json ?? ''), true);
        $v = is_array($p) ? trim((string) ($p[$k] ?? '')) : '';

        return $v !== '' ? $v : null;
    }

    private static function dmy($d): ?string
    {
        if (! $d) {
            return null;
        }
        try {
            $c = $d instanceof \DateTimeInterface ? Carbon::instance($d) : Carbon::parse(str_replace('/', '-', (string) $d));

            return $c->year > 1990 ? $c->format('d-m-Y') : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * The narration date. BTC-JV-34 (27 Nov 2026, testing point 34): date first, then month (dd-mm-YYYY) - it was
     * mm-dd-YYYY. Nothing else of the narration changes.
     */
    private static function mdy($d): ?string
    {
        return self::dmy($d);
    }

    /**
     * BTC-FOCUS-05 (25 Nov 2026, testing point 19): "Being {Mode} of {Employee Name} & {Person Name} stay in {Vendor Name}
     * in room no. {Room No} from Dt.- {Stay From} to dt.- {Stay To} vide bill no.- {Inv No} dt.-{Inv Date} For The Purpose
     * of {Purpose}", dates dd-mm-YYYY (BTC-JV-34), the Punch Screen's narration remark at the end. Null parts are left out.
     */
    public static function narration(BtcCase $c, array $pax, string $stateName): array
    {
        $p = json_decode((string) ($c->punch_json ?? ''), true) ?: [];
        $mode = trim((string) ($p['_mode'] ?? '')) ?: (string) config('btc.narration_mode.'.$c->category, mb_strtolower(self::expenseType($c)).' exp.');
        $people = array_map(fn ($code, $name) => trim(trim($name).' '.self::employeeCodeE((string) $code)), array_keys($pax), $pax);
        foreach (array_filter(array_map('trim', explode(',', (string) ($c->guests ?? '')))) as $g) {
            $people[] = $g;
        }
        $who = implode(' & ', $people);
        $legs = (array) ($p['_t']['legs'] ?? []);
        $from = self::mdy($c->service_from) ?: self::mdy(self::punch($c, 'Chk. In Date')) ?: self::mdy(self::punch($c, 'Journey Date')) ?: self::mdy(self::punch($c, 'Booking Date')) ?: self::mdy($c->travel_date)
            ?: self::mdy(self::punch($c, 'Meeting Date')) ?: (in_array($c->category, ['meals', 'meeting', 'other'], true) ? self::mdy($c->bill_date) : null);
        $to = self::mdy($c->service_to) ?: self::mdy(self::punch($c, 'Chk. Out Date')) ?: self::mdy($legs ? (end($legs)['Journey Date'] ?? null) : null) ?: self::mdy(self::punch($c, 'End Date')) ?: $from;
        $billDt = self::mdy($c->bill_date);
        $err = [];
        if (! $from) {
            $err[] = 'stay / travel date missing';
        }
        if (! $billDt) {
            $err[] = 'bill date missing';
        }
        $verb = $c->category === 'hotel' ? 'stay in' : (in_array($c->category, ['air', 'train', 'bus', 'vehicle'], true) ? 'travel by' : 'at');
        $room = self::punch($c, 'Room No') ?: self::punch($c, 'Room No.') ?: self::punch($c, 'Room Number');
        $route = '';
        if ($legs) {
            $route = ' ('.implode(', ', array_filter(array_map(fn ($l) => trim(($l['Journey From'] ?? '').'-'.($l['Journey Upto'] ?? ''), '-'), $legs))).')';
        } elseif (self::punch($c, 'Route From') || self::punch($c, 'Route To')) {
            $route = ' ('.trim(self::punch($c, 'Route From').'-'.self::punch($c, 'Route To'), '-').')';
        }
        $remark = trim((string) ($p['_narration_remark'] ?? ''));
        // point 96 section 25 (15 Dec 2026): a narration template of the bill type in BTC Settings, when Finance sets one
        $tpl = trim((string) config('btc.narration_templates.'.$c->category, ''));
        if ($tpl !== '') {
            $firstCode = (string) (array_key_first($pax) ?? '');
            $v = ['mode' => $mode, 'employees' => $who, 'employee_name' => trim((string) ($pax[$firstCode] ?? '')), 'employee_code' => $firstCode !== '' ? self::employeeCodeE($firstCode) : '',
                'guests' => implode(' & ', array_filter(array_map('trim', explode(',', (string) ($c->guests ?? ''))))), 'vendor' => trim((string) $c->vendor_name), 'vendor_state' => $stateName,
                'room' => $c->category === 'hotel' ? (string) $room : '', 'route' => trim($route, ' ()'), 'from' => (string) $from, 'to' => (string) $to,
                'invoice_no' => trim((string) $c->bill_no), 'invoice_date' => (string) $billDt, 'expense_type' => self::expenseType($c),
                'purpose' => trim(preg_replace('/\s+/', ' ', (string) $c->purpose)), 'pnr' => (string) (self::punch($c, 'PNR Number') ?: self::punch($c, 'PNR No') ?: $c->pnr ?? ''),
                'ticket' => (string) (self::punch($c, 'Ticket Number') ?: ''), 'activity' => trim((string) ($c->focus_activity_type ?? '')),
                'location' => (string) (self::punch($c, 'Location') ?: $stateName), 'advance_ref' => (string) ($c->adv_instruction_ref ?? ''),
                'tds_advance' => (float) $c->tds_on_advance > 0 ? '(TDS Deducted On Advance Payment)' : '', 'remark' => $remark, 'case_no' => (string) $c->case_no];

            return [self::renderTemplate($tpl, $v), $err];
        }
        $n = 'Being '.$mode." of {$who} {$verb} ".trim((string) $c->vendor_name).($stateName !== '' ? ", {$stateName}" : '').($route !== ' ()' ? $route : '')
            .($room && $c->category === 'hotel' ? " in room no. {$room}" : '')
            .($from ? " from Dt.- {$from} to dt.- {$to}" : '')
            .' vide bill no.- '.trim((string) $c->bill_no).($billDt ? " dt.-{$billDt}" : '')
            .(trim((string) $c->purpose) !== '' ? ' For The Purpose of '.trim(preg_replace('/\s+/', ' ', (string) $c->purpose)) : '')
            .($remark !== '' ? ' '.$remark : '');

        return [mb_substr(preg_replace('/\s+/', ' ', $n), 0, 500), $err];
    }

    /** Point 96 section 25: the placeholders a narration template may use. */
    public const NARRATION_FIELDS = ['mode', 'employees', 'employee_name', 'employee_code', 'guests', 'vendor', 'vendor_state', 'room', 'route', 'from', 'to',
        'invoice_no', 'invoice_date', 'expense_type', 'purpose', 'pnr', 'ticket', 'activity', 'location', 'advance_ref', 'tds_advance', 'remark', 'case_no'];

    /**
     * Point 96 section 25: {placeholder}s filled in; a part in [square brackets] is left out when any placeholder in it
     * is empty (so no "room no. " or "PNR No- " with nothing after it); no 1899 dates, #N/A or #REF!; spaces tidied.
     */
    public static function renderTemplate(string $tpl, array $v): string
    {
        $val = function (string $k) use ($v): string {
            $x = trim((string) ($v[$k] ?? ''));

            return preg_match('/#N\/A|#REF!|#VALUE!|1899/', $x) ? '' : $x;
        };
        $out = preg_replace_callback('/\[([^\[\]]*)\]/', function ($m) use ($val) {
            preg_match_all('/\{(\w+)\}/', $m[1], $mm);
            foreach ($mm[1] as $k) {
                if ($val($k) === '') {
                    return '';
                }
            }

            return $m[1];
        }, $tpl);
        $out = preg_replace_callback('/\{(\w+)\}/', fn ($m) => $val($m[1]), (string) $out);
        $out = preg_replace(['/\s+/', '/\s+([,.)])/', '/\(\s*\)/', '/(\s*&\s*)+$/'], [' ', '$1', '', ''], (string) $out);

        return mb_substr(trim((string) $out), 0, 500);
    }

    /** The vendor's state from the core vendor list (narration "stay in <vendor>, <state>"). */
    public static function vendorState(BtcCase $c): string
    {
        if (! $c->vendor_code || ! Schema::hasTable('btc_core_vendors')) {
            return '';
        }

        return trim((string) DB::table('btc_core_vendors')->where('code', $c->vendor_code)->value('state_name'));
    }

    /** "JV/BTC/2026-27/0001" or "JV/BTC/2026-27/0001-0002" for several rows. */
    public static function docRange(array $docs): string
    {
        $docs = array_values(array_filter($docs));
        if (count($docs) <= 1) {
            return (string) ($docs[0] ?? '');
        }

        return mb_substr($docs[0].'-'.substr((string) end($docs), -4), 0, 40);
    }

    /** BTC-JV-34: "E1001", "1001", "e01001" -> "1001" (the employee code as the master keeps it). */
    private static function bareCode(string $x): string
    {
        $x = strtoupper(trim($x));

        return preg_replace('/^E0*/', '', $x) ?: $x;
    }

    /**
     * BTC-JV-34 (27 Nov 2026, testing point 34): who the bill is for - employees (code => name) and guests (names).
     * Employees: the requester and the co-travellers; for a Bus "Team + Guest" request the passengers as entered (the
     * requester only when he is one of them). Guests: the guest names of the request.
     *
     * @return array{employees: array<string,string>, guests: list<string>}
     */
    public static function persons(BtcCase $c): array
    {
        $emp = self::pax($c);
        $pj = json_decode((string) ($c->passengers_json ?? ''), true);
        if (is_array($pj) && $pj && $c->emp_code) {
            $codes = array_map(fn ($p) => self::bareCode((string) ($p['code'] ?? '')), array_filter($pj, fn ($p) => ($p['type'] ?? '') === 'employee'));
            if (! in_array(self::bareCode((string) $c->emp_code), $codes, true)) {
                unset($emp[(string) $c->emp_code]);
            }
        }
        $guests = array_values(array_filter(array_map('trim', explode(',', (string) ($c->guests ?? ''))), fn ($g) => $g !== ''));

        return ['employees' => $emp, 'guests' => $guests];
    }

    /** BTC-JV-34: the expense type of a journey leg from its Mode (Air / Train / Rail / Bus); else the bill's. */
    private static function legType(BtcCase $c, string $mode): string
    {
        $m = strtolower(trim($mode));
        $cat = str_contains($m, 'air') || str_contains($m, 'flight') ? 'air' : (str_contains($m, 'train') || str_contains($m, 'rail') ? 'train' : (str_contains($m, 'bus') ? 'bus' : null));
        if ($cat === null || $cat === $c->category) {
            return self::expenseType($c);
        }

        return (string) config('btc.focus_export.expense_type_by_category.'.$cat, self::expenseType($c));
    }

    /**
     * BTC-JV-34: the bill as accounting lines - one per line of the punch table that has a line total (journey legs,
     * hotel line items, invoice items), each with its own expense type and people; what the lines do not cover
     * (service charge, its GST, rounding) is one more line. A bill without such a table is one line.
     *
     * @return array{0: list<array{label:string, type:string, amount:float, employees:array<string,string>, guests:list<string>}>, 1: list<string>}
     */
    public function lines(BtcCase $c): array
    {
        $who = self::persons($c);
        $total = round((float) $c->bill_amount, 2);
        $p = json_decode((string) ($c->punch_json ?? ''), true) ?: [];
        $form = (string) config('btc.punch_form_of.'.$c->category, '');
        $err = [];
        $lines = [];
        foreach ((array) config("btc.punch_forms.{$form}.tables", []) as $key => $def) {
            $col = $def['total'] ?? null;
            if (! $col) {
                continue;
            }
            foreach ((array) ($p['_t'][$key] ?? []) as $i => $r) {
                $amt = round((float) ($r[$col] ?? 0), 2);
                if (abs($amt) < 0.005) {
                    continue;
                }
                $emps = $who['employees'];
                $guests = $who['guests'];
                $codes = array_values(array_filter(array_map(fn ($x) => self::bareCode($x), preg_split('/[\s,;]+/', (string) ($r['Employees'] ?? ''))), fn ($x) => $x !== ''));
                if ($codes) {   // the line names its employees: only they
                    $emps = [];
                    foreach ($codes as $code) {
                        $m = $this->employee($code);
                        if (! $m) {
                            $err[] = ($def['title'] ?? $key).' '.($i + 1).": employee code {$code} not in the employee master";

                            continue;
                        }
                        $emps[$m['code']] = $m['name'];
                    }
                    $guests = [];
                }
                $type = $key === 'legs' ? self::legType($c, (string) ($r['Mode'] ?? '')) : self::expenseType($c);
                $label = $key === 'legs' ? trim(($r['Mode'] ?? '').' '.trim(($r['Journey From'] ?? '').'-'.($r['Journey Upto'] ?? ''), '-').' '.($r['Ticket Number'] ?? $r['PNR Number'] ?? ''))
                    : trim((string) ($r['Particulars'] ?? $r['Particular'] ?? ''));
                $lines[] = ['label' => ($def['title'] ?? $key).' '.($i + 1).($label !== '' ? ': '.$label : ''), 'type' => $type, 'amount' => $amt, 'employees' => $emps, 'guests' => $guests];
            }
            if ($lines) {
                break;   // one table carries the amounts
            }
        }
        $sum = round(array_sum(array_column($lines, 'amount')), 2);
        // 16 Dec 2026 (seen on BTC/26/00038: lines 6,600.01, bill 6,600.00): lines over the bill by up to Rs 1 are the
        // invoice's own rounding - the largest line gives up the difference, so the JV balances to the bill total
        if ($lines && $sum - $total > 0.009 && $sum - $total <= 1.0) {
            $big = array_keys(array_column($lines, 'amount'), max(array_column($lines, 'amount')))[0];
            $lines[$big]['amount'] = round($lines[$big]['amount'] - ($sum - $total), 2);
            $sum = $total;
        }
        if ($lines && $sum - $total > 0.009) {
            $err[] = 'the punched lines add up to Rs '.number_format($sum, 2).', more than the bill total Rs '.number_format($total, 2);
        }
        $rest = round($total - $sum, 2);
        if (! $lines || abs($rest) > 0.009) {
            $lines[] = ['label' => $lines ? 'Other charges on the bill (service charge, GST, rounding)' : 'Bill', 'type' => self::expenseType($c), 'amount' => $rest,
                'employees' => $who['employees'], 'guests' => $who['guests']];
        }

        return [$lines, $err];
    }

    /**
     * BTC-JV-34: each line split equally among its people (paisa difference on the last) - one entry per person per line.
     * An employee's share: vendor JV Dr Employee BTC / Cr vendor, and the employee JV Dr expense / Cr Employee BTC.
     * A guest's share: vendor JV Dr expense / Cr vendor only - no Employee BTC, no employee JV.
     *
     * @return array{0: list<array{kind:string, code:string, name:string, type:string, amount:float, line:string}>, 1: list<string>}
     */
    public function entries(BtcCase $c): array
    {
        [$lines, $err] = $this->lines($c);
        $out = [];
        foreach ($lines as $l) {
            $people = [];
            foreach ($l['employees'] as $code => $name) {
                $people[] = ['kind' => 'employee', 'code' => (string) $code, 'name' => (string) $name];
            }
            foreach ($l['guests'] as $g) {
                $people[] = ['kind' => 'guest', 'code' => '', 'name' => $g];
            }
            if (! $people) {
                $err[] = $l['label'].': no employee or guest';

                continue;
            }
            $n = count($people);
            $each = $l['amount'] >= 0 ? floor($l['amount'] / $n * 100) / 100 : ceil($l['amount'] / $n * 100) / 100;
            foreach ($people as $i => $who) {
                $amt = $i === $n - 1 ? round($l['amount'] - $each * ($n - 1), 2) : $each;
                $out[] = $who + ['type' => $l['type'], 'amount' => $amt, 'line' => $l['label']];
            }
        }

        return [$out, $err];
    }

    /** BTC-JV-34: the entity of the bill for a guest's share - the requester's company (else the bill's company). */
    private function billEntity(BtcCase $c, array $entries): array
    {
        $m = $c->emp_code ? $this->employee((string) $c->emp_code) : null;
        foreach ($entries as $e) {
            if (! $m && $e['kind'] === 'employee') {
                $m = $this->employee($e['code']);
            }
        }

        return [$m, $m['entity'] ?? ((int) $c->company_id === 11 ? 'VVNR' : 'VNR')];
    }

    /** Checks before any entry (tracker list); returns the problems. */
    public function validate(BtcCase $c, array $pax): array
    {
        $e = [];
        if (trim((string) $c->bill_no) === '') {
            $e[] = 'bill no. missing';
        } elseif ((trim((string) $c->vendor_name) !== '' || trim((string) $c->vendor_gstin) !== '')   // BTC-96-12: no vendor, no vendor match
            && BtcCase::where('id', '!=', $c->id)->where('company_id', $c->company_id)->whereNotIn('status', ['cancelled', 'rejected'])
            ->where('bill_no', $c->bill_no)->where(fn ($q) => $q->when(trim((string) $c->vendor_name) !== '', fn ($w) => $w->orWhere('vendor_name', $c->vendor_name))
                ->when(trim((string) $c->vendor_gstin) !== '', fn ($w) => $w->orWhere('vendor_gstin', $c->vendor_gstin)))->exists()) {
            $e[] = 'bill no. '.$c->bill_no.' is on another case of this vendor';
        }
        if (trim((string) $c->vendor_code) === '') {
            $e[] = 'vendor not linked to the vendor master (no vendor code) - choose the vendor from the core list';
        }
        if ((float) $c->bill_amount <= 0) {
            $e[] = 'bill amount missing';
        }
        if (trim((string) $c->purpose) === '') {
            $e[] = 'purpose missing';
        }
        if ($c->employee_id && ! $c->manager_action_at && $c->route !== 'direct_bill') {
            $e[] = 'reporting manager (HOD) approval not recorded';
        }
        $who = self::persons($c);
        if (! $pax && ! $who['guests']) {
            $e[] = 'no employee or guest on the bill';   // BTC-JV-34: a guest-only bill is booked straight to expense
        }
        foreach (array_keys($pax) as $code) {
            if (! $this->employee((string) $code)) {
                $e[] = "employee code {$code} not in the employee master";
            }
        }

        return $e;
    }

    /** Excel serial date (the import wants real dates, not text). */
    private static function xlDate($d)
    {
        if (! $d) {
            return '';
        }

        return \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel(Carbon::parse($d)->startOfDay());
    }

    /**
     * Vendor JV rows for the cases. $assign = false: check only (no numbers given, nothing marked).
     * BTC-JV-34 (27 Nov 2026, testing point 34): one row per person per bill line (see entries()); an employee's row
     * Dr Employee BTC / Cr vendor, a guest's row Dr the expense ledger (Focus ledgers in BTC Settings, by the entity
     * and the line's expense type) / Cr vendor. All rows of the bill under one DocNo.
     * @return array{rows: array, check: array}
     */
    public function vendorJv($cases, bool $assign): array
    {
        $rows = [];
        $check = [];
        foreach ($cases as $c) {
            $pax = self::pax($c);
            $err = $this->validate($c, $pax);
            [$entries, $eerr] = $this->entries($c);
            $err = array_merge($err, $eerr);
            [$req, $billEntity] = $this->billEntity($c, $entries);
            $first = $req;
            $be = fn (string $entity) => (string) (config('btc.focus_export.business_entity')[$entity] ?? '');
            $plan = [];
            foreach ($entries as $e) {
                $m = $e['kind'] === 'employee' ? $this->employee($e['code']) : $req;
                $entity = $m['entity'] ?? $billEntity;
                [$ledger, $sub, $lerr] = self::chosenLedger($c, $e, $entity);   // point 96 section 20
                if ($lerr) {
                    $err[] = $lerr;
                }
                if ($be($entity) === '') {
                    $err[] = "Business Entity for {$entity} not set";
                }
                if (! $m) {
                    $err[] = 'no employee master for the dimensions of '.($e['kind'] === 'guest' ? 'the guest share (requester)' : $e['code']);
                }
                $plan[] = [$e, $m, $entity, $ledger, $sub];
            }
            $err = array_values(array_unique($err));
            [$narr, $nerr] = self::narration($c, self::persons($c)['employees'], self::vendorState($c) ?: (string) ($first['state_name'] ?? ''));   // BTC-JV-34: a guest-only bill names the guests only
            $err = array_merge($err, $nerr);
            [$l0, $s0] = $plan ? [$plan[0][3], $plan[0][4]] : [null, null];
            $check[] = $this->checkRow($c, 'JV', $err, $first, $billEntity, $l0, $s0, $pax, $entries);
            if ($err) {
                continue;
            }
            $activity = self::activity($c);
            $doc = $c->focus_jv_doc ?: ($assign ? self::nextJvDoc(now(), (int) $c->company_id) : '(on export)');
            $at = $c->focus_exported_at ? Carbon::parse($c->focus_exported_at) : now();
            foreach ($plan as [$e, $m, $entity, $ledger, $sub]) {
                // point 96 sections 16-17: an employee's share Dr his Employee BTC account (Cost Center N/A - the expense
                // ledger and sub-ledger go on the employee JV), a guest's share Dr the expense ledger with its sub-ledger
                // in Cost Center, as in the Travel Desk import sheet
                $emp = $e['kind'] === 'employee';
                $dr = $emp ? self::employeeAccount($e['code'], $entity) : (string) $ledger;
                $rows[] = [$doc, self::xlDate($at), $at->format('H:i:s'), $be($entity), '', '', (string) $c->bill_no, self::xlDate($c->bill_date), $m['department'], $emp ? 'N/A' : ($sub ?: 'N/A'),
                    $m['business_unit'], $activity, $m['location'], $m['state'], $m['category'] ?? 'N/A', $m['crop'] ?? 'All Crop', $m['region'], $m['function'], $m['vertical'],
                    $m['sub_department'], $m['zone'], $dr, strtoupper((string) $c->vendor_code), $e['amount'], $narr, '', '', '', ''];
            }
            if ($assign && ! $c->focus_jv_doc) {
                $c->focus_jv_doc = $doc;
                $c->focus_exported_at = now();
                if ($c->exists) {
                    BtcCase::whereKey($c->id)->update(['focus_jv_doc' => $doc, 'focus_exported_at' => $c->focus_exported_at]
                        + (self::hasControl() ? ['focus_status' => 'generated', 'focus_status_at' => now(), 'focus_status_by' => auth()->user()->name ?? 'system'] : []));
                }
                $n = count($plan);
                $this->log($c, 'Focus JV '.$doc.' exported ('.$n.' row'.($n > 1 ? 's' : '').', Rs '.number_format((float) $c->bill_amount, 2).')');
            }
        }

        return ['rows' => $rows, 'check' => $check];
    }

    /**
     * Employee JV (expense booking): Dr the expense ledger / Cr Employee BTC, one row per employee per bill line.
     * BTC-JV-34 (27 Nov 2026, testing point 34): made with the vendor JV at Focus Export on the Punch Screen (it used to
     * wait for payment approval and Treasury's export); none for a guest's share; each line keeps its own expense
     * ledger (by the employee's entity VNR / VVNR and the line's expense type, from the Focus ledgers in BTC Settings).
     */
    /**
     * Point 97 (16 Dec 2026): an air ticket's Employee JV (Travel expense Dr / Employee BTC Cr) waits until Finance
     * verifies the boarding pass on Boarding Pass Reconciliation. The vendor JV and the payment do not wait. A bill whose
     * Employee JV already has its DocNo, or whose boarding pass was waived, is not held.
     */
    public static function ejvHeld(BtcCase $c): bool
    {
        if (! Schema::hasColumn('btc_cases', 'bp_verified_at') || ! $c->boarding_pass_required || $c->focus_ejv_doc || $c->bp_verified_at) {
            return false;
        }

        return ! in_array('boarding_pass', array_filter(explode(',', (string) ($c->doc_waived_kinds ?? ''))), true);
    }

    public function employeeJv($cases, bool $assign): array
    {
        $rows = [];
        $check = [];
        foreach ($cases as $c) {
            if (self::ejvHeld($c)) {   // point 97: shown as held, not as a problem
                $check[] = ['type' => 'EJV', 'case' => $c->case_no, 'result' => 'Held', 'problems' => 'Employee JV on hold until the boarding pass is verified (Boarding Pass Reconciliation)',
                    'employee' => '', 'entity' => '', 'vendor' => (string) $c->vendor_name, 'ledger' => '', 'sub' => '', 'dims' => '', 'amount' => (float) $c->bill_amount];
                if ($assign && $c->exists && ($c->ejv_status ?? null) !== 'held') {
                    BtcCase::whereKey($c->id)->update(['ejv_status' => 'held', 'ejv_status_at' => now()]);
                }
                continue;
            }
            $pax = self::pax($c);
            $err = $this->validate($c, $pax);
            [$entries, $eerr] = $this->entries($c);
            $err = array_merge($err, $eerr);
            $emp = array_values(array_filter($entries, fn ($e) => $e['kind'] === 'employee'));
            [$req, $billEntity] = $this->billEntity($c, $entries);
            $plan = [];
            foreach ($emp as $e) {
                $m = $this->employee($e['code']);
                $entity = $m['entity'] ?? $billEntity;
                [$ledger, $sub, $lerr] = self::chosenLedger($c, $e, $entity);   // point 96 section 20
                if ($lerr) {
                    $err[] = $lerr;
                }
                $be = (string) (config('btc.focus_export.business_entity')[$entity] ?? '');
                if ($be === '') {
                    $err[] = "Business Entity for {$entity} not set - Finance to confirm";
                }
                $plan[] = [$e, $entity, $be, $ledger, $sub];
            }
            $err = array_values(array_unique($err));
            [$narr, $nerr] = self::narration($c, self::persons($c)['employees'], self::vendorState($c) ?: (string) ($req['state_name'] ?? ''));
            $err = array_merge($err, $nerr);
            $row = $this->checkRow($c, 'EJV', $err, $req, $billEntity, $plan[0][3] ?? null, $plan[0][4] ?? null, $pax, $emp);
            if (! $err && ! $emp) {
                $row['problems'] = 'No employee JV: the bill is for guest(s) only - booked straight to expense in the vendor JV';
            }
            $check[] = $row;
            if ($err || ! $emp) {
                continue;
            }
            $date = $c->focus_exported_at ? Carbon::parse($c->focus_exported_at) : now();
            $activity = self::activity($c);
            $mon = strtoupper($date->format('M'));
            $doc = $c->focus_ejv_doc ?: ($assign ? self::nextDoc(config('btc.focus_export.employee_series'), $date, (int) $c->company_id) : '(on export)');   // BTC-FOCUS-05: one per bill
            foreach ($plan as [$e, $entity, $be, $ledger, $sub]) {
                // as in the sample: the dimensions stay blank in the employee JV (they are on the vendor JV)
                $rows[] = [$doc, self::xlDate($date), self::employeeAccount($e['code'], $entity), $be, '', '', $narr, $mon, '', (string) config('btc.focus_export.crop_default', 'All Crop'),
                    '', '', $activity, (string) config('btc.focus_export.category_default', 'N/A'), $sub, '', '', '', '', '', $ledger, $e['amount']];
            }
            if ($assign && ! $c->focus_ejv_doc) {
                $c->focus_ejv_doc = $doc;
                if ($c->exists) {
                    BtcCase::whereKey($c->id)->update(['focus_ejv_doc' => $doc, 'focus_ejv_at' => now()]
                        + (Schema::hasColumn('btc_cases', 'ejv_status') ? ['ejv_status' => 'generated', 'ejv_status_at' => now()] : []));
                }
                $this->log($c, 'Focus Employee JV '.$doc.' exported ('.count($plan).' row'.(count($plan) > 1 ? 's' : '').')');
            }
        }

        return ['rows' => $rows, 'check' => $check];
    }

    /** Bank payment (payment release) rows for the payments Treasury recorded and not yet exported. */
    public function bankPayments($payments, bool $assign): array
    {
        $rows = [];
        $check = [];
        $cases = BtcCase::whereIn('id', collect($payments)->pluck('btc_case_id')->unique())->get()->keyBy('id');
        foreach ($payments as $p) {
            $c = $cases[$p->btc_case_id] ?? null;
            if (! $c) {
                continue;
            }
            $err = [];
            if (trim((string) $c->vendor_code) === '') {
                $err[] = 'vendor code missing';
            }
            if (! $c->focus_jv_doc) {
                $err[] = 'vendor JV not exported yet';
            }
            $m = $c->emp_code ? $this->employee((string) $c->emp_code) : null;
            $entity = $m['entity'] ?? 'VNR';
            [, $sub, $lerr] = self::ledger($c, $entity);
            if ($lerr) {
                $err[] = $lerr;
            }
            $be = (string) (config('btc.focus_export.business_entity')[$entity] ?? '');
            if ($be === '') {
                $err[] = "Business Entity for {$entity} not set";
            }
            $check[] = ['type' => 'Bank payment', 'case' => $c->case_no, 'result' => $err ? 'Fail' : 'Pass', 'problems' => implode('; ', $err),
                'employee' => trim($c->emp_code.' '.$c->emp_name), 'entity' => $entity, 'vendor' => $c->vendor_name.' ('.$c->vendor_code.')',
                'ledger' => '', 'sub' => (string) $sub, 'dims' => $m ? implode(' / ', [$m['department'], $m['location'], $m['state'], $m['region']]) : '',
                'amount' => (float) $p->amount];
            if ($err) {
                continue;
            }
            $doc = $p->focus_doc ?: ($assign ? self::nextDoc(config('btc.focus_export.bank_series'), $p->paid_on, (int) $c->company_id) : '(on export)');
            $narr = 'Being payment to '.trim((string) $c->vendor_name).' against bill no.- '.$c->bill_no.' Dt.-'.self::dmy($c->bill_date)
                .' for '.trim($c->emp_name.' '.self::employeeCodeE((string) $c->emp_code)).' ('.$c->case_no.')';
            $bd = (array) config('btc.focus_export.bank_dims', []);
            // as in the Treasury sample: DocNo blank (Focus numbers it), the paying office's dimensions, TDS 0
            $rows[] = ['', self::xlDate($p->paid_on), Carbon::parse($p->created_at ?? now())->format('H:i:s'), config('btc.focus_export.cash_bank_ac'), '', mb_substr($narr, 0, 500),
                (string) $p->utr_number, strtoupper((string) $p->mode), self::activity($c), 'N/A', $bd['region'] ?? 'N/A', $bd['crop'] ?? 'All Crop', 'N/A', $be,
                $bd['cost_center'] ?? 'N/A', $bd['department'] ?? 'FIN', config('btc.focus_export.pmt_category'), $bd['business_unit'] ?? 'N/A', $bd['location'] ?? 'RAIPUR',
                $bd['state'] ?? '22', $bd['function'] ?? 'BSF', $bd['vertical'] ?? 'CM', $bd['sub_department'] ?? 'SUB_DEPT_FIN_124', $bd['zone'] ?? '',
                strtoupper((string) $c->vendor_code), (float) $p->amount, '', '', 0, 0, ''];
            if ($assign && ! $p->focus_doc) {
                DB::table('btc_payments')->where('id', $p->id)->update(['focus_doc' => $doc, 'focus_exported_at' => now()]);
                $this->log($c, 'Focus bank payment '.$doc.' exported (UTR '.$p->utr_number.')');
            }
        }

        return ['rows' => $rows, 'check' => $check];
    }

    private function checkRow(BtcCase $c, string $type, array $err, ?array $m, string $entity, $ledger, $sub, array $pax, array $entries = []): array
    {
        // BTC-JV-34: the entries (person, line, expense type, amount) when the bill has more than one
        $people = $entries ? implode('; ', array_map(fn ($e) => trim(($e['kind'] === 'guest' ? 'Guest '.$e['name'] : $e['code'].' '.$e['name']).' - '.$e['type'].' '.number_format($e['amount'], 2)), $entries))
            : implode(', ', array_map(fn ($k, $v) => $k.' '.$v, array_keys($pax), $pax));

        return ['type' => $type, 'case' => $c->case_no, 'result' => $err ? 'Fail' : 'Pass', 'problems' => implode('; ', $err),
            'employee' => $people, 'entity' => $entity,
            'vendor' => trim($c->vendor_name.' ('.($c->vendor_code ?: 'no code').')'), 'ledger' => (string) $ledger, 'sub' => (string) $sub,
            'dims' => $m ? implode(' / ', [$m['department'], $m['sub_department'], $m['business_unit'], $m['region'], $m['zone'], $m['function'], $m['vertical'], $m['location'], $m['state']]) : '',
            'amount' => (float) $c->bill_amount];
    }

    private function log(BtcCase $c, string $remark): void
    {
        $u = auth()->user();
        \App\Models\BtcCaseLog::create(['btc_case_id' => $c->id, 'action' => 'focus_export', 'from_status' => $c->status, 'to_status' => $c->status,
            'remark' => $remark, 'user_id' => $u->id ?? null, 'user_name' => $u->name ?? 'system']);
    }
}
