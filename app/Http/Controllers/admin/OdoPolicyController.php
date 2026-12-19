<?php

namespace App\Http\Controllers\admin;

use App\Http\Controllers\Controller;
use App\Services\Odometer\LateOdometer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Point 99 (13 Dec 2026): Odometer Policy & Approval Settings - one screen for Finance to set, per department:
 *  - permitted upload days (uploads within it are punched by the system; later ones are "late");
 *  - whether a late upload needs approval, after how many days from the travel date, and who approves
 *    (reporting manager, then the department HOD or the BU head / GM - the existing two-step approval);
 *  - whether a late upload waits for manual punching (Late Odometer - Pending Manual Punching, Punch All);
 *  - active / inactive and the effective date.
 * The defaults for departments without their own setting (Supply Chain same day, others next day) are set here too.
 * It only makes the existing rules configurable: the existing upload, auto punching, Late Odometer screen, Punch All,
 * approval, verification and payment steps are unchanged. Changes apply to uploads from the effective date on;
 * entries already flagged or punched are not rerouted. Every change is kept in odo_policy_history.
 * Change: Super Admin or permission odo_policy_edit. Look: odo_policy_view / general_settings.
 */
class OdoPolicyController extends Controller
{
    private const APPROVERS = [
        'hod_level' => 'Reporting manager, then department HOD',
        'bu_level' => 'Reporting manager, then BU head / GM',
    ];

    // 16 Dec 2026 (testing point: 503 on this screen): the company the user is in, not a leftover 'expense_connection'
    // from another screen (claim view / F&F switch it for one request and can leave it behind)
    private function conn(): string
    {
        return (string) \App\Helpers\DatabaseSwitcher::getExpenseConnection((int) session('company_id', 1));
    }

    /** Why the screen cannot open for this company: database not reachable, or the policy update not in that database. */
    public static function whyNotReady(string $conn): ?array
    {
        try {
            $db = (string) DB::connection($conn)->getDatabaseName();
            DB::connection($conn)->getPdo();
        } catch (\Throwable $e) {
            return ['The '.$conn.' database could not be reached just now.', 'Try again in a minute; if it keeps happening, tell IT (database connection).', $conn];
        }
        $s = Schema::connection($conn);
        if (! $s->hasTable('odo_backdate_settings')) {
            return ['This company\'s expense database ('.$db.') has no odometer settings table.', 'Switch to the company that uses the odometer policy (VNR) from the top bar.', $db];
        }
        if (! $s->hasColumn('odo_backdate_settings', 'approval_required') || ! $s->hasTable('odo_policy_history')) {
            $orig = ! str_starts_with(strtolower($db), 'xeasy');

            return [$orig ? 'This company works on its original database ('.$db.'), which Xeasy does not change, so the odometer policy fields were not added there.'
                : 'The odometer policy database update has not reached this company\'s database ('.$db.').',
                $orig ? 'Switch to VNR from the top bar to see or change the policy.' : 'Run Settings > DB setup (update 0047).', $db];
        }

        return null;
    }

    private function unavailable(string $conn)
    {
        [$why, $fix, $db] = self::whyNotReady($conn) ?? ['Not available.', '', $conn];
        $co = [1 => 'VNR', 3 => 'Nursery', 11 => 'VVNR'][(int) session('company_id', 1)] ?? ('company '.session('company_id', 1));

        return response()->view('admin.odo_unavailable', ['title' => 'Odometer Policy & Approval Settings', 'why' => $why, 'fix' => $fix, 'company' => $co, 'db' => $db], 200);
    }

