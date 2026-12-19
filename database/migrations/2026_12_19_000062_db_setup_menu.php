<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Point 162 (19 Dec 2026): menu "Database Update" (/admin/db-setup) under Settings, for Super Admin only. The page
 * itself already allows only Super Admin; the menu item carries a permission no role has (db_setup_menu), so only
 * Super Admin (who passes every check) sees it. Only the menu row. Safe to run again.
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
            $sibling = $db->table('menus')->whereIn('url', ['odo-policy', '/odo-policy'])->orderBy('id')->first();
            $parentId = $sibling->parent_id ?? null;
            $set = ['title' => 'Database Update', 'url' => 'admin/db-setup', 'parent_id' => $parentId,
                'permission_name' => 'db_setup_menu', 'status' => 1, 'company_access_id' => '1,3,11', 'updated_at' => now()];
            $id = $db->table('menus')->whereIn('url', ['admin/db-setup', '/admin/db-setup'])->orderBy('id')->value('id');
            if ($id) {
                $db->table('menus')->where('id', $id)->update($only($set));
            } else {
                $db->table('menus')->insert($only($set + ['order' => (int) ($sibling->order ?? 90) + 1, 'icon' => 'ri-database-2-line',
                    'data_key' => 'db-setup', 'created_at' => now()]));
            }
            \Illuminate\Support\Facades\Cache::forget('menu_permission_map');
        } catch (\Throwable $e) {
            Log::warning('Database Update menu: '.$e->getMessage());
        }
    }

    public function down(): void
    {
        // the menu row is left in place
    }
};
