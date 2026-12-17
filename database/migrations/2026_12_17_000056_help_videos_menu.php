<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * HELP-01 (17 Dec 2026, testing point 127): "Help Videos" in the sidebar for everyone (no permission), all companies,
 * at the end of the top-level menu. Only the menu row. Safe to run again.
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
            $set = ['title' => 'Help Videos', 'url' => 'help-videos', 'parent_id' => null, 'permission_name' => null, 'status' => 1,
                'icon' => 'ri-video-line', 'updated_at' => now()];
            if (isset($cols['company_access_id'])) {
                $set['company_access_id'] = '1,3,11';
            }
            $id = $db->table('menus')->whereIn('url', ['help-videos', '/help-videos'])->orderBy('id')->value('id');
            if ($id) {
                $db->table('menus')->where('id', $id)->update($only($set));
            } else {
                $db->table('menus')->insert($only($set + ['order' => (int) $db->table('menus')->whereNull('parent_id')->max('order') + 1,
                    'data_key' => 'help-videos', 'created_at' => now()]));
            }
        } catch (\Throwable $e) {
            Log::warning('Help Videos menu: '.$e->getMessage());
        }
    }

    public function down(): void
    {
        // the menu row is left in place
    }
};
