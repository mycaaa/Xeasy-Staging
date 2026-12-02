<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2 Dec 2026, testing point 63 (ODO-LATE-01): late odometer uploads.
 *  - odo_late_settings: one row - the go-live date (uploads from this date on are held), the allowed days
 *    (Supply Chain 0 = same day, other departments 1 = next day) and the HR function(s) that count as Supply Chain
 *  - odo_late_uploads: late running-km claims held for manual punching by the Finance verifier, with the result
 *  - menu "Late Odometer - Pending Manual Punching" under Verifier, after the existing verifier screens
 * Additive and idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('odo_late_settings')) {
            Schema::create('odo_late_settings', function (Blueprint $t) {
                $t->id();
                $t->date('effective_date');
                $t->unsignedTinyInteger('scm_allowed_days')->default(0);
                $t->unsignedTinyInteger('other_allowed_days')->default(1);
                $t->string('scm_functions', 120)->default('Supply Chain');
                $t->boolean('is_active')->default(true);
                $t->unsignedBigInteger('updated_by')->nullable();
                $t->timestamps();
            });
        }
        if (! DB::table('odo_late_settings')->exists()) {
            DB::table('odo_late_settings')->insert(['effective_date' => now()->toDateString(), 'scm_allowed_days' => 0, 'other_allowed_days' => 1,
                'scm_functions' => 'Supply Chain', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }
        if (! Schema::hasTable('odo_late_uploads')) {
            Schema::create('odo_late_uploads', function (Blueprint $t) {
                $t->id();
                $t->string('conn', 40);
                $t->unsignedInteger('year_id');
                $t->unsignedBigInteger('exp_id');
                $t->unsignedBigInteger('emp_id')->index();
                $t->date('bill_date');
                $t->date('uploaded_on');
                $t->unsignedSmallInteger('days_late');
                $t->string('dept_group', 10);                              // scm | other
                $t->string('status', 20)->default('pending')->index();     // pending | punched | not_needed
                $t->string('last_error', 255)->nullable();
                $t->unsignedBigInteger('punched_by')->nullable();
                $t->dateTime('punched_at')->nullable();
                $t->timestamps();
                $t->unique(['conn', 'year_id', 'exp_id']);
                $t->index(['conn', 'year_id', 'bill_date']);
            });
        }

        $s = Schema::connection('expense');
        if ($s->hasTable('menus')) {
            $db = DB::connection('expense');
            $cols = array_flip($s->getColumnListing('menus'));
            $only = fn (array $r) => array_intersect_key($r, $cols);
            $sib = $db->table('menus')->whereIn('url', ['verify-running-km', '/verify-running-km'])->first();
            if ($sib) {
                $last = (int) $db->table('menus')->where('parent_id', $sib->parent_id)->where('url', 'not like', '%late-odometer%')->max('order');
                $set = ['title' => 'Late Odometer - Pending Manual Punching', 'url' => 'verifier/late-odometer', 'parent_id' => $sib->parent_id,
                    'permission_name' => $sib->permission_name, 'order' => $last + 1, 'icon' => $sib->icon ?? 'ri-timer-line', 'status' => 1, 'updated_at' => now()];
                if (isset($cols['company_access_id'])) {
                    $set['company_access_id'] = $sib->company_access_id ?? '1,3,11';
                }
                $id = $db->table('menus')->where('url', 'like', '%late-odometer%')->value('id');
                $id ? $db->table('menus')->where('id', $id)->update($only($set)) : $db->table('menus')->insert($only($set + ['data_key' => 'odo_late_punch', 'created_at' => now()]));
            }
            try {
                \Illuminate\Support\Facades\Cache::forget('menu_permission_map');
            } catch (\Throwable $e) {
            }
        }
    }

    public function down(): void
    {
        // additive only
    }
};
