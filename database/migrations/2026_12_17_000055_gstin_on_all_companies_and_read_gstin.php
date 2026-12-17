<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 17 Dec 2026, testing points 128 and 130 (GSTIN on lodging).
 *
 *  - 128: DB update 0009 added GSTIN / GSTIN_Status to y*_g1_expensefilldata of the main (VNR) database only, so on
 *    VVNR and Nursery the punch form dropped the GSTIN on Save and it was gone when the claim was opened again.
 *    The columns are added to every company database here.
 *  - 130: the lodging bill reader returns "GST Number"; y*_temp_punch_1 gets a gstin column and the field mapping
 *    gstin -> GSTIN, so the punch mover carries it into the punch form with the GST rate.
 *
 * Adds only (nothing is changed or removed); safe to run more than once.
 *   php artisan migrate --force --path=database/migrations/2026_12_17_000055_gstin_on_all_companies_and_read_gstin.php
 */
return new class extends Migration
{
    private array $connections = ['mysql', 'expense', 'expense_vvnr', 'expense_nursery'];

    public function up(): void
    {
        foreach ($this->expenseConnections() as $conn) {
            $db = DB::connection($conn);
            $schema = Schema::connection($conn);
            $mode = $db->selectOne('SELECT @@SESSION.sql_mode AS m')->m ?? '';
            $db->statement("SET SESSION sql_mode = ''");   // legacy zero dates in these tables
            try {
                foreach ($this->tables($conn, '^y[0-9]+_g1_expensefilldata$') as $t) {
                    $add = [];
                    if (! $schema->hasColumn($t, 'GSTIN')) {
                        $add[] = 'ADD COLUMN `GSTIN` VARCHAR(15) NULL';
                    }
                    if (! $schema->hasColumn($t, 'GSTIN_Status')) {
                        $add[] = 'ADD COLUMN `GSTIN_Status` VARCHAR(20) NULL';
                    }
                    if ($add) {
                        $db->statement("ALTER TABLE `{$t}` ".implode(', ', $add));
                    }
                }
                foreach ($this->tables($conn, '^y[0-9]+_temp_punch_1$') as $t) {
                    if (! $schema->hasColumn($t, 'gstin')) {
                        $db->statement("ALTER TABLE `{$t}` ADD COLUMN `gstin` VARCHAR(20) NULL AFTER `gst_tax_rate`");
                    }
                }
            } finally {
                $db->statement('SET SESSION sql_mode = ?', [$mode]);
            }

            if ($schema->hasTable('column_field_mapping')
                && ! $db->table('column_field_mapping')->where('claim_id', 1)->where('field_name', 'gstin')->exists()) {
                $db->table('column_field_mapping')->insert([
                    'claim_id' => 1, 'input_type' => 'Input', 'field_name' => 'gstin', 'map_with' => 'GSTIN',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        // The GSTIN columns may hold punched data by then; only the field mapping row is taken back.
        foreach ($this->expenseConnections() as $conn) {
            if (Schema::connection($conn)->hasTable('column_field_mapping')) {
                DB::connection($conn)->table('column_field_mapping')->where('claim_id', 1)->where('field_name', 'gstin')->delete();
            }
        }
    }

    private function tables(string $conn, string $regex): array
    {
        $db = DB::connection($conn)->getDatabaseName();

        return collect(DB::connection($conn)->select(
            'SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME REGEXP ?', [$db, $regex]
        ))->pluck('t')->all();
    }

    private function expenseConnections(): array
    {
        $seen = [];
        $result = [];
        foreach ($this->connections as $conn) {
            $config = config("database.connections.{$conn}");
            if (! is_array($config) || ! in_array($config['driver'] ?? '', ['mysql', 'mariadb'], true)) {
                continue;
            }
            $key = ($config['host'] ?? '').'|'.($config['port'] ?? '').'|'.($config['database'] ?? '');
            if (isset($seen[$key])) {
                continue;
            }
            try {
                if (! Schema::connection($conn)->hasTable('claimtype')) {
                    continue;
                }
            } catch (\Throwable $e) {
                continue;
            }
            $seen[$key] = true;
            $result[] = $conn;
        }

        return $result;
    }
};
