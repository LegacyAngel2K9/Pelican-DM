<?php

declare(strict_types=1);

namespace App\Services;

use App\Security\SecretRedactionService;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use RuntimeException;

final readonly class AuditService
{
    public function __construct(
        private BaseConnection $database,
        private SecretRedactionService $redactor,
    ) {
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function record(
        ?int $actorUserId,
        string $action,
        ?string $entityType = null,
        int|string|null $entityId = null,
        ?string $ipAddress = null,
        array $metadata = [],
    ): void {
        $inserted = $this->database->table('audit_logs')->insert([
            'actor_user_id' => $actorUserId,
            'action'        => $action,
            'entity_type'   => $entityType,
            'entity_id'     => $entityId === null ? null : (string) $entityId,
            'ip_address'    => $ipAddress,
            'metadata'      => $this->encodeMetadata($metadata),
            'created_at'    => $this->now(),
        ]);

        if (! $inserted) {
            throw new RuntimeException('Audit log persistence failed.');
        }
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function securityEvent(
        string $eventType,
        string $severity,
        ?int $userId,
        ?string $ipAddress,
        array $metadata = [],
    ): void {
        $inserted = $this->database->table('security_events')->insert([
            'user_id'    => $userId,
            'event_type' => $eventType,
            'severity'   => $severity,
            'ip_address' => $ipAddress,
            'metadata'   => $this->encodeMetadata($metadata),
            'created_at' => $this->now(),
        ]);

        if (! $inserted) {
            throw new RuntimeException('Security event persistence failed.');
        }
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function encodeMetadata(array $metadata): string
    {
        try {
            return json_encode(
                $this->redactor->redactMetadata($metadata),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        } catch (JsonException) {
            return '{}';
        }
    }

    private function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }
}
