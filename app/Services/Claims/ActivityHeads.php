<?php

namespace App\Services\Claims;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ACT-HEAD-OUT-01 (4 Dec 2026, testing point 66): an activity claim (y*_g7_expensefilldata) can hold an amount under
 * a head that is not ticked for its activity in the Expense head mapping (Exp 158376: Field Day with Business
 * Entertainment Rs 1,300). The claim's total counts it, but the screens listed only the ticked heads, so the head-wise
 * list did not add up to the total and verification dropped the head from the verified lines.
 *
 * extra() returns such heads - any head whose column holds an amount (claimed, verified or approved) and is not in
 * the list the screen already shows - so every claim window and the verification save show and keep them, marked
 * 'outside the activity's head list'. Nothing is written here; amounts already saved are not touched.
 */
class ActivityHeads
{
    public const NOTE = "not in this activity's head list";

    private static array $cols = [];

    public static function slug(string $label): string
    {
        $v = preg_replace('/[^A-Za-z0-9 ]/', '', $label);
        $v = preg_replace('/\s+/', '_', trim((string) $v));
        $v = preg_replace('/__+/', '_', (string) $v);

        return strtolower((string) $v);
    }

    /**
     * Heads of this claim holding an amount but not in $shownValues (column names already listed).
     * Each: ['label', 'value', 'field_type', 'has_file', 'file_required', 'outside' => true].
     */
    public static function extra(string $conn, int $yearId, int $expId, array $shownValues, $fillRow = null): array
    {
        try {
            $table = "y{$yearId}_g7_expensefilldata";
            $key = $conn.'|'.$table;
            if (! isset(self::$cols[$key])) {
                self::$cols[$key] = array_flip(Schema::connection($conn)->getColumnListing($table));
            }
            $cols = self::$cols[$key];
            $row = $fillRow ?: DB::connection($conn)->table($table)->where('ExpId', $expId)->first();
            if (! $row) {
                return [];
            }
            $row = (array) $row;
            $shown = array_flip($shownValues);
            $out = [];
            $heads = DB::connection($conn)->table('adv_expense_head_category')->orderBy('expense_head_name')
                ->get(['expense_head_name', 'field_type', 'has_file', 'file_required']);
            foreach ($heads as $h) {
                $v = self::slug((string) $h->expense_head_name);
                if ($v === '' || isset($shown[$v]) || ! isset($cols[$v]) || in_array($v, ['crop_list', 'variety_list'], true)) {
                    continue;
                }
                if (($h->field_type ?? 'number') === 'text') {
                    continue;
                }
                $has = false;
                foreach (['', 'ver_', 'app_'] as $p) {
                    $val = $row[$p.$v] ?? null;
                    if (is_numeric($val) && (float) $val > 0) {
                        $has = true;
                    }
                }
                if ($has) {
                    $shown[$v] = true;
                    $out[] = ['label' => (string) $h->expense_head_name, 'value' => $v, 'file_input' => 'file_'.$v.'[]',
                        'field_type' => $h->field_type ?? 'number', 'has_file' => (bool) ($h->has_file ?? false), 'file_required' => false, 'outside' => true];
                }
            }

            return $out;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('ACT-HEAD-OUT-01 extra heads failed', ['exp' => $expId, 'e' => $e->getMessage()]);

            return [];
        }
    }
}
