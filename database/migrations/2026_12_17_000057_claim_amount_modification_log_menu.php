<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * AMT-LOG-MENU-01 (17 Dec 2026, testing point 143): Reports > Claim Reports > Claim Amount Modification Log
 * (/punching-amount-changes), for the same users as the other claim reports (Section Reports). Only the menu row. Safe to run again.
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
            $parent = $db->table('menus')->where('title', 'Claim Reports')->where('url', '#')->orderBy('id')->value('id');
            if (! $parent) {
                return;
            }
            $perm = $db->table('menus')->where('id', $parent)->value('permission_name') ?: 'Section Reports';
            $set = ['title' => 'Claim Amount Modification Log', 'url' => 'punching-amount-changes', 'parent_id' => $parent,
                'permission_name' => $perm, 'status' => 1, 'company_access_id' => '1,3,11', 'updated_at' => now()];
            $id = $db->table('menus')->whereIn('url', ['punching-amount-changes', '/punching-amount-changes'])->orderBy('id')->value('id');
            if ($id) {
                $db->table('menus')->where('id', $id)->update($only($set));
            } else {
                $db->table('menus')->insert($only($set + ['order' => (int) $db->table('menus')->where('parent_id', $parent)->max('order') + 1,
                    'icon' => 'ri-exchange-funds-line', 'data_key' => 'claim-amount-modification-log', 'created_at' => now()]));
            }
        } catch (\Throwable $e) {
            Log::warning('Claim Amount Modification Log menu: '.$e->getMessage());
        }
    }

    public function down(): void
    {
        // the menu row is left in place
    }
};
