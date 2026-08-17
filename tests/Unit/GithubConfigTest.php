<?php

declare(strict_types=1);

namespace Tests\Unit;

use Config\Github;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(Github::class)]
final class GithubConfigTest extends TestCase
{
    public function testPublicRepositoryDoesNotRequireAToken(): void
    {
        $config = new Github([]);

        self::assertNull($config->tokenForRepository(false));
    }

    public function testPrivateRepositoryRequiresAToken(): void
    {
        $config = new Github([]);

        $this->expectException(RuntimeException::class);
        $config->tokenForRepository(true);
    }

    public function testConfiguredTokenCanBeUsedWithoutExposingItElsewhere(): void
    {
        $config = new Github(['apiToken' => 'test-token-value']);

        self::assertSame('test-token-value', $config->tokenForRepository(true));
    }

    public function testRejectsTokensContainingNewlines(): void
    {
        $this->expectException(RuntimeException::class);

        new Github(['apiToken' => "invalid\ntoken"]);
    }
}
