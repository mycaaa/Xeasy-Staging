<?php

namespace App\Services\Odometer;

use App\Support\CompanyYear;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ODO-AUDIT-01 (18 Dec 2026, point 154): Odometer Audit & Exception Monitoring - phase 1, from the stored claim data.
 * Read only: nothing is changed, blocked or deducted. Running-km claims (ClaimId 7) of VNR and VVNR, live ones only.
 * The database does the grouping (the VVNR year alone has ~145,000 claims).
 *
 *   duplicate_reading  same opening + closing on two claims (same employee on another date / another employee /
 *                      an employee of the other company)                                          High
 *   same_photo_file    the same stored photo file on two claims                                    High
 *   overlap            km range overlapping the previous trip of the employee on the same vehicle  Medium
 *   sequence           opening below the previous closing (not overlapping) or > SEQ_JUMP km above Medium
 *   ocr_mismatch       the reading read from the photo differs from the one claimed (> OCR_TOLERANCE km) Low
 *
 * Phase 2 (photo content: the same picture under another file name, edited copies, the capture date in the photo)
 * needs a fingerprint of every photo and runs as a background job.
 */
class OdometerAudit
{
    public const SEQ_JUMP = 1000;

    public const OCR_TOLERANCE = 20;   // employees correct misread photos every day; only bigger gaps are listed

    public const MIN_READING = 100;

    public const TYPES = [
        'duplicate_reading' => 'Duplicate reading combination',
        'same_photo_file' => 'Same photo file reused',
        'overlap' => 'Overlapping KM readings',
        'sequence' => 'Odometer sequence mismatch',
        'ocr_mismatch' => 'Photo and reading mismatch',
    ];

    public const COMPANIES = [1 => ['VNR', 'expense'], 11 => ['VVNR', 'expense_vvnr']];

