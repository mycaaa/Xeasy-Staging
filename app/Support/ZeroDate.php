<?php

namespace App\Support;

/**
 * D-09 (11 Nov 2026): "no date yet" was stored as 0000-00-00. From the year-table consolidation it is NULL, and old
 * rows keep the zero date until they are converted, so code must treat both (and an empty string) as "no date".
 *   ZeroDate::none($d)  true for null, '', 0000-00-00 and 0000-00-00 00:00:00
 *   ZeroDate::has($d)   the opposite
 * EHOME-DATE-01 (17 Dec 2026, testing point 142): the app's list feed (Close_list) sends "no date" as 1970-01-01 (the app
 * shows that as blank); the web screens that read the same feed showed it as 01/01/1970. 1970-01-01 and the MySQL
 * "-0001-11-30" form of a zero date are "no date" too.
 *   ZeroDate::cleanRows($rows)  the feed's rows with every such date field set to null, for web screens
 */
final class ZeroDate
{
    public static function none($date): bool
    {
        if ($date === null || $date === false) {
            return true;
        }
        if ($date instanceof \DateTimeInterface) {
            return false;
        }
        $s = trim((string) $date);

        return $s === '' || str_starts_with($s, '0000-00-00') || str_starts_with($s, '1970-01-01') || str_starts_with($s, '-0001-11-30');
    }

    /** Rows of an app list feed with "no date" values (1970-01-01, 0000-00-00, '') in date fields set to null. */
    public static function cleanRows($rows)
    {
        if (! is_array($rows)) {
            return $rows;
        }
        foreach ($rows as &$row) {
            if (! is_array($row)) {
                continue;
            }
            foreach ($row as $k => $v) {
                if (stripos((string) $k, 'date') !== false && (is_string($v) || $v === null) && self::none($v)) {
                    $row[$k] = null;
                }
            }
        }
        unset($row);

        return $rows;
    }

    public static function has($date): bool
    {
        return ! self::none($date);
    }
}
