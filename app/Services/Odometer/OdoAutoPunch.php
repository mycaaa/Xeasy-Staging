<?php

namespace App\Services\Odometer;

use App\Services\Claims\ClaimChangeTracker;
use App\Services\Claims\ClaimTransition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * ODO-AUTO-01 (4 Dec 2026, testing point 65, approved 4 Dec): automatic punching of running-km entries.
 *
 * Until now every running-km entry waited on Verifier > Verify (Running Km) until a verifier clicked Verify - that
 * click is the odometer punching (km, eligible rate, amount, status Filled, step 3). Now the system does the same
 * update by itself for a clean entry:
 *  - uploaded in time (Supply Chain the same day, other departments the same or next day - LateOdometer), or late
 *    and released by a Finance verifier with Punch All on the Late Odometer screen;
 *  - both photos and both readings present, closing above opening;
 *  - readings not changed by hand (no 'Odometer readings changed' entry, not edited, photo reading = typed reading
 *    where the system read the photo);
 *  - no odometer check open: possible duplicate, opening below the previous closing / too many km in a day,
 *    back-dated approval pending, employee did not agree, rate set by hand, no eligible rate.
 * Anything else stays on Verify (Running Km) for individual verification, as before. Entries uploaded before the
 * go-live date (odo_late_settings.effective_date) are not touched. Every auto-punch is recorded in odo_auto_punches
 * and the claim change log (source odo_auto_punch / odo_late_punch_all), and shows on Verify (Running Km) as 'Auto'.
 * After punching nothing changes: employee confirmation, verification, approval and payment run as today.
 */
class OdoAutoPunch
{
    public const AUTO = 'auto';

    public const LATE = 'late_punch_all';

    public static function home(): string
    {
        return (string) config('database.default');
    }