    /**
     * @param  int[]  $companies  1 and/or 11
     * @param  array<int,int>  $years  company => YearId (the same financial year in each company)
     * @return array<int,array> exception rows
     */
    public static function run(array $companies, array $years, ?int $month = null, ?int $empId = null, ?string $type = null): array
    {
        $want = fn (string $t) => ! $type || $type === $t;
        $out = [];
        $bases = [];
        foreach ($companies as $co) {
            $yearId = (int) ($years[$co] ?? 0);
            if (! ($base = self::base($co, $yearId))) {
                continue;
            }
            [$conn, $sql] = $base;
            $db = DB::connection($conn);
            $db->statement('SET SESSION group_concat_max_len = 4194304');   // long member lists are not cut off
            [$scopeSql, $scopeArgs] = self::scope($month, $empId);

            if ($want('overlap') || $want('sequence')) {
                $lag = 'PARTITION BY x.CrBy, x.veh ORDER BY x.BillDate, x.ExpId';
                $rows = $db->select("SELECT * FROM (SELECT x.*, LAG(x.o) OVER ({$lag}) po, LAG(x.c) OVER ({$lag}) pc, LAG(x.ExpId) OVER ({$lag}) pexp,
                        LAG(x.BillDate) OVER ({$lag}) pbd FROM ({$sql}) x WHERE x.c > x.o) y
                    WHERE y.pc IS NOT NULL AND (y.o < y.pc OR y.o - y.pc > ".self::SEQ_JUMP.") {$scopeSql} ORDER BY y.BillDate DESC, y.ExpId DESC", $scopeArgs);
                foreach ($rows as $r) {
                    $prev = (object) ['co' => $co, 'ExpId' => $r->pexp, 'CrBy' => $r->CrBy, 'BillDate' => $r->pbd, 'o' => (int) $r->po, 'c' => (int) $r->pc];
                    if ((int) $r->o < (int) $r->pc && (int) $r->po < (int) $r->c) {
                        if ((int) $r->o === (int) $r->po && (int) $r->c === (int) $r->pc) {
                            continue;   // identical readings: listed as a duplicate reading
                        }
                        if ($want('overlap')) {
                            $out[] = self::row('overlap', 'Medium', $co, $r, $prev, 'KM '.max((int) $r->o, (int) $r->po).' - '.min((int) $r->c, (int) $r->pc).' also on the previous trip ('.substr((string) $r->pbd, 0, 10).')');
                        }
                    } elseif ($want('sequence')) {
                        $gap = (int) $r->o - (int) $r->pc;
                        $out[] = self::row('sequence', 'Medium', $co, $r, $prev, $gap < 0
                            ? "Opening {$r->o} is ".abs($gap)." km below the previous closing {$r->pc}"
                            : "Opening {$r->o} is {$gap} km above the previous closing {$r->pc}");
                    }
                }
            }

            if ($want('duplicate_reading')) {
                // reading pairs as one number (opening * 10^8 + closing): all pairs of the company, kept compact, so the
                // pairs found in both companies can be picked out; member lists only for pairs seen more than once
                $k = 'x.o * 100000000 + x.c';
                $where = 'x.o >= '.self::MIN_READING.' AND x.c > x.o AND x.c < 100000000';
                $pairSets[$co] = array_flip(array_map('intval', array_column($db->select("SELECT DISTINCT {$k} k FROM ({$sql}) x WHERE {$where}"), 'k')));
                $multi[$co] = $db->select("SELECT {$k} k, GROUP_CONCAT(CONCAT(x.ExpId, ':', x.CrBy, ':', DATE(x.BillDate)) SEPARATOR ',') m FROM ({$sql}) x
                    WHERE {$where} GROUP BY x.o, x.c HAVING COUNT(*) > 1");
                $bases[$co] = [$conn, $sql, $where, $k];
            }

            if ($want('same_photo_file')) {
                $files = $db->select("SELECT f, GROUP_CONCAT(DISTINCT CONCAT(ExpId, ':', side) SEPARATOR ',') m FROM (
                        SELECT x.ExpId, 'opening' side, SUBSTRING_INDEX(x.op, '/', -1) f FROM ({$sql}) x WHERE x.op IS NOT NULL AND LENGTH(x.op) > 8
                        UNION ALL SELECT x.ExpId, 'closing' side, SUBSTRING_INDEX(x.cl, '/', -1) f FROM ({$sql}) x WHERE x.cl IS NOT NULL AND LENGTH(x.cl) > 8
                    ) z GROUP BY f HAVING COUNT(DISTINCT ExpId) > 1");
                $pairs = [];
                foreach ($files as $g) {
                    $m = array_map(fn ($s) => explode(':', $s), explode(',', $g->m));
                    foreach ($m as $a) {
                        foreach ($m as $b) {
                            if ($a[0] !== $b[0]) {
                                $pairs[(int) $a[0]] ??= [(int) $b[0], $a[1], $b[1]];
                            }
                        }
                    }
                }
                foreach (self::details($co, $yearId, array_keys($pairs), $month, $empId) as $r) {
                    [$bId, $sa, $sb] = $pairs[(int) $r->ExpId];
                    $b = self::details($co, $yearId, [$bId])[0] ?? null;
                    $out[] = self::row('same_photo_file', 'High', $co, $r, $b ? (object) ((array) $b + ['co' => $co]) : null, "The {$sa} photo is the same file as the {$sb} photo of claim {$bId}");
                }
            }

            if ($want('ocr_mismatch') && Schema::connection($conn)->hasTable("y{$yearId}_temp_punch_7")) {
                $tol = self::OCR_TOLERANCE;
                foreach ($db->select("SELECT y.*, tp.opening ocr_o, tp.closeing ocr_c FROM ({$sql}) y JOIN y{$yearId}_temp_punch_7 tp ON tp.ExpId = y.ExpId
                        WHERE ((tp.opening > 0 AND ABS(tp.opening - y.o) > {$tol}) OR (tp.closeing > 0 AND ABS(tp.closeing - y.c) > {$tol})) {$scopeSql}
                        ORDER BY y.BillDate DESC", $scopeArgs) as $r) {
                    $d = [];
                    if ((float) $r->ocr_o > 0 && abs((float) $r->ocr_o - (int) $r->o) > $tol) {
                        $d[] = 'opening read '.(int) $r->ocr_o.', claimed '.$r->o;
                    }
                    if ((float) $r->ocr_c > 0 && abs((float) $r->ocr_c - (int) $r->c) > $tol) {
                        $d[] = 'closing read '.(int) $r->ocr_c.', claimed '.$r->c;
                    }
                    $out[] = self::row('ocr_mismatch', 'Low', $co, $r, null, ucfirst(implode('; ', $d)));
                }
            }
        }

        // duplicate readings: within a company and across VNR / VVNR
        if ($want('duplicate_reading') && ! empty($bases)) {
            $all = [];
            foreach ($multi ?? [] as $co => $groups) {
                foreach ($groups as $g) {
                    foreach (explode(',', $g->m) as $mm) {
                        [$exp, $emp, $date] = explode(':', $mm);
                        $all[(int) $g->k][] = ['co' => $co, 'exp' => (int) $exp, 'emp' => (int) $emp, 'date' => $date];
                    }
                }
            }
            if (count($pairSets ?? []) === 2) {
                [$c1, $c2] = array_keys($pairSets);
                $both = array_keys(array_intersect_key($pairSets[$c1], $pairSets[$c2]));
                unset($pairSets);
                foreach ([$c1, $c2] as $co) {
                    [$conn, $sql, $where, $k] = $bases[$co];
                    foreach (array_chunk($both, 2000) as $chunk) {
                        $in = implode(',', array_map('intval', $chunk));
                        foreach (DB::connection($conn)->select("SELECT {$k} k, x.ExpId, x.CrBy, DATE(x.BillDate) d FROM ({$sql}) x WHERE {$where} AND {$k} IN ({$in})") as $r) {
                            $m = ['co' => $co, 'exp' => (int) $r->ExpId, 'emp' => (int) $r->CrBy, 'date' => $r->d];
                            if (! in_array($m, $all[(int) $r->k] ?? [], true)) {
                                $all[(int) $r->k][] = $m;
                            }
                        }
                    }
                }
            }
            unset($multi);
            $hits = [];   // co => [exp => match]
            foreach ($all as $k => $members) {
                if (count($members) < 2) {
                    continue;
                }
                foreach ($members as $a) {
                    foreach ($members as $b) {
                        if ($a === $b || ($a['co'] === $b['co'] && $a['emp'] === $b['emp'] && $a['date'] === $b['date'])) {
                            continue;   // same employee and day: the duplicate-trip check (ODO-DUP-01) handles it
                        }
                        $hits[$a['co']][$a['exp']] ??= $b + ['how' => $a['co'] !== $b['co'] ? 'employee of the other company' : ($a['emp'] === $b['emp'] ? 'same employee, other date' : 'other employee')];
                    }
                }
            }
            foreach ($hits as $co => $byExp) {
                foreach (self::details($co, (int) $years[$co], array_keys($byExp), $month, $empId) as $r) {
                    $b = $byExp[(int) $r->ExpId];
                    $mb = (object) ['co' => $b['co'], 'ExpId' => $b['exp'], 'CrBy' => $b['emp'], 'BillDate' => $b['date'], 'o' => (int) $r->o, 'c' => (int) $r->c];
                    $out[] = self::row('duplicate_reading', 'High', $co, $r, $mb, "Same readings {$r->o} - {$r->c} ({$b['how']})");
                }
            }
        }

        usort($out, fn ($a, $b) => [$b['risk'] === 'High', $b['bill_date'], $b['exp_id']] <=> [$a['risk'] === 'High', $a['bill_date'], $a['exp_id']]);

        return $out;
    }

    /** [connection, SQL of the live running-km claims with a vehicle key] for a company / year, or null. */
    private static function base(int $co, int $yearId): ?array
    {
        $conn = self::COMPANIES[$co][1] ?? null;
        $t = "y{$yearId}_expenseclaims";
        if (! $conn || $yearId <= 0 || ! Schema::connection($conn)->hasTable($t)) {
            return null;
        }
        $g1 = "y{$yearId}_g1_expensefilldata";
        $hasG1 = Schema::connection($conn)->hasTable($g1) && Schema::connection($conn)->hasColumn($g1, 'VehicleReg');
        $veh = $hasG1 ? "COALESCE(NULLIF(UPPER(REPLACE(REPLACE(REPLACE(g.VehicleReg, ' ', ''), '-', ''), '.', '')), ''), CONCAT('W', COALESCE(e.WType, 0)))"
            : "CONCAT('W', COALESCE(e.WType, 0))";
        $sql = "SELECT e.ExpId, e.CrBy, e.BillDate, e.CrDate, e.ClaimStatus, e.FilledTAmt, CAST(e.odomtr_opening AS SIGNED) o, CAST(e.odomtr_closing AS SIGNED) c,
                e.opening_filepath op, e.closing_filepath cl, ".($hasG1 ? 'g.VehicleReg' : "''")." VehicleReg, {$veh} veh
            FROM {$t} e ".($hasG1 ? "LEFT JOIN {$g1} g ON g.ExpId = e.ExpId " : '')."
            WHERE e.ClaimId = 7 AND e.ClaimStatus NOT IN ('Deactivate', 'Deactivat') AND e.BillDate > '2000-01-01'";

        return [$conn, $sql];
    }

    private static function scope(?int $month, ?int $empId): array
    {
        $sql = '';
        $args = [];
        if ($month) {
            $sql .= ' AND MONTH(y.BillDate) = ?';
            $args[] = $month;
        }
        if ($empId) {
            $sql .= ' AND y.CrBy = ?';
            $args[] = $empId;
        }

        return [$sql, $args];
    }

    /** The claims (in scope) among $expIds. */
    private static function details(int $co, int $yearId, array $expIds, ?int $month = null, ?int $empId = null): array
    {
        if (! $expIds || ! ($base = self::base($co, $yearId))) {
            return [];
        }
        [$conn, $sql] = $base;
        [$scopeSql, $scopeArgs] = self::scope($month, $empId);
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $expIds))), 1000) as $chunk) {
            $in = implode(',', $chunk);
            foreach (DB::connection($conn)->select("SELECT * FROM ({$sql}) y WHERE y.ExpId IN ({$in}) {$scopeSql}", $scopeArgs) as $r) {
                $out[] = $r;
            }
        }

        return $out;
    }

    private static function row(string $type, string $risk, int $co, object $a, ?object $b, string $detail): array
    {
        return [
            'type' => $type, 'type_label' => self::TYPES[$type], 'risk' => $risk,
            'company' => self::COMPANIES[$co][0], 'company_id' => $co, 'emp_id' => (int) $a->CrBy,
            'exp_id' => (int) $a->ExpId, 'bill_date' => substr((string) $a->BillDate, 0, 10), 'upload_date' => substr((string) ($a->CrDate ?? ''), 0, 10),
            'opening' => (int) $a->o, 'closing' => (int) $a->c, 'km' => max(0, (int) $a->c - (int) $a->o),
            'vehicle' => (string) ($a->VehicleReg ?? ''), 'status' => (string) ($a->ClaimStatus ?? ''), 'amount' => (float) ($a->FilledTAmt ?? 0),
            'm_company' => $b ? self::COMPANIES[(int) ($b->co ?? $co)][0] : '', 'm_emp_id' => $b ? (int) $b->CrBy : 0, 'm_exp_id' => $b ? (int) $b->ExpId : 0,
            'm_bill_date' => $b ? substr((string) $b->BillDate, 0, 10) : '', 'm_readings' => $b ? ((int) $b->o).' - '.((int) $b->c) : '',
            'detail' => $detail,
        ];
    }

    /** The same financial year in each company, from the session's year. */
    public static function years(string $sessConn, int $sessYear): array
    {
        $out = [];
        foreach (self::COMPANIES as $co => [, $conn]) {
            $out[$co] = CompanyYear::same($sessConn, $sessYear, $conn);
        }

        return $out;
    }
}
