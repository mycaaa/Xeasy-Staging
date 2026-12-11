<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * APP-TOKEN-01 (11 Dec 2026): the app's login token is kept in Xeasy's own table as well as hrm_employee.
 *
 * hrm_employee.xeasy_tokenid / xeasy_tokenid_ios hold ONE token per employee and platform, and the HR database is
 * shared with the old expense system: a login in the old app (or on a second phone) overwrote it, and the Xeasy app
 * on the first phone then got "Invalid Employee!" on every screen (testing point 89, "My Team Last Odometer", all
 * three companies). Every Xeasy app login now also records its token here, a few per employee, so another login no
 * longer signs the earlier device out. The hrm_employee check is unchanged and still accepted.
 */
class AppToken
{
    public const TABLE = 'app_login_tokens';
    private const KEEP_PER_EMPLOYEE = 6;
    private const VALID_DAYS = 120;

    public static function clean(?string $token): string
    {
        $special = [':', '-', '`', '~', '^', '!', '@', '#', '$', '%', '&', '*', '(', ')', '{', '}', '_', '+'];

        return str_replace($special, '', (string) $token);
    }

    public static function remember(int $empId, string $cleanToken, string $platform = ''): void
    {
        if ($empId <= 0 || $cleanToken === '' || ! Memo::hasTable(null, self::TABLE)) {
            return;
        }
        try {
            $hash = hash('sha256', $cleanToken);
            $now = now();
            DB::table(self::TABLE)->updateOrInsert(
                ['employee_id' => $empId, 'token_hash' => $hash],
                ['platform' => substr($platform, 0, 20), 'last_used_at' => $now, 'created_at' => $now]
            );
            $keep = DB::table(self::TABLE)->where('employee_id', $empId)->orderByDesc('last_used_at')
                ->limit(self::KEEP_PER_EMPLOYEE)->pluck('id')->all();
            DB::table(self::TABLE)->where('employee_id', $empId)->whereNotIn('id', $keep)->delete();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** True when this employee logged in to the Xeasy app with this (cleaned) token recently. */
    public static function valid(int $empId, string $cleanToken): bool
    {
        if ($empId <= 0 || $cleanToken === '' || ! Memo::hasTable(null, self::TABLE)) {
            return false;
        }
        try {
            $hash = hash('sha256', $cleanToken);

            return Memo::remember("apptok:$empId:$hash", function () use ($empId, $hash) {
                $row = DB::table(self::TABLE)->where('employee_id', $empId)->where('token_hash', $hash)
                    ->where('last_used_at', '>=', now()->subDays(self::VALID_DAYS))->first(['id', 'last_used_at']);
                if (! $row) {
                    return false;
                }
                if (strtotime((string) $row->last_used_at) < time() - 86400) {
                    DB::table(self::TABLE)->where('id', $row->id)->update(['last_used_at' => now()]);
                }

                return true;
            }, 60);
        } catch (\Throwable $e) {
            return false;
        }
    }
}
