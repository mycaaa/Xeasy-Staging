<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * ODO-AUDIT-01 (18 Dec 2026, testing point 154): menu "Odometer Audit" (/odometer-audit) next to "Odometer readings
 * changed by employee", with the same parent and permission. The old item is left as it is until its punching step is
 * decided. Only the menu row. Safe to run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        try {
            $s = Schema::connection('expense');
            if (! $s->hasTable('menus')) {
                return;
            }
            $db = DB::connection('expense');
            $cols = array_flip($s->getColumnListing('menus'));
            $only = fn (array $r) => array_intersect_key($r, $cols);
            $old = $db->table('menus')->whereIn('url', ['data-punch/odometer-changed', '/data-punch/odometer-changed'])->orderBy('id')->first();
            if (! $old) {
                return;
            }
            $set = ['title' => 'Odometer Audit', 'url' => 'odometer-audit', 'parent_id' => $old->parent_id,
                'permission_name' => $old->permission_name ?? null, 'status' => 1, 'company_access_id' => '1,3,11', 'updated_at' => now()];
            $id = $db->table('menus')->whereIn('url', ['odometer-audit', '/odometer-audit'])->orderBy('id')->value('id');
            if ($id) {
                $db->table('menus')->where('id', $id)->update($only($set));
            } else {
                $db->table('menus')->insert($only($set + ['order' => (int) ($old->order ?? 0) + 1, 'icon' => 'ri-shield-search-line',
                    'data_key' => 'odometer-audit', 'created_at' => now()]));
            }
        } catch (\Throwable $e) {
            Log::warning('Odometer Audit menu: '.$e->getMessage());
        }
    }

    public function down(): void
    {
        // the menu row is left in place
    }
};
