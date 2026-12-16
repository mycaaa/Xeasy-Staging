<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Testing point 16 Dec 2026 (row 11): the existing Expense Submission Settings page (admin/submission-settings) in the
 * sidebar, under Settings, as "Expense Submission Settings". Same permission the page already needs
 * (config/route_access.php: seection_settings), so only those who can open it see it. Only the menu row - the page,
 * its deadlines, exceptions and tables are not touched. The 15 Nov menu change (PAGE-CLEAN-03) looked for the Settings
 * menu by a key it does not have on this server, so no item was made. Safe to run again.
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
            $parent = $db->table('menus')->where('data_key', 'settings')->orderBy('id')->value('id')
                ?: $db->table('menus')->where('title', 'Settings')->whereNull('parent_id')->orderBy('id')->value('id');
            if (! $parent) {
                Log::warning('Expense Submission Settings menu: no Settings menu found');

                return;
            }
            $set = ['title' => 'Expense Submission Settings', 'url' => 'admin/submission-settings', 'parent_id' => $parent, 'permission_name' => 'seection_settings',
                'status' => 1, 'updated_at' => now()];
            if (isset($cols['company_access_id'])) {
                $set['company_access_id'] = '1,3,11';
            }
            $id = $db->table('menus')->whereIn('url', ['admin/submission-settings', '/admin/submission-settings'])->orderBy('id')->value('id');
            if ($id) {
                $db->table('menus')->where('id', $id)->update($only($set));
            } else {
                $db->table('menus')->insert($only($set + ['icon' => 'ri-calendar-check-line', 'order' => (int) $db->table('menus')->where('parent_id', $parent)->max('order') + 1,
                    'data_key' => 'submission-settings', 'created_at' => now()]));
            }
            try {
                \Illuminate\Support\Facades\Cache::forget('menu_permission_map');
            } catch (\Throwable $e) {
            }
        } catch (\Throwable $e) {
            Log::warning('Expense Submission Settings menu: '.$e->getMessage());
        }
    }

    public function down(): void
    {
        // the menu row is left in place
    }
};
