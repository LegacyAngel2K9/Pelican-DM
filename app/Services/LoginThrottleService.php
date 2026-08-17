<?php

declare(strict_types=1);

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use DateTimeZone;

final readonly class LoginThrottleService
{
    private const WINDOW_SECONDS = 900;
    private const MAX_IDENTIFIER_FAILURES = 5;
    private const MAX_IP_FAILURES = 20;

    public function __construct(private BaseConnection $database)
    {
    }

    public function isBlocked(string $email, string $ipAddress): bool
    {
        $cutoff = $this->cutoff();

        $identifierFailures = $this->database
            ->table('login_attempts')
            ->where('identifier_hash', $this->identifierHash($email))
            ->where('was_successful', 0)
            ->where('attempted_at >=', $cutoff)
            ->countAllResults();

        if ($identifierFailures >= self::MAX_IDENTIFIER_FAILURES) {
            return true;
        }

        $ipFailures = $this->database
            ->table('login_attempts')
            ->where('ip_address', $ipAddress)
            ->where('was_successful', 0)
            ->where('attempted_at >=', $cutoff)
            ->countAllResults();

        return $ipFailures >= self::MAX_IP_FAILURES;
    }

    public function record(string $email, string $ipAddress, bool $successful): void
    {
        $this->database->table('login_attempts')->insert([
            'identifier_hash' => $this->identifierHash($email),
            'ip_address'      => $ipAddress,
            'was_successful'  => $successful ? 1 : 0,
            'attempted_at'    => $this->now(),
        ]);
    }

    private function identifierHash(string $email): string
    {
        return hash('sha256', mb_strtolower(trim($email), 'UTF-8'));
    }

    private function cutoff(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('-' . self::WINDOW_SECONDS . ' seconds')
            ->format('Y-m-d H:i:s');
    }

    private function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }
}
