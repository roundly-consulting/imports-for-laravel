<?php

declare(strict_types=1);

namespace RoundlyConsulting\Imports\Xlsx;

use Carbon\CarbonImmutable;

/**
 * Excel serial dates. In the 1900 system serial 1 is 1900-01-01 and serial 60 is Lotus' phantom
 * 1900-02-29 (no such day: refused); from 61 on, the bug shifts every date by one. In the 1904
 * system serial 0 is 1904-01-01. The fraction is the time of day, rounded to the second. The
 * result is wall-clock time in the given timezone — spreadsheets have no timezone.
 *
 * @internal
 */
final class SerialDate
{
    public const int MAX = 2_958_465;   // 9999-12-31

    /** The 1904 system counts from 1904-01-01, 1,462 days after the 1900 system's day 0. */
    public const int MAX_1904 = self::MAX - 1_462;

    public static function toDate(string $serial, bool $date1904, string $timezone): ?CarbonImmutable
    {
        if (! is_numeric($serial)) {
            return null;
        }

        $value = (float) $serial;

        if ($value < 0 || $value >= ($date1904 ? self::MAX_1904 : self::MAX) + 1 || (! $date1904 && $value >= 60 && $value < 61)) {
            return null;
        }

        $days = (int) floor($value);
        $seconds = (int) round(($value - $days) * 86400);

        if ($seconds >= 86400) {
            $days++;
            $seconds -= 86400;
        }

        // Counted in UTC (no DST jumps), then the same wall clock is labelled with $timezone: adding
        // the time of day as elapsed seconds to local midnight put noon at 13:00 on a DST day.
        $epoch = match (true) {
            $date1904 => CarbonImmutable::create(1904, 1, 1, 0, 0, 0, 'UTC'),
            $days < 60 => CarbonImmutable::create(1899, 12, 31, 0, 0, 0, 'UTC'),
            default => CarbonImmutable::create(1899, 12, 30, 0, 0, 0, 'UTC'),
        };

        return $epoch?->addDays($days)->addSeconds($seconds)->shiftTimezone($timezone);
    }
}
