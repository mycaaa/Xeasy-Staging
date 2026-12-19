<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * S3-MGR-01 (19 Dec 2026): the "File Storage (S3)" menu item only for Super Admin (the page itself is now Super Admin
 * only): it carries a permission no role has, so only Super Admin (who passes every check) sees it. Only the menu row.
 */
return new class extends Migration
{
    public function up(): void
    {
        try {
            if (! Schema::connection('expense')->hasTable('menus') || ! Schema::connection('expense')->hasColumn('menus', 'permission_name')) {
                return;
            }
            DB::connection('expense')->table('menus')->whereIn('url', ['admin/s3-transfer', '/admin/s3-transfer'])
                ->update(['permission_name' => 's3_manager_menu', 'updated_at' => now()]);
            \Illuminate\Support\Facades\Cache::forget('menu_permission_map');
        } catch (\Throwable $e) {
            Log::warning('S3 manager menu: '.$e->getMessage());
        }
    }

    public function down(): void
    {
    }
};
