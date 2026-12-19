<?php

namespace App\Services\Odometer;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Point 164 (19 Dec 2026): special relaxation of odometer upload timelines (Odometer Policy & Approval Settings).
 *
 * An active relaxation covers running-km entries whose odometer date (BillDate) is between odo_from and odo_to and
 * that were uploaded (CrDate) on or before upload_until:
 *  - skip_approval: they do not wait for late-upload (back-dated) approval; entries already waiting are released
 *  - treat_on_time: they are also not held for manual punching (Late Odometer) - punched like an on-time upload
 * Everything else (policy, departments, punching, verification, approval, payment) is unchanged.
 */
class OdoRelaxation
{
    private static array $rows = [];

    public static function ready(string $conn): bool
    {
        try {
            return Schema::connection($conn)->hasTable('odo_relaxations');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Active relaxations of the company database. */
    public static function active(string $conn): array
    {
        if (isset(self::$rows[$conn])) {
            return self::$rows[$conn];
        }
        $rows = [];
        try {
            if (self::ready($conn)) {
                $rows = DB::connection($conn)->table('odo_relaxations')->where('is_active', 1)->get()->all();
            }
        } catch (\Throwable $e) {
            Log::warning('OdoRelaxation: '.$e->getMessage());
        }

        return self::$rows[$conn] = $rows;
    }

    public static function flush(): void
    {
        self::$rows = [];
    }

    /**
     * SQL condition (alias e = the claims table) that is TRUE for entries NOT covered by a relaxation of this kind
     * ('approval' or 'late'), or '1=1' when none applies.
     */
    public static function notCoveredSql(string $conn, string $kind, string $alias = 'e'): string
    {
        $parts = [];
        foreach (self::active($conn) as $r) {
            if (($kind === 'approval' && ! (int) $r->skip_approval) || ($kind === 'late' && ! (int) $r->treat_on_time)) {
                continue;
            }
            $from = self::d($r->odo_from);
            $to = self::d($r->odo_to);
            $until = self::d($r->upload_until);
            if (! $from || ! $to || ! $until) {
                continue;
            }
            $parts[] = "(DATE({$alias}.BillDate) BETWEEN '{$from}' AND '{$to}' AND DATE({$alias}.CrDate) <= '{$until}')";
        }

        return $parts ? 'NOT ('.implode(' OR ', $parts).')' : '1=1';
    }

    /** Is one entry covered (odometer date, upload date)? */
    public static function covers(string $conn, string $kind, ?string $billDate, ?string $crDate): bool
    {
        $b = substr((string) $billDate, 0, 10);
        $c = substr((string) $crDate, 0, 10);
        if ($b === '' || $c === '') {
            return false;
        }
        foreach (self::active($conn) as $r) {
            if (($kind === 'approval' && ! (int) $r->skip_approval) || ($kind === 'late' && ! (int) $r->treat_on_time)) {
                continue;
            }
            if ($b >= self::d($r->odo_from) && $b <= self::d($r->odo_to) && $c <= self::d($r->upload_until)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Releases the entries a relaxation covers that are already waiting: late-upload approval pending ('P') is
     * cleared (so the month can be submitted and the entry punched as usual); with treat_on_time, their Late
     * Odometer hold is lifted too. Approved / rejected entries and punched entries are not touched.
     * Returns the number of entries released.
     */
    public static function release(string $conn, object $r): int
    {
        $from = self::d($r->odo_from);
        $to = self::d($r->odo_to);
        $until = self::d($r->upload_until);
        if (! $from || ! $to || ! $until) {
            return 0;
        }
        $done = 0;
        foreach (self::years($conn, $from, $to) as $yearId) {
            $t = "y{$yearId}_expenseclaims";
            if (! Schema::connection($conn)->hasTable($t)) {
                continue;
            }
            $ids = [];
            if ((int) $r->skip_approval && Schema::connection($conn)->hasColumn($t, 'Backdate_Odometer_Status')) {
                $ids = DB::connection($conn)->table($t)->where('ClaimId', 7)->where('Backdate_Odometer_Status', 'P')
                    ->whereDate('BillDate', '>=', $from)->whereDate('BillDate', '<=', $to)->whereDate('CrDate', '<=', $until)
                    ->pluck('ExpId')->map(fn ($v) => (int) $v)->all();
                foreach (array_chunk($ids, 500) as $chunk) {
                    DB::connection($conn)->table($t)->whereIn('ExpId', $chunk)->where('Backdate_Odometer_Status', 'P')
                        ->update(['Backdate_Odometer_Status' => null]);
                }
                $done += count($ids);
            }
            $home = DB::connection(LateOdometer::home());
            if (Schema::connection(LateOdometer::home())->hasTable('odo_late_uploads')) {
                $q = $home->table('odo_late_uploads')->whereIn('conn', [$conn, 'mobile_'.$conn])->where('year_id', $yearId)->where('status', 'pending')
                    ->where('bill_date', '>=', $from)->where('bill_date', '<=', $to)->where('uploaded_on', '<=', $until);
                if ((int) $r->treat_on_time) {
                    // lifted: punched like an on-time upload (OdoAutoPunch), no Punch All needed
                    $n = (clone $q)->update(['status' => 'relaxed', 'last_error' => 'special relaxation #'.$r->id, 'updated_at' => now()]);
                    $done += $n;
                } elseif ($ids) {
                    // still waits for Finance's Punch All, but no longer for the approval
                    (clone $q)->whereIn('exp_id', $ids)->where('last_error', 'like', '%approval%')->update(['last_error' => null, 'updated_at' => now()]);
                }
            }
        }

        return $done;
    }

    /** Year ids whose financial year overlaps the dates. */
    public static function years(string $conn, string $from, string $to): array
    {
        try {
            return DB::connection($conn)->table('financialyear')->where('FromDate', '<=', $to)->where('ToDate', '>=', $from)
                ->pluck('YearId')->map(fn ($v) => (int) $v)->all();
        } catch (\Throwable $e) {
            return array_filter([(int) \App\Support\CurrentYear::id($conn)]);
        }
    }

    private static function d($v): string
    {
        $s = substr((string) $v, 0, 10);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) ? $s : '';
    }
}
