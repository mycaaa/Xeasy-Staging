<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * 11 Dec 2026 (testing point 87): activity bills skip Data Punching again (ACT-PUNCH-02). Activity bills saved since
 * 26 Nov 2026 that are still waiting in Data Punching (Submitted, nothing punched) are moved on as the original process
 * did: punched with the employee's own amount and ready for Verification. Bills already punched, deactivated or
 * further along are not touched. The original VVNR database is never changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['expense', 'expense_nursery', 'expense_vvnr'] as $conn) {
            try {
                $db = strtolower((string) DB::connection($conn)->getDatabaseName());
                if ($conn !== 'expense' && ! str_starts_with($db, 'xeasy')) {
                    continue;
                }
                $ct = Schema::connection($conn)->hasTable('claimtype') ? DB::connection($conn)->table('claimtype') : DB::table('claimtype');
                $activityIds = $ct->where('cgId', 7)->pluck('ClaimId')->all();
                if (! $activityIds) {
                    continue;
                }
                for ($y = 1; $y <= 20; $y++) {
                    if (! Schema::connection($conn)->hasTable("y{$y}_expenseclaims")) {
                        continue;
                    }
                    $n = DB::connection($conn)->table("y{$y}_expenseclaims")
                        ->whereIn('ClaimId', $activityIds)
                        ->where('CrDate', '>=', '2026-11-26')
                        ->where('ClaimStatus', 'Submitted')
                        ->where(fn ($q) => $q->whereNull('FilledBy')->orWhere('FilledBy', 0))
                        ->update([
                            'ClaimStatus' => 'Filled', 'ClaimAtStep' => 2,
                            'FilledBy' => DB::raw('CrBy'), 'FilledDate' => DB::raw('CrDate'), 'FilledOkay' => 1,
                            'VerifyTAmt' => DB::raw('FilledTAmt'), 'ApprTAmt' => DB::raw('FilledTAmt'), 'FinancedTAmt' => DB::raw('FilledTAmt'),
                        ]);
                    if ($n) {
                        Log::info("Activity bills skip punching: {$conn} y{$y} {$n} claims");
                    }
                }
            } catch (\Throwable $e) {
                Log::warning("Activity bills skip punching ({$conn}): ".$e->getMessage());
            }
        }
    }

    public function down(): void
    {
    }
};
