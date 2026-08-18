<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Entities\JobException;
use App\Entities\SshCommandResult;
use App\Provisioning\Panel\PanelRemoteCommandRunner;
use App\Provisioning\SSH\SshSessionInterface;
use App\Security\SecretRedactionService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PanelRemoteCommandRunner::class)]
final class PanelRemoteCommandRunnerTest extends TestCase
{
    public function testFailedPrivilegedCommandUsesAnEnglishErrorMessage(): void
    {
        $session = $this->createMock(SshSessionInterface::class);
        $session
            ->expects(self::exactly(2))
            ->method('execute')
            ->willReturnOnConsecutiveCalls(
                new SshCommandResult("0\n", 0),
                new SshCommandResult('database command failed', 1),
            );

        $runner = new PanelRemoteCommandRunner($session, new SecretRedactionService(), null);

        $this->expectException(JobException::class);
        $this->expectExceptionMessage('Remote command failed (exit 1): database command failed');

        $runner->privileged('false');
    }
}
