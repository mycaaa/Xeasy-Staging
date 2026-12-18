<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * RESIGN-FINAL-01 (18 Dec 2026, point 156): final expense submission of a resigned employee.
 *
 * When Peepal shows the employee as Resigned ('R': separation date today or later) or separated ('D'), the
 * current and the previous calendar month may be submitted at any time - no waiting for the month to end, no
 * last-submission-day block and no month-opening / late-submission permission from Finance. Before the submit
 * the employee confirms that it is the final submission; once a month is submitted it stays locked for him
 * (adding, changing and submitting again are refused). Finance can still return the month for correction
 * (decision 18 Dec 2026); it is then open again and can be submitted once more.
 * Every status seen, exception used, confirmation, final submission and refusal is written to resigned_final_log.
 * Nothing changes for other employees, and eligibility, limits, odometer checks, punching, verification,
 * approval and payment are untouched.
 */
class ResignedFinal
{
    public const CONFIRM = 'This is your final expense submission. After you submit, no further additions, changes or reopening of this month will be allowed.';

    public const LOCKED = 'Your final expense submission for this month is already made, so it cannot be submitted or changed again. If something has to be corrected, Finance can return the month to you.';

    /** Peepal status of the employee: 'A', 'R', 'D' or ''. */
    public static function status(int $empId): string
    {
        if ($empId <= 0 || ! function_exists('getStsUser')) {
            return '';
        }
        try {
            return (string) getStsUser($empId);
        } catch (\Throwable $e) {
            return '';
        }
    }

    public static function isResigned(int $empId): bool
    {
        return in_array(self::status($empId), ['R', 'D'], true);
    }

    /** Is this claim month (in financial year $yearId) the current or the previous calendar month? */
    public static function inWindow(string $conn, int $yearId, int $month): bool
    {
        if ($month < 1 || $month > 12) {
            return false;
        }
        $start = app(\App\Services\ClaimRules\ClaimSubmissionValidator::class)->fyStartYear($yearId, $conn);
        if ($start <= 0) {
            return false;
        }
        $ym = ($month >= 4 ? $start : $start + 1) * 12 + $month;
        $now = now('Asia/Kolkata');
        $cur = (int) $now->year * 12 + (int) $now->month;

        return $ym === $cur || $ym === $cur - 1;
    }

    /** Does the resigned-employee exception apply to this month? (Logs the status the first time it is seen / changes.) */
    public static function applies(string $conn, int $companyId, int $yearId, int $empId, int $month): bool
    {
        $st = self::status($empId);
        self::noteStatus($empId, $companyId, $st);

        return in_array($st, ['R', 'D'], true) && self::inWindow($conn, $yearId, $month);
    }

    /** What the exception allowed for this month that the normal rule would not have ('' = nothing). */
    public static function exceptionNote(string $conn, int $companyId, int $yearId, int $month, ?string $subPermission): string
    {
        $v = app(\App\Services\ClaimRules\ClaimSubmissionValidator::class);
        $out = [];
        $start = $v->fyStartYear($yearId, $conn);
        if ($start > 0 && $month >= 1 && $month <= 12) {
            $end = \Illuminate\Support\Carbon::create($month >= 4 ? $start : $start + 1, $month, 1, 0, 0, 0, 'Asia/Kolkata')->endOfMonth();
            if (now('Asia/Kolkata')->lessThanOrEqualTo($end)) {
                $out[] = 'submitted before the month ended';
            }
        }
        if (! \App\Services\ClaimRules\MonthSubmit::lateAllowed($conn, $yearId, 0, $month, $subPermission)
            && $v->submissionCutoff($companyId, $yearId, $month, $subPermission, $conn)) {
            $out[] = 'submitted after the last submission day without late-submission permission';
        }

        return implode('; ', $out);
    }

    /** Write one audit row (best effort). */
    public static function log(string $event, int $empId, int $companyId, int $yearId, int $month, ?string $source = null, ?string $detail = null): void
    {
        try {
            if (! Memo::hasTable(self::home(), 'resigned_final_log')) {
                return;
            }
            $st = self::status($empId);
            DB::connection(self::home())->table('resigned_final_log')->insert([
                'emp_id' => $empId, 'company_id' => $companyId, 'year_id' => $yearId, 'month' => max(0, min(12, $month)),
                'event' => mb_substr($event, 0, 30), 'emp_status' => $st !== '' ? $st : null, 'separation_date' => self::separationDate($empId),
                'source' => $source ? mb_substr($source, 0, 20) : null, 'detail' => $detail ? mb_substr($detail, 0, 255) : null, 'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('RESIGN-FINAL-01: audit log failed', ['emp' => $empId, 'event' => $event, 'e' => $e->getMessage()]);
        }
    }

    /** Status change log: a row when the employee's Peepal status differs from the last one logged (A is logged only after R / D). */
    private static function noteStatus(int $empId, int $companyId, string $st): void
    {
        static $done = [];
        if ($empId <= 0 || $st === '' || isset($done[$empId])) {
            return;
        }
        $done[$empId] = true;
        try {
            if (! Memo::hasTable(self::home(), 'resigned_final_log')) {
                return;
            }
            $last = DB::connection(self::home())->table('resigned_final_log')->where('emp_id', $empId)->where('event', 'status_seen')
                ->orderByDesc('id')->value('emp_status');
            if ($last === $st || ($last === null && $st === 'A')) {
                return;
            }
            self::log('status_seen', $empId, $companyId, 0, 0, null, $last === null ? 'first seen' : "changed from {$last}");
        } catch (\Throwable $e) {
        }
    }

    private static function separationDate(int $empId): ?string
    {
        try {
            $d = (string) DB::connection('hrims')->table('hrm_employee')->where('EmployeeID', $empId)->value('DateOfSepration');
        } catch (\Throwable $e) {
            return null;
        }

        return $d > '2000-01-01' ? substr($d, 0, 10) : null;
    }

    private static function home(): string
    {
        return (string) config('database.default');
    }
}