    private function canEdit(): bool
    {
        $u = auth()->user();
        if (! $u) {
            return false;
        }
        try {
            if ((int) $u->id === 1 || (method_exists($u, 'hasAnyRole') && $u->hasAnyRole(['Super Admin', 'super_admin']))) {
                return true;
            }
        } catch (\Throwable $e) {
        }
        try {
            return $u->can('odo_policy_edit');
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function ready(string $conn): bool
    {
        try {
            return Schema::connection($conn)->hasColumn('odo_backdate_settings', 'approval_required') && Schema::connection($conn)->hasTable('odo_policy_history');
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function index()
    {
        $conn = $this->conn();
        if (! $this->ready($conn)) {
            return $this->unavailable($conn);
        }
        $departments = DB::connection('hrims')->table(LateOdometer::hrims().'.core_departments')->where('is_active', '1')
            ->orderBy('department_name')->get(['id', 'department_name']);
        $settings = DB::connection($conn)->table('odo_backdate_settings')->get()->keyBy('department_id');
        $late = LateOdometer::settings();
        $history = DB::connection($conn)->table('odo_policy_history')->orderByDesc('id')->limit(100)->get();

        return view('admin.odo_policy', [
            'departments' => $departments, 'settings' => $settings, 'late' => $late, 'history' => $history,
            'approvers' => self::APPROVERS, 'canEdit' => $this->canEdit(),
            'scmFunctions' => (string) ($late->scm_functions ?? 'Supply Chain'),
            'scmApprover' => $this->employeeLabel((int) ($late->scm_approver_emp ?? 0)),
            'hasScmApprover' => Schema::connection(LateOdometer::home())->hasColumn('odo_late_settings', 'scm_approver_emp'),
            // point 164: special relaxations
            'relaxReady' => \App\Services\Odometer\OdoRelaxation::ready($conn),
            'relaxations' => \App\Services\Odometer\OdoRelaxation::ready($conn)
                ? DB::connection($conn)->table('odo_relaxations')->orderByDesc('id')->limit(50)->get() : collect(),
        ]);
    }

    /** One department's row. */
    public function save(Request $request, int $departmentId)
    {
        abort_unless($this->canEdit(), 403, 'Only Finance Super Admin can change the odometer policy.');
        $conn = $this->conn();
        abort_unless($this->ready($conn), 409, self::whyNotReady($conn)[0] ?? 'Not available for this company.');
        $v = $request->validate([
            'auto_punch_days' => 'nullable|integer|min:0|max:30',
            'approval_required' => 'required|boolean',
            'delayed_day' => 'nullable|required_if:approval_required,1|integer|min:0|max:60',
            'approval_type' => 'nullable|required_if:approval_required,1|in:'.implode(',', array_keys(self::APPROVERS)),
            'manual_punch_required' => 'required|boolean',
            'is_active' => 'required|boolean',
            'effective_date' => 'nullable|required_if:is_active,1|date',
        ], [
            'delayed_day.required_if' => 'Give the number of days after which approval is needed.',
            'approval_type.required_if' => 'Choose who approves late uploads.',
            'effective_date.required_if' => 'Give the date from which the setting applies.',
        ]);
        $name = (string) DB::connection('hrims')->table(LateOdometer::hrims().'.core_departments')->where('id', $departmentId)->value('department_name');
        abort_if($name === '', 404, 'Department not found.');
        $new = [
            'auto_punch_days' => ($v['auto_punch_days'] ?? null) === null || $v['auto_punch_days'] === '' ? null : (int) $v['auto_punch_days'],
            'approval_required' => (int) $v['approval_required'],
            'delayed_day' => (int) ($v['delayed_day'] ?? 0),
            'approval_type' => $v['approval_type'] ?? null,
            'manual_punch_required' => (int) $v['manual_punch_required'],
            'is_active' => (int) $v['is_active'],
            'effective_date' => $v['effective_date'] ?? null,
        ];
        $db = DB::connection($conn);
        $old = $db->table('odo_backdate_settings')->where('department_id', $departmentId)->first();
        $changes = [];
        foreach ($new as $f => $val) {
            $was = $old ? $old->{$f} : null;
            $was = $f === 'effective_date' && $was ? substr((string) $was, 0, 10) : $was;
            if ((string) ($was ?? '') !== (string) ($val ?? '')) {
                $changes[$f] = [$was, $val];
            }
        }
        if (! $changes) {
            return response()->json(['success' => true, 'message' => 'Nothing changed.']);
        }
        $user = auth()->user();
        $cols = array_flip(Schema::connection($conn)->getColumnListing('odo_backdate_settings'));
        $db->transaction(function () use ($db, $old, $departmentId, $new, $changes, $name, $user, $cols) {
            $row = array_intersect_key($new + ['updated_by' => $user->id, 'updated_at' => now()], $cols);
            $old ? $db->table('odo_backdate_settings')->where('department_id', $departmentId)->update($row)
                : $db->table('odo_backdate_settings')->insert(array_intersect_key($row + ['department_id' => $departmentId, 'created_at' => now()], $cols));
            foreach ($changes as $f => [$was, $val]) {
                $db->table('odo_policy_history')->insert(['department_id' => $departmentId, 'department_name' => $name, 'field' => $f,
                    'old_value' => $was === null ? null : mb_substr((string) $was, 0, 120), 'new_value' => $val === null ? null : mb_substr((string) $val, 0, 120),
                    'effective_date' => $new['effective_date'], 'changed_by' => $user->id, 'changed_by_name' => mb_substr((string) $user->name, 0, 150), 'created_at' => now()]);
            }
        });
        LateOdometer::flush();

        return response()->json(['success' => true, 'message' => "{$name}: saved (".count($changes).' change'.(count($changes) > 1 ? 's' : '').'). It applies to uploads from '
            .($new['effective_date'] ? \Carbon\Carbon::parse($new['effective_date'])->format('d-m-Y') : 'now').'; entries already flagged or punched are not changed.']);
    }

    /** 'Name (code)' of an employee, or null. */
    private function employeeLabel(int $employeeId): ?array
    {
        if ($employeeId <= 0) {
            return null;
        }
        $e = DB::connection('hrims')->table('hrm_employee')->where('EmployeeID', $employeeId)->first(['EmpCode', 'Fname', 'Sname', 'Lname', 'EmpStatus']);

        return $e ? ['id' => $employeeId, 'code' => (string) $e->EmpCode, 'name' => trim(preg_replace('/\s+/', ' ', "{$e->Fname} {$e->Sname} {$e->Lname}")),
            'active' => $e->EmpStatus === 'A'] : ['id' => $employeeId, 'code' => '', 'name' => 'Employee '.$employeeId, 'active' => false];
    }

    /** The defaults: Supply Chain (HR function) and every other department without its own setting. */
    public function saveDefaults(Request $request)
    {
        abort_unless($this->canEdit(), 403, 'Only Finance Super Admin can change the odometer policy.');
        $conn = $this->conn();
        abort_unless($this->ready($conn), 409, self::whyNotReady($conn)[0] ?? 'Not available for this company.');
        $v = $request->validate(['scm_allowed_days' => 'required|integer|min:0|max:30', 'other_allowed_days' => 'required|integer|min:0|max:30',
            'scm_approver_code' => 'nullable|string|max:20']);
        $home = DB::connection(LateOdometer::home());
        $s = $home->table('odo_late_settings')->orderBy('id')->first();
        abort_unless($s, 503, 'Late odometer settings missing - run the database update.');
        $changes = [];
        foreach (['scm_allowed_days', 'other_allowed_days'] as $f) {
            if ((int) $s->{$f} !== (int) $v[$f]) {
                $changes[$f] = [(int) $s->{$f}, (int) $v[$f]];
            }
        }
        // Point 99 (15 Dec 2026): Supply Chain late-upload final approver, by employee code (blank = none)
        $approverUpdate = [];
        if ($request->has('scm_approver_code') && Schema::connection(LateOdometer::home())->hasColumn('odo_late_settings', 'scm_approver_emp')) {
            $code = trim((string) ($v['scm_approver_code'] ?? ''));
            $newId = 0;
            if ($code !== '') {
                $newId = (int) DB::connection('hrims')->table('hrm_employee')->where('EmpCode', $code)->where('EmpStatus', 'A')->value('EmployeeID');
                if ($newId <= 0) {
                    return response()->json(['success' => false, 'message' => "No active employee with code {$code}."], 422);
                }
            }
            if ($newId !== (int) ($s->scm_approver_emp ?? 0)) {
                $was = $this->employeeLabel((int) ($s->scm_approver_emp ?? 0));
                $now = $this->employeeLabel($newId);
                $changes['scm_approver'] = [$was ? "{$was['name']} ({$was['code']})" : 'none', $now ? "{$now['name']} ({$now['code']})" : 'none'];
                $approverUpdate = ['scm_approver_emp' => $newId ?: null];
            }
        }
        if (! $changes) {
            return response()->json(['success' => true, 'message' => 'Nothing changed.']);
        }
        $user = auth()->user();
        $home->table('odo_late_settings')->where('id', $s->id)->update(['scm_allowed_days' => (int) $v['scm_allowed_days'],
            'other_allowed_days' => (int) $v['other_allowed_days'], 'updated_by' => $user->id, 'updated_at' => now()] + $approverUpdate);
        foreach ($changes as $f => [$was, $val]) {
            DB::connection($conn)->table('odo_policy_history')->insert(['department_id' => 0,
                'department_name' => $f === 'other_allowed_days' ? 'Default: other departments' : 'Default: Supply Chain',
                'field' => $f === 'scm_approver' ? 'final_approver' : 'auto_punch_days',
                'old_value' => mb_substr((string) $was, 0, 120), 'new_value' => mb_substr((string) $val, 0, 120), 'effective_date' => now()->toDateString(),
                'changed_by' => $user->id, 'changed_by_name' => mb_substr((string) $user->name, 0, 150), 'created_at' => now()]);
        }
        LateOdometer::flush();

        return response()->json(['success' => true, 'message' => 'Defaults saved.']);
    }

    /** Point 164: add a special relaxation (and release the entries it covers that are already waiting). */
    public function saveRelaxation(Request $request)
    {
        abort_unless($this->canEdit(), 403, 'Only Finance Super Admin can change the odometer policy.');
        $conn = $this->conn();
        abort_unless(\App\Services\Odometer\OdoRelaxation::ready($conn), 409, 'Run the database update first (special relaxation).');
        $v = $request->validate([
            'odo_from' => 'required|date', 'odo_to' => 'required|date|after_or_equal:odo_from',
            'upload_until' => 'required|date|after_or_equal:odo_to', 'reason' => 'nullable|string|max:255',
            'skip_approval' => 'nullable|boolean', 'treat_on_time' => 'nullable|boolean',
        ], ['odo_to.after_or_equal' => 'Odometer date "to" cannot be before "from".', 'upload_until.after_or_equal' => 'Upload allowed up to must be on or after the last odometer date.']);
        $skip = (int) $request->boolean('skip_approval', true);
        $onTime = (int) $request->boolean('treat_on_time');
        if (! $skip && ! $onTime) {
            return response()->json(['success' => false, 'message' => 'Tick at least one relaxation.'], 422);
        }
        $user = auth()->user();
        $db = DB::connection($conn);
        $id = $db->table('odo_relaxations')->insertGetId([
            'odo_from' => $v['odo_from'], 'odo_to' => $v['odo_to'], 'upload_until' => $v['upload_until'],
            'skip_approval' => $skip, 'treat_on_time' => $onTime, 'reason' => $v['reason'] ?? null, 'is_active' => 1,
            'created_by' => $user->id, 'created_by_name' => mb_substr((string) $user->name, 0, 150), 'created_at' => now(), 'updated_at' => now(),
        ]);
        \App\Services\Odometer\OdoRelaxation::flush();
        $row = $db->table('odo_relaxations')->where('id', $id)->first();
        $released = \App\Services\Odometer\OdoRelaxation::release($conn, $row);
        $db->table('odo_relaxations')->where('id', $id)->update(['released' => $released]);
        $text = self::relaxText($row);
        $db->table('odo_policy_history')->insert(['department_id' => 0, 'department_name' => 'Special relaxation #'.$id, 'field' => 'relaxation',
            'old_value' => '', 'new_value' => mb_substr($text, 0, 120), 'effective_date' => now()->toDateString(),
            'changed_by' => $user->id, 'changed_by_name' => mb_substr((string) $user->name, 0, 150), 'created_at' => now()]);
        \Illuminate\Support\Facades\Log::info('ODO-RELAX-01 saved', ['conn' => $conn, 'id' => $id, 'released' => $released, 'by' => $user->id]);

        return response()->json(['success' => true, 'message' => 'Relaxation saved: '.$text.'.'
            .($released ? " {$released} entr".($released === 1 ? 'y' : 'ies').' already waiting were released.' : '')]);
    }

    /** Point 164: switch a relaxation off (uploads after this follow the normal rule again; released entries stay released). */
    public function endRelaxation(int $id)
    {
        abort_unless($this->canEdit(), 403, 'Only Finance Super Admin can change the odometer policy.');
        $conn = $this->conn();
        $db = DB::connection($conn);
        $row = $db->table('odo_relaxations')->where('id', $id)->first();
        abort_unless($row && (int) $row->is_active === 1, 404, 'This relaxation is not active.');
        $user = auth()->user();
        $db->table('odo_relaxations')->where('id', $id)->update(['is_active' => 0, 'updated_by' => $user->id,
            'updated_by_name' => mb_substr((string) $user->name, 0, 150), 'updated_at' => now()]);
        $db->table('odo_policy_history')->insert(['department_id' => 0, 'department_name' => 'Special relaxation #'.$id, 'field' => 'relaxation',
            'old_value' => mb_substr(self::relaxText($row), 0, 120), 'new_value' => 'Switched off', 'effective_date' => now()->toDateString(),
            'changed_by' => $user->id, 'changed_by_name' => mb_substr((string) $user->name, 0, 150), 'created_at' => now()]);
        \App\Services\Odometer\OdoRelaxation::flush();

        return response()->json(['success' => true, 'message' => 'Relaxation switched off.']);
    }

    public static function relaxText(object $r): string
    {
        $f = fn ($d) => \Carbon\Carbon::parse($d)->format('d-m-Y');

        return 'Odometer '.$f($r->odo_from).' to '.$f($r->odo_to).', uploaded up to '.$f($r->upload_until).': '
            .implode(' + ', array_filter([(int) $r->skip_approval ? 'no approval' : null, (int) $r->treat_on_time ? 'on time (no manual punching)' : null]));
    }
}
