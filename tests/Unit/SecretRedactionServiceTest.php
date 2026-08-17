<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Security\SecretRedactionService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SecretRedactionService::class)]
final class SecretRedactionServiceTest extends TestCase
{
    private SecretRedactionService $redactor;

    protected function setUp(): void
    {
        $this->redactor = new SecretRedactionService();
    }

    public function testRedactsAuthorizationTokensAndPasswords(): void
    {
        $input = "Authorization: Bearer example-token\npassword=correct-horse-battery-staple";

        $result = $this->redactor->redact($input);

        self::assertStringNotContainsString('example-token', $result);
        self::assertStringNotContainsString('correct-horse-battery-staple', $result);
        self::assertSame(2, substr_count($result, '********'));
    }

    public function testRedactsCredentialsEmbeddedInUrls(): void
    {
        $result = $this->redactor->redact('mysql://deployment:super-secret@database.example.test/app');

        self::assertSame('mysql://deployment:********@database.example.test/app', $result);
    }

    public function testRedactsNestedSensitiveMetadata(): void
    {
        $result = $this->redactor->redactMetadata([
            'operation' => 'connect',
            'nested'    => [
                'api-token' => 'sensitive-value',
                'message'   => 'Bearer another-sensitive-value',
            ],
        ]);

        self::assertSame('connect', $result['operation']);
        self::assertSame('********', $result['nested']['api-token']);
        self::assertSame('Bearer ********', $result['nested']['message']);
    }

    public function testRedactsPrivateKeyBlocks(): void
    {
        $input = "-----BEGIN PRIVATE KEY-----\nprivate-material\n-----END PRIVATE KEY-----";

        self::assertSame('[REDACTED PRIVATE KEY]', $this->redactor->redact($input));
    }
}
