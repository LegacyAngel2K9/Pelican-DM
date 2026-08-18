<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\PanelInstallationService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

#[CoversClass(PanelInstallationService::class)]
final class PanelInstallationServiceTest extends TestCase
{
    public function testDatabaseScriptProtectsSqlIdentifiersFromShellCommandSubstitution(): void
    {
        $service = (new ReflectionClass(PanelInstallationService::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(PanelInstallationService::class, 'databaseScript');
        $script = $method->invoke(
            $service,
            'pdm_panel_21367ba9117a6673',
            'pdm_21367ba9117a6673',
            '0123456789abcdef',
        );

        self::assertIsString($script);
        self::assertStringContainsString("mariadb --protocol=socket <<'SQL'", $script);
        self::assertStringContainsString(
            'CREATE DATABASE IF NOT EXISTS `pdm_panel_21367ba9117a6673` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;',
            $script,
        );
        self::assertStringContainsString(
            'GRANT ALL PRIVILEGES ON `pdm_panel_21367ba9117a6673`.*',
            $script,
        );
    }
}
