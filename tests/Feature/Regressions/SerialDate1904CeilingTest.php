<?php

declare(strict_types=1);

use RoundlyConsulting\Imports\Xlsx\SerialDate;

/*
 * The 1904 date system starts 1,462 days later, so its last day (9999-12-31) is serial 2,957,003,
 * not the 1900 system's 2,958,465. A larger serial in a 1904 workbook threw from Carbon (a
 * 5-digit year) instead of reading as "not a date".
 */
it('refuses a 1904 serial past 9999-12-31 instead of throwing', function (): void {
    expect(SerialDate::toDate('2957003.5', true, 'UTC')?->format('Y-m-d H:i:s'))->toBe('9999-12-31 12:00:00')
        ->and(SerialDate::toDate('2957004', true, 'UTC'))->toBeNull()
        ->and(SerialDate::toDate('2958465.99999', true, 'UTC'))->toBeNull()
        ->and(SerialDate::toDate('2958465', false, 'UTC')?->format('Y-m-d'))->toBe('9999-12-31');
});
