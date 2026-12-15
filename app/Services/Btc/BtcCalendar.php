<?php

namespace App\Services\Btc;

use Carbon\Carbon;

/**
 * Point 110 (15 Dec 2026): Admin Booking Required - the booking (travel / activity) date may be chosen only after a
 * minimum notice of N working days (default 3): today and the next N working days are not allowed. Working days skip
 * the weekly off (Sunday) and any company holidays listed in config btc.holidays (Y-m-d).
 */
class BtcCalendar
{
    public static function leadDays(): int
    {
        return max(0, (int) config('btc.admin_booking_lead_working_days', 3));
    }

    public static function isWorkingDay(Carbon $d): bool
    {
        return ! in_array((int) $d->dayOfWeek, array_map('intval', (array) config('btc.weekly_off', [0])), true)
            && ! in_array($d->toDateString(), (array) config('btc.holidays', []), true);
    }

    /** The first date that may be chosen for an admin booking made today. */
    public static function earliestBookingDate(?Carbon $today = null): Carbon
    {
        $d = ($today ?? now())->copy()->startOfDay();
        $n = 0;
        while ($n < self::leadDays()) {
            $d->addDay();
            if (self::isWorkingDay($d)) {
                $n++;
            }
        }

        return $d->addDay();
    }
}
