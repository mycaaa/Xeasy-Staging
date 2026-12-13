<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Point 99 (13 Dec 2026): Odometer Policy & Approval Settings - one screen where Finance sets, per department, the
 * permitted upload days (auto punching), whether a late upload needs approval, after how many days, who approves,
 * and whether manual punching is required. It extends the existing per-department table odo_backdate_settings
 * (each company's own expense database) - no parallel workflow:
 *  - auto_punch_days: permitted upload days (blank = the defaults: Supply Chain same day, others next day)
 *  - approval_required: late uploads of this department go for approval (today: Sales only, from config - kept)
 *  - manual_punch_required: late uploads wait for Punch All (default yes, as today)
 *  - odo_policy_history: every change, old and new value, who and when
 *  - permissions odo_policy_edit (change) and odo_policy_view (look), and the menu item under Settings.
 * Additive and idempotent; behaviour is unchanged until Finance changes a setting. The original VVNR database is never
 * changed (only xeasy databases).
 */
return new class extends Migration
{
    public function up(): void
    {
        $names = array_filter(array_map('trim', explode(',', (string) config('odo_backdate.departments', 'Sales'))));
        $salesIds = [];
        try {
            $salesIds = DB::connection('hrims')->table('core_departments')->whereIn('department_name', $names)->pluck('id')->map(fn ($v) => (int) $v)->all();
        } catch (\Throwable $e) {
        }
        foreach (['expense', 'expense_nursery', 'expense_vvnr'] as $conn) {
            try {
                $db = strtolower((string) DB::connection($conn)->getDatabaseName());
                if ($conn !== 'expense' && ! str_starts_with($db, 'xeasy')) {
                    continue;
                }
                $s = Schema::connection($conn);
                if ($s->hasTable('odo_backdate_settings')) {
                    $s->table('odo_backdate_settings', function (Blueprint $t) use ($s) {
                        if (! $s->hasColumn('odo_backdate_settings', 'auto_punch_days')) {
                            $t->unsignedTinyInteger('auto_punch_days')->nullable();
                        }
                        if (! $s->hasColumn('odo_backdate_settings', 'approval_required')) {
                            $t->boolean('approval_required')->default(false);
                        }
                        if (! $s->hasColumn('odo_backdate_settings', 'manual_punch_required')) {
                            $t->boolean('manual_punch_required')->default(true);
                        }
                        if (! $s->hasColumn('odo_backdate_settings', 'updated_by')) {
                            $t->unsignedBigInteger('updated_by')->nullable();
                        }
                    });
                    // today's rule: approval for the config departments (Sales) - same result as before
                    if ($salesIds && ! DB::connection($conn)->table('odo_backdate_settings')->where('approval_required', 1)->exists()) {
                        DB::connection($conn)->table('odo_backdate_settings')->whereIn('department_id', $salesIds)->update(['approval_required' => 1]);
                    }
                }
                if (! $s->hasTable('odo_policy_history')) {
                    $s->create('odo_policy_history', function (Blueprint $t) {
                        $t->id();
                        $t->integer('department_id');           // 0 = the defaults (Supply Chain / other departments)
                        $t->string('department_name', 150)->nullable();
                        $t->string('field', 40);
                        $t->string('old_value', 120)->nullable();
                        $t->string('new_value', 120)->nullable();
                        $t->date('effective_date')->nullable();
                        $t->unsignedBigInteger('changed_by')->nullable();
                        $t->string('changed_by_name', 150)->nullable();
                        $t->timestamp('created_at')->nullable();
                        $t->index(['department_id', 'created_at']);
                    });
                }
            } catch (\Throwable $e) {
                Log::warning("Odometer policy settings ({$conn}): ".$e->getMessage());
            }
        }

        try {
            if (Schema::hasTable('permissions')) {
                $groupId = Schema::hasTable('permission_groups') ? DB::table('permission_groups')->where('name', 'like', '%Finance%')->value('id') : null;
                $ids = [];
                foreach (['odo_policy_edit' => 'Odometer Policy & Approval Settings: change', 'odo_policy_view' => 'Odometer Policy & Approval Settings: view'] as $name => $label) {
                    $pid = DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->value('id');
                    if (! $pid) {
                        $row = ['name' => $name, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()];
                        foreach (['permission_key' => $label, 'permission_group_id' => $groupId, 'status' => 1] as $c => $v) {
                            if (Schema::hasColumn('permissions', $c)) {
                                $row[$c] = $v;
                            }
                        }
                        $pid = DB::table('permissions')->insertGetId($row);
                    }
                    $ids[$name] = $pid;
                }
                // Super Admin roles may change; whoever has general settings may look
                foreach (DB::table('roles')->whereIn('name', ['Super Admin', 'super_admin'])->pluck('id') as $r) {
                    DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $ids['odo_policy_edit'], 'role_id' => $r]);
                    DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $ids['odo_policy_view'], 'role_id' => $r]);
                }
                $gs = DB::table('permissions')->where('name', 'general_settings')->value('id');
                if ($gs) {
                    foreach (DB::table('role_has_permissions')->where('permission_id', $gs)->pluck('role_id') as $r) {
                        DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $ids['odo_policy_view'], 'role_id' => $r]);
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Odometer policy permissions: '.$e->getMessage());
        }

        try {
            $s = Schema::connection('expense');
            if ($s->hasTable('menus')) {
                $db = DB::connection('expense');
                $cols = array_flip($s->getColumnListing('menus'));
                $only = fn (array $r) => array_intersect_key($r, $cols);
                $sib = $db->table('menus')->whereIn('url', ['odo-backdate-approval', '/odo-backdate-approval'])->first();
                if ($sib) {
                    $set = ['title' => 'Odometer Policy & Approval Settings', 'url' => 'odo-policy', 'parent_id' => $sib->parent_id,
                        'permission_name' => 'odo_policy_view', 'order' => (int) $sib->order, 'icon' => $sib->icon ?? 'ri-dashboard-3-line', 'status' => 1, 'updated_at' => now()];
                    if (isset($cols['company_access_id'])) {
                        $set['company_access_id'] = $sib->company_access_id ?? '1,3,11';
                    }
                    $id = $db->table('menus')->where('url', 'odo-policy')->value('id');
                    $id ? $db->table('menus')->where('id', $id)->update($only($set)) : $db->table('menus')->insert($only($set + ['data_key' => 'odo_policy', 'created_at' => now()]));
                }
                try {
                    \Illuminate\Support\Facades\Cache::forget('menu_permission_map');
                } catch (\Throwable $e) {
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Odometer policy menu: '.$e->getMessage());
        }
        try {
            app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        } catch (\Throwable $e) {
        }
    }

    public function down(): void
    {
        // additive only
    }
};
