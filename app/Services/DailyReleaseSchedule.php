<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;

final readonly class DailyReleaseSchedule
{
    public const TIMEZONE = 'Europe/Oslo';

    /**
     * @return array{
     *     timezone:string,
     *     local_date:string,
     *     due_since_local:string,
     *     next_local:string,
     *     start_utc:string,
     *     end_utc:string
     * }
     */
    public function window(?DateTimeImmutable $now = null): array
    {
        $utc = new DateTimeZone('UTC');
        $timezone = new DateTimeZone(self::TIMEZONE);
        $localNow = ($now ?? new DateTimeImmutable('now', $utc))->setTimezone($timezone);
        $startLocal = $localNow->setTime(0, 0, 0);
        $endLocal = $startLocal->modify('+1 day');

        return [
            'timezone'       => self::TIMEZONE,
            'local_date'     => $startLocal->format('Y-m-d'),
            'due_since_local'=> $startLocal->format('d.m.Y H:i'),
            'next_local'     => $endLocal->format('d.m.Y H:i'),
            'start_utc'      => $startLocal->setTimezone($utc)->format('Y-m-d H:i:s'),
            'end_utc'        => $endLocal->setTimezone($utc)->format('Y-m-d H:i:s'),
        ];
    }
}
