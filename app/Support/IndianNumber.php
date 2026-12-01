<?php

namespace App\Support;

/**
 * BTC-DASH-58 (1 Dec 2026): Indian digit grouping (12,34,567) for amounts on screens.
 */
class IndianNumber
{
    public static function format(float $n, int $decimals = 0): string
    {
        $neg = $n < 0;
        $s = number_format(abs($n), $decimals, '.', '');
        [$int, $dec] = array_pad(explode('.', $s), 2, null);
        if (strlen($int) > 3) {
            $last = substr($int, -3);
            $rest = substr($int, 0, -3);
            $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
            $int = $rest.','.$last;
        }

        return ($neg ? '-' : '').$int.($dec !== null ? '.'.$dec : '');
    }
}
