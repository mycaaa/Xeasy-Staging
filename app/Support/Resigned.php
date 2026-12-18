<?php

namespace App\Support;

/**
 * RESIGN-REQ-01 (18 Dec 2026, point 157): an employee whose employment status in Peepal is Resigned ('R', a
 * separation date today or later) or Deactive ('D', separation date passed) may not raise or submit new Advance or BTC
 * requests (drafts included). Viewing and tracking existing requests, advances and settlements is unchanged.
 */
class Resigned
{
    public const MESSAGE = 'Your resignation is recorded in Peepal, so new Advance and BTC requests cannot be raised or submitted. You can still view and track your existing requests, advances and settlements.';

    public static function blocks($employeeId): bool
    {
        $id = (int) $employeeId;
        if ($id <= 0 || ! function_exists('getStsUser')) {
            return false;
        }
        try {
            return in_array(getStsUser($id), ['R', 'D'], true);
        } catch (\Throwable $e) {
            return false;
        }
    }
}
