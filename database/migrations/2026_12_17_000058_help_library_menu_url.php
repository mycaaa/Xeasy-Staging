<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * HELP-LOOP-01 (17 Dec 2026): the Help Videos menu points at /help-library (a cached redirect loops on /help-videos
 * in some browsers). Only the menu url changes. Safe to run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        try {
            DB::connection('expense')->table('menus')->whereIn('url', ['help-videos', '/help-videos'])
                ->update(['url' => 'help-library', 'updated_at' => now()]);
        } catch (\Throwable $e) {
            Log::warning('Help library menu url: '.$e->getMessage());
        }
    }

    public function down(): void
    {
    }
};
