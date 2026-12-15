<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 15 Dec 2026, testing point 99 (your answer: the Supply Chain approver is Raj Kumar Kundu):
 * odo_late_settings.scm_approver_emp - the final approver of late / back-dated odometer uploads of Supply Chain employees
 * (Supply Chain is an HR function, not a department). Set to Raj Kumar Kundu (looked up by name in HRIMS); it can be
 * changed on Settings > Odometer Policy & Approval Settings. Additive and idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('odo_late_settings')) {
            return;
        }
        if (! Schema::hasColumn('odo_late_settings', 'scm_approver_emp')) {
            Schema::table('odo_late_settings', function (Blueprint $t) {
                $t->unsignedInteger('scm_approver_emp')->nullable()->after('scm_functions');
            });
        }
        $row = DB::table('odo_late_settings')->orderBy('id')->first();
        if ($row && empty($row->scm_approver_emp)) {
            $id = 0;
            try {
                $q = fn () => DB::connection('hrims')->table('hrm_employee')->where('Fname', 'like', 'Raj%')->where('Lname', 'like', '%Kundu%');
                $ids = $q()->where('EmpStatus', 'A')->pluck('EmployeeID')->all() ?: $q()->pluck('EmployeeID')->all();
                $id = count($ids) === 1 ? (int) $ids[0] : 0;
            } catch (\Throwable $e) {
                $id = 0;
            }
            if ($id > 0) {
                DB::table('odo_late_settings')->where('id', $row->id)->update(['scm_approver_emp' => $id, 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        // additive; kept
    }
};
