<?php

namespace App\Support;

/**
 * ELIG-LINK-01 (17 Dec 2026, testing point 140): signed links to the HRIMS eligibility pages.
 * HRIMS refuses its Eligibility pages without ts + sig (403 "Access key missing, invalid or expired").
 * sig = lower-case hex HMAC-SHA256 of "{page}|{scope}|{ts}" with the shared key (ELIGIBILITY_PAGES_KEY in .env only;
 * it never goes into a URL, the browser or git). Links are made fresh on each click (default life 60 minutes on HRIMS).
 */
class EligibilityLink
{
    public static function configured(): bool
    {
        return (string) config('services.eligibility.key', '') !== '';
    }

    public static function sign(string $page, string $scope, int $ts, ?string $key = null): string
    {
        return hash_hmac('sha256', "{$page}|{$scope}|{$ts}", $key ?? (string) config('services.eligibility.key', ''));
    }

    /** Signed link to one employee's eligibility page, or null when no key is set. */
    public static function employee(int $empId): ?string
    {
        if (! self::configured() || $empId <= 0) {
            return null;
        }
        $ts = time();

        return self::base().'/api/Eligibility_records?'.http_build_query(['empid' => $empId, 'ts' => $ts, 'sig' => self::sign('employee', (string) $empId, $ts)]);
    }

    /** Signed link to the department-wise list; $filters: cid, function_id, vertical_id, deptid, sub_dept_id, bu_id, zone_id, region_id, grade_id. */
    public static function list(array $filters = []): ?string
    {
        if (! self::configured()) {
            return null;
        }
        $allowed = ['cid', 'function_id', 'vertical_id', 'deptid', 'sub_dept_id', 'bu_id', 'zone_id', 'region_id', 'grade_id'];
        $q = array_intersect_key(array_filter($filters, fn ($v) => $v !== null && $v !== ''), array_flip($allowed));
        $ts = time();

        return self::base().'/api/Eligibility_records_dept?'.http_build_query($q + ['ts' => $ts, 'sig' => self::sign('list', '*', $ts)]);
    }

    private static function base(): string
    {
        return rtrim((string) config('services.eligibility.base', 'https://vnrseeds.co.in/public'), '/');
    }
}
