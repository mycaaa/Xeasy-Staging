<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * 16 Dec 2026 (go-live, "Finance claim screen really needed in user?"): the "Finance Claim" menu item (/claims) was
 * shown to every employee (permission Upload Claim|Finance) because it was also their way to their own claim page -
 * an employee opening /claims is sent to new-claim. Now:
 *  - "Finance Claim" is shown to Finance and the payment section only;
 *  - employees get "My Claims" (new-claim, permission Upload Claim) in the same place of the menu.
 * Only menu rows change; pages and permissions are unchanged. Safe to run again.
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
            $fin = $db->table('menus')->whereIn('url', ['claims', '/claims'])->where('status', 1)->orderBy('id')->first();
            if (! $fin) {
                return;
            }
            $db->table('menus')->where('id', $fin->id)->update($only(['title' => 'Finance Claim', 'permission_name' => 'Finance|Payment Section', 'updated_at' => now()]));
            $set = ['title' => 'My Claims', 'url' => 'new-claim', 'parent_id' => $fin->parent_id, 'permission_name' => 'Upload Claim', 'order' => (int) ($fin->order ?? 0),
                'icon' => 'ri-file-list-3-line', 'status' => 1, 'updated_at' => now()];
            if (isset($cols['company_access_id'])) {
                $set['company_access_id'] = $fin->company_access_id ?? '1,3,11';
            }
            $id = $db->table('menus')->whereIn('url', ['new-claim', '/new-claim'])->orderBy('id')->value('id');
            $id ? $db->table('menus')->where('id', $id)->update($only($set)) : $db->table('menus')->insert($only($set + ['data_key' => 'my-claims', 'created_at' => now()]));
            try {
                \Illuminate\Support\Facades\Cache::forget('menu_permission_map');
            } catch (\Throwable $e) {
            }
        } catch (\Throwable $e) {
            Log::warning('My Claims menu: '.$e->getMessage());
        }
    }

    public function down(): void
    {
        // menu rows are left in place
    }
};
