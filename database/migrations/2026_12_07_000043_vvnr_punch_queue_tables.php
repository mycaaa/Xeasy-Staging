<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * 7 Dec 2026, testing point 70: VVNR app bill upload failed with "Table 'xeasy_vvnr.tbl_extraction_queue' doesn't
 * exist". Since 6 Dec the app's bill reading works for VVNR too, so the upload queues the read bill for the
 * punch-to-claim mover (punch:run-queue --company=11), and the VVNR database never had the queue table.
 * Creates in the VVNR database, with the same structure as the VNR one:
 *  - tbl_extraction_queue (empty)
 *  - column_field_mapping, with VNR's rows (which read field goes to which claim field), only if it is missing
 * Only in the Xeasy VVNR database (name starting with xeasy); the original VVNR database is never touched.
 * Additive and idempotent; nothing existing is changed.
 */
return new class extends Migration
{
    private string $from = 'expense';

    private string $to = 'expense_vvnr';

    public function up(): void
    {
        try {
            $dbName = (string) DB::connection($this->to)->getDatabaseName();
            DB::connection($this->to)->getPdo();
        } catch (\Throwable $e) {
            Log::warning('VVNR punch queue tables: VVNR database not reachable: '.$e->getMessage());

            return;
        }
        // only the new application's own VVNR database (xeasy_vvnr); the original VVNR database is never changed
        if (! str_starts_with(strtolower($dbName), 'xeasy')) {
            Log::info("VVNR punch queue tables: {$dbName} is not the Xeasy VVNR database - nothing changed");

            return;
        }
        foreach (['tbl_extraction_queue' => false, 'column_field_mapping' => true] as $table => $copyRows) {
            if (Schema::connection($this->to)->hasTable($table) || ! Schema::connection($this->from)->hasTable($table)) {
                continue;
            }
            $create = (array) DB::connection($this->from)->selectOne("SHOW CREATE TABLE `{$table}`");
            $sql = (string) ($create['Create Table'] ?? array_values($create)[1] ?? '');
            if ($sql === '') {
                continue;
            }
            $sql = preg_replace('/\sAUTO_INCREMENT=\d+/', '', $sql);
            try {
                DB::connection($this->to)->statement($sql);
                if ($copyRows) {
                    foreach (DB::connection($this->from)->table($table)->get()->chunk(200) as $chunk) {
                        DB::connection($this->to)->table($table)->insert($chunk->map(fn ($r) => (array) $r)->all());
                    }
                }
            } catch (\Throwable $e) {
                Log::warning("VVNR punch queue tables: {$table} not created: ".$e->getMessage());
            }
        }
    }

    public function down(): void
    {
        // keep the tables
    }
};
