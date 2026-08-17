<?php

declare(strict_types=1);

namespace App\Jobs;

final class WorkerIdentity
{
    public static function default(): string
    {
        return 'Pelican:' . max(1, (int) getmypid());
    }

    public static function display(mixed $stored): ?string
    {
        if (! is_string($stored) || trim($stored) === '') {
            return null;
        }

        $stored = trim($stored);
        if (preg_match('/\A[A-Za-z0-9_.@-]+:(\d+)\z/', $stored, $matches) === 1) {
            return 'Pelican:' . $matches[1];
        }

        return $stored;
    }
}
