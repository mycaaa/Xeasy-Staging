<?php

use App\Services\Claims\ActivityFiles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * 8 Dec 2026 (testing point 78): activity bills saved since 26 Nov 2026 get their file names in the claim's own
 * file columns (Img_1..Img_5), as new ones now do, so the draft list shows them instead of "No image".
 * Only claims whose file columns are all empty are touched. The original VVNR database is never changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['expense', 'expense_vvnr'] as $conn) {
            try {
                if (! str_starts_with(strtolower((string) DB::connection($conn)->getDatabaseName()), 'xeasy') && $conn !== 'expense') {
                    continue;
                }
                $activityIds = (Schema::connection($conn)->hasTable('claimtype') ? DB::connection($conn)->table('claimtype') : DB::table('claimtype'))->where('cgId', 7)->pluck('ClaimId')->all();
                if (! $activityIds) {
                    continue;
                }
                for ($y = 1; $y <= 20; $y++) {
                    if (! Schema::connection($conn)->hasTable("y{$y}_g7_expensefilldata") || ! Schema::connection($conn)->hasTable("y{$y}_expenseclaims")) {
                        continue;
                    }
                    $ids = DB::connection($conn)->table("y{$y}_expenseclaims as e")
                        ->join("y{$y}_g7_expensefilldata as g", 'g.ExpId', '=', 'e.ExpId')
                        ->whereIn('e.ClaimId', $activityIds)
                        ->where('e.CrDate', '>=', '2026-11-26')   // since activity bills go to Data Punching (point 26)
                        ->where('e.ClaimStatus', '!=', 'Deactivate')
                        ->where(fn ($q) => $q->whereNull('e.Img_1')->orWhere('e.Img_1', ''))
                        ->where(fn ($q) => $q->whereNull('e.Img_4')->orWhere('e.Img_4', ''))
                        ->pluck('e.ExpId')->all();
                    foreach ($ids as $id) {
                        ActivityFiles::syncToClaim($conn, $y, (int) $id);
                    }
                    if ($ids) {
                        Log::info("Activity bill files to claim: {$conn} y{$y} ".count($ids).' claims');
                    }
                }
            } catch (\Throwable $e) {
                Log::warning("Activity bill files to claim ({$conn}): ".$e->getMessage());
            }
        }
    }

    public function down(): void
    {
    }
};
