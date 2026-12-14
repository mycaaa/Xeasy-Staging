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

    private function conn(): string
    {
        return (string) (session('expense_connection') ?: \App\Helpers\DatabaseSwitcher::getExpenseConnection((int) session('company_id', 1)));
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
        abort_unless($this->ready($conn), 503, 'Run the database update first (Odometer Policy & Approval Settings).');
        $departments = DB::connection('hrims')->table(LateOdometer::hrims().'.core_departments')->where('is_active', '1')
            ->orderBy('department_name')->get(['id', 'department_name']);
        $settings = DB::connection($conn)->table('odo_backdate_settings')->get()->keyBy('department_id');
        $late = LateOdometer::settings();
        $history = DB::connection($conn)->table('odo_policy_history')->orderByDesc('id')->limit(100)->get();

        return view('admin.odo_policy', [
            'departments' => $departments, 'settings' => $settings, 'late' => $late, 'history' => $history,
            'approvers' => self::APPROVERS, 'canEdit' => $this->canEdit(),
            'scmFunctions' => (string) ($late->scm_functions ?? 'Supply Chain'),
        ]);
    }

    /** One department's row. */
    public function save(Request $request, int $departmentId)
    {
        abort_unless($this->canEdit(), 403, 'Only Finance Super Admin can change the odometer policy.');
        $conn = $this->conn();
        abort_unless($this->ready($conn), 503);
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

    /** The defaults: Supply Chain (HR function) and every other department without its own setting. */
    public function saveDefaults(Request $request)
    {
        abort_unless($this->canEdit(), 403, 'Only Finance Super Admin can change the odometer policy.');
        $conn = $this->conn();
        abort_unless($this->ready($conn), 503);
        $v = $request->validate(['scm_allowed_days' => 'required|integer|min:0|max:30', 'other_allowed_days' => 'required|integer|min:0|max:30']);
        $home = DB::connection(LateOdometer::home());
        $s = $home->table('odo_late_settings')->orderBy('id')->first();
        abort_unless($s, 503, 'Late odometer settings missing - run the database update.');
        $changes = [];
        foreach (['scm_allowed_days', 'other_allowed_days'] as $f) {
            if ((int) $s->{$f} !== (int) $v[$f]) {
                $changes[$f] = [(int) $s->{$f}, (int) $v[$f]];
            }
        }
        if (! $changes) {
            return response()->json(['success' => true, 'message' => 'Nothing changed.']);
        }
        $user = auth()->user();
        $home->table('odo_late_settings')->where('id', $s->id)->update(['scm_allowed_days' => (int) $v['scm_allowed_days'],
            'other_allowed_days' => (int) $v['other_allowed_days'], 'updated_by' => $user->id, 'updated_at' => now()]);
        foreach ($changes as $f => [$was, $val]) {
            DB::connection($conn)->table('odo_policy_history')->insert(['department_id' => 0,
                'department_name' => $f === 'scm_allowed_days' ? 'Default: Supply Chain' : 'Default: other departments', 'field' => 'auto_punch_days',
                'old_value' => (string) $was, 'new_value' => (string) $val, 'effective_date' => now()->toDateString(),
                'changed_by' => $user->id, 'changed_by_name' => mb_substr((string) $user->name, 0, 150), 'created_at' => now()]);
        }
        LateOdometer::flush();

        return response()->json(['success' => true, 'message' => 'Default upload days saved.']);
    }
}
