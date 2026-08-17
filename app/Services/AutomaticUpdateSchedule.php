<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class AutomaticUpdateSchedule
{
    /** @return array{utc:string,local_date:string,local_display:string,dst_adjusted:bool} */
    public function next(
        DateTimeImmutable $nowUtc,
        string $time,
        string $timezone,
        ?string $lastScheduledLocalDate = null,
    ): array {
        $time = $this->time($time);
        if (! in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            throw new InvalidArgumentException('Invalid IANA time zone for automatic updates.');
        }
        if ($lastScheduledLocalDate !== null
            && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $lastScheduledLocalDate) !== 1) {
            throw new InvalidArgumentException('Invalid local scheduler date.');
        }

        $zone = new DateTimeZone($timezone);
        $utc = new DateTimeZone('UTC');
        $nowUtc = $nowUtc->setTimezone($utc);
        $localNow = $nowUtc->setTimezone($zone);
        [$hour, $minute] = array_map('intval', explode(':', $time));

        for ($offset = 0; $offset <= 370; ++$offset) {
            $day = $localNow->modify('+' . $offset . ' days');
            $localDate = $day->format('Y-m-d');
            if ($localDate === $lastScheduledLocalDate) {
                continue;
            }
            $candidate = (new DateTimeImmutable($localDate . ' 00:00:00', $zone))->setTime($hour, $minute);
            if ($candidate->setTimezone($utc) <= $nowUtc) {
                continue;
            }

            return [
                'utc' => $candidate->setTimezone($utc)->format('Y-m-d H:i:s'),
                'local_date' => $localDate,
                'local_display' => $candidate->format('Y-m-d H:i:s T'),
                'dst_adjusted' => $candidate->format('H:i') !== $time,
            ];
        }

        throw new InvalidArgumentException('The next automatic update time could not be calculated.');
    }

    public function time(string $time): string
    {
        $time = trim($time);
        if (preg_match('/\A([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?\z/', $time, $matches) !== 1) {
            throw new InvalidArgumentException('Automatic update time must use HH:MM.');
        }

        return $matches[1] . ':' . $matches[2];
    }
}