    public static function ready(): bool
    {
        try {
            return (bool) config('claim_rules.running_km.auto_punch', true) && LateOdometer::ready()
                && Schema::connection(self::home())->hasTable('odo_auto_punches');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** ExpIds (of these, or of the year when null) punched by the system. [exp_id => source] */
    public static function autoIds(string $conn, int $yearId, ?array $expIds = null): array
    {
        if (! self::ready() || ($expIds !== null && ! $expIds)) {
            return [];
        }

        return DB::connection(self::home())->table('odo_auto_punches')->where('conn', $conn)->where('year_id', $yearId)
            ->when($expIds !== null, fn ($q) => $q->whereIn('exp_id', array_map('intval', $expIds)))
            ->pluck('source', 'exp_id')->all();
    }

    private static array $colCache = [];

    /**
     * The claim columns punching reads - only those the year table really has (5 Dec, point 67: a column present on
     * staging but not on another server, e.g. Backdate_RM_Status, made the whole Punch All fail with 'needs a
     * database update'). A missing optional column simply reads as empty.
     */
    private static function claimCols(string $conn, string $table): array
    {
        $want = array_values(array_unique(array_merge(['ExpId', 'ClaimId', 'CrBy', 'CrDate', 'BillDate', 'ClaimStatus', 'v_verify', 'WType', 'With_Driver',
            'opening_filepath', 'closing_filepath', 'offline_opening_filepath', 'offline_clossing_filepath', 'temp_punch_id', 'is_manually_edited',
            'Backdate_Odometer_Status', 'Backdate_RM_Status', 'FilledOkay', 'FilledTAmt', 'odomtr_opening', 'odomtr_closing'], ClaimChangeTracker::trackedColumns())));
        $have = self::$colCache[$conn.'|'.$table] ??= array_flip(Schema::connection($conn)->getColumnListing($table));

        return array_values(array_filter($want, fn ($c) => isset($have[$c])));
    }

    /** Why this entry needs a verifier (null = clean, may be punched by the system). */
    public static function reason(string $conn, int $yearId, object $c): ?string
    {
        $has = fn ($f) => trim((string) ($c->{$f} ?? '')) !== '';
        if (! ($has('opening_filepath') || $has('offline_opening_filepath')) || ! ($has('closing_filepath') || $has('offline_clossing_filepath'))) {
            return 'opening or closing photo missing';
        }
        $open = (float) ($c->odomtr_opening ?? -1);
        $close = (float) ($c->odomtr_closing ?? 0);
        if ($open < 0 || $close <= 0) {
            return 'opening or closing reading missing';
        }
        if ($close <= $open) {
            return 'closing reading is not above the opening';
        }
        if ((int) ($c->is_manually_edited ?? 0) === 1) {
            return 'readings edited by hand';
        }
        if ((int) ($c->FilledOkay ?? 0) === 2) {
            return 'the employee did not agree with the readings';
        }
        if (in_array(strtoupper((string) ($c->Backdate_Odometer_Status ?? '')), ['P', 'R'], true)) {
            return 'back-dated odometer approval '.(strtoupper((string) $c->Backdate_Odometer_Status) === 'P' ? 'pending' : 'rejected');
        }
        // changed by hand: the 'Odometer readings changed' entry (VNR app) or the photo reading differs from the typed one
        try {
            $manual = DB::connection(self::home())->table('odo_manual_readings')->where('conn', $conn)->where('year_id', $yearId)
                ->where('exp_id', (int) $c->ExpId)->where('status', '!=', 'not_needed')->value('reason');
            if ($manual !== null) {
                return 'readings changed by the employee ('.$manual.')';
            }
        } catch (\Throwable $e) {
        }
        try {
            $tp = (int) ($c->temp_punch_id ?? 0);
            $tbl = "y{$yearId}_temp_punch_7";
            if ($tp > 0 && Schema::connection($conn)->hasTable($tbl)) {
                $ocr = DB::connection($conn)->table($tbl)->where('id', $tp)->first(['opening', 'closeing']);
                $tol = (float) config('claim_rules.odometer.ocr_tolerance_km', 1);
                if ($ocr && (float) $ocr->opening > 0 && abs((float) $ocr->opening - $open) > $tol) {
                    return 'opening differs from the photo reading ('.(int) $ocr->opening.')';
                }
                if ($ocr && (float) $ocr->closeing > 0 && abs((float) $ocr->closeing - $close) > $tol) {
                    return 'closing differs from the photo reading ('.(int) $ocr->closeing.')';
                }
            }
        } catch (\Throwable $e) {
        }
        $issues = \App\Services\Claims\OdometerContinuity::issues($conn, $yearId, (int) $c->ExpId);
        if ($issues) {
            return 'odometer check: '.mb_substr(implode(' ', array_column($issues, 'text')), 0, 200);
        }
        if (\App\Services\Claims\DuplicateOdometer::conflicts($conn, $yearId, [$c])) {
            return 'possible duplicate odometer reading';
        }
        if (\App\Services\Claims\RunningKmRate::ready() && \App\Services\Claims\RunningKmRate::override($conn, $yearId, (int) $c->ExpId)) {
            return 'rate set by hand';
        }

        return null;
    }

    /** Eligible rate on the trip date (the rate Verify uses); RateController reads the session, so it is set for the call. */
    private static function rate(string $conn, int $yearId, object $c): float
    {
        $keep = ['expense_connection' => session('expense_connection'), 'year_id' => session('year_id')];
        try {
            session(['expense_connection' => $conn, 'year_id' => $yearId]);

            return (float) (new \App\Http\Controllers\admin\RateController)->getRatePerKM((int) $c->CrBy, (string) $c->BillDate, (int) ($c->WType ?: 2), 0, $c->With_Driver ?? null);
        } catch (\Throwable $e) {
            Log::warning('ODO-AUTO-01 rate failed', ['exp' => $c->ExpId, 'e' => $e->getMessage()]);

            return 0.0;
        } finally {
            session($keep);
        }
    }

    /**
     * Punch one entry the way Verify (Running Km) does. Returns [true, null, null] or [false, reason, kind]:
     * kind 'check' = the entry needs individual verification (changed readings, open odometer check, no rate);
     * kind 'error' = not punched for another reason (already punched, not allowed, technical) - nothing to verify.
     * $source: AUTO (in time) or LATE (Punch All on the Late Odometer screen).
     */
    public static function punch(string $conn, int $yearId, int $expId, string $source, ?int $userId = null, ?int $actorEmp = null): array
    {
        // point 67: whatever goes wrong with one entry is reported for that entry; it never stops the others
        try {
            return self::punchOne($conn, $yearId, $expId, $source, $userId, $actorEmp);
        } catch (\Throwable $e) {
            Log::error('ODO-AUTO-01 punch failed', ['conn' => $conn, 'year' => $yearId, 'exp' => $expId, 'source' => $source, 'e' => $e->getMessage()]);
            $msg = $e instanceof \Illuminate\Database\QueryException
                ? 'not punched - database error: '.mb_substr((string) ($e->errorInfo[2] ?? $e->getMessage()), 0, 160)
                : 'not punched - '.mb_substr($e->getMessage(), 0, 160);

            return [false, $msg, 'error'];
        }
    }

    private static function punchOne(string $conn, int $yearId, int $expId, string $source, ?int $userId, ?int $actorEmp): array
    {
        $db = DB::connection($conn);
        $t = "y{$yearId}_expenseclaims";
        $c = $db->table($t)->where('ExpId', $expId)->first(self::claimCols($conn, $t));
        if (! $c || (int) $c->ClaimId !== 7) {
            return [false, 'claim not found', 'error'];
        }
        if (strtoupper((string) $c->v_verify) === 'Y' || ! in_array((string) $c->ClaimStatus, ['Submitted', 'Draft', 'Saved', 'Pending', ''], true)) {
            return [false, 'already punched ('.$c->ClaimStatus.')', 'error'];
        }
        if ($why = self::reason($conn, $yearId, $c)) {
            return [false, $why, 'check'];
        }
        $totKm = (float) $c->odomtr_closing - (float) $c->odomtr_opening;
        $rate = self::rate($conn, $yearId, $c);
        if ($rate <= 0) {
            return [false, 'no eligible rate found for the vehicle', 'check'];
        }
        $totAmt = round($totKm * $rate, 2);
        $filledAmt = (float) ($c->FilledTAmt ?? 0) > 0 ? $c->FilledTAmt : $totAmt;
        $wType = (int) ($c->WType ?: 2);
        $billDate = substr((string) $c->BillDate, 0, 10);
        $update = ['v_verify' => 'Y', 'TotKm' => $totKm, 'RatePerKM' => $rate, 'FilledTAmt' => $filledAmt, 'VerifyTAmt' => $totAmt,
            'ClaimStatus' => 'Filled', 'WType' => $wType, 'ClaimAtStep' => 3, 'FilledBy' => DB::raw('CrBy')];
        $logSource = $source === self::LATE ? 'odo_late_punch_all' : 'odo_auto_punch';
        $db->beginTransaction();
        try {
            ClaimTransition::guard($db, $yearId, $expId, 'Filled', $source === self::LATE ? 'verifier' : 'system', $logSource,
                $source === self::LATE ? 'Late odometer - Punch All' : 'Auto punch', $source === self::LATE ? 'manual' : 'auto', $actorEmp ?: null);
            (new ClaimChangeTracker($db, $yearId))->record($expId, $c, $update, $logSource, $source === self::LATE ? 'Late odometer - Punch All' : 'Auto punch',
                (int) $c->CrBy, $actorEmp ?: null);
            $n = $db->table($t)->where('ExpId', $expId)->where('v_verify', '!=', 'Y')->update($update);
            if (! $n) {
                $db->rollBack();

                return [false, 'already punched', 'error'];
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            Log::warning('ODO-AUTO-01 punch refused', ['exp' => $expId, 'source' => $source, 'e' => $e->getMessage()]);

            return [false, $e instanceof \App\Services\Claims\ClaimTransitionDenied ? $e->getMessage() : 'could not punch: '.mb_substr($e->getMessage(), 0, 150), 'error'];
        }
        // the same side tables Verify fills
        try {
            $wheel = ['DistTraOpen' => $c->odomtr_opening, 'DistTraClose' => $c->odomtr_closing, 'Totalkm' => $totKm, 'Rate_PerKm' => $rate,
                'FilledTAmt' => $filledAmt, 'JourneyStartDt' => $billDate, 'JourneyEndDt' => $billDate];
            $wt = "y{$yearId}_24_wheeler_entry";
            $db->table($wt)->where('ExpId', $expId)->exists() ? $db->table($wt)->where('ExpId', $expId)->update($wheel) : $db->table($wt)->insert(['ExpId' => $expId] + $wheel);
            $db->table("y{$yearId}_g1_expensefilldata")->insertOrIgnore(['ExpId' => $expId, 'VehicleType' => $wType, 'BillDate' => $billDate]);
        } catch (\Throwable $e) {
            Log::warning('ODO-AUTO-01 side tables', ['exp' => $expId, 'e' => $e->getMessage()]);
        }
        try {
            DB::connection(self::home())->table('odo_auto_punches')->insertOrIgnore(['conn' => $conn, 'year_id' => $yearId, 'exp_id' => $expId,
                'source' => $source, 'km' => $totKm, 'rate' => $rate, 'amount' => $totAmt, 'punched_by' => $userId ?: null, 'created_at' => now()]);
        } catch (\Throwable $e) {
        }

        return [true, null, null];
    }

    /**
     * Auto-punch the in-time, clean, un-punched entries uploaded from the go-live date (all of the year, or these ExpIds).
     * Late uploads are held for the Late Odometer screen instead. Returns ['punched' => n, 'left' => n, 'late' => n].
     */
    public static function run(string $conn, int $yearId, ?array $expIds = null, int $limit = 500): array
    {
        $out = ['punched' => 0, 'left' => 0, 'late' => 0];
        if (! self::ready() || ($expIds !== null && ! $expIds) || ! ($from = LateOdometer::effectiveDate())) {
            return $out;
        }
        $out['late'] = LateOdometer::sync($conn, $yearId, null, $expIds);
        $rows = LateOdometer::claims($conn, $yearId, null, $expIds, false, $from)
            ->filter(fn ($c) => (int) $c->gap <= (int) $c->allowed && in_array((string) $c->ClaimStatus, ['Submitted', 'Draft', 'Saved', 'Pending', ''], true))
            ->take($limit);
        if ($rows->isEmpty()) {
            return $out;
        }
        $done = DB::connection($conn)->table("y{$yearId}_expenseclaims")->whereIn('ExpId', $rows->pluck('ExpId')->all())->where('v_verify', 'Y')->pluck('ExpId')->flip();
        foreach ($rows as $r) {
            if (isset($done[$r->ExpId])) {
                continue;
            }
            [$ok] = self::punch($conn, $yearId, (int) $r->ExpId, self::AUTO);
            $ok ? $out['punched']++ : $out['left']++;
        }

        return $out;
    }
}
