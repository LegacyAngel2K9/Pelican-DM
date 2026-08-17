<?php

declare(strict_types=1);

namespace Config;

use RuntimeException;

final class ExternalConfiguration
{
    /** @var array<string, mixed>|null */
    private static ?array $configuration = null;

    /**
     * @return array<string, mixed>
     */
    public static function all(): array
    {
        if (self::$configuration !== null) {
            return self::$configuration;
        }

        $path = (string) PDM_EXTERNAL_CONFIG;

        if (! is_file($path)) {
            return self::$configuration = [];
        }

        $configuration = require $path;

        if (! is_array($configuration)) {
            throw new RuntimeException('External application configuration must return an array.');
        }

        return self::$configuration = $configuration;
    }

    /**
     * @return array<string, mixed>
     */
    public static function section(string $name): array
    {
        $section = self::all()[$name] ?? [];

        if (! is_array($section)) {
            throw new RuntimeException(sprintf('External configuration section "%s" must be an array.', $name));
        }

        return $section;
    }

    public static function path(): string
    {
        return (string) PDM_EXTERNAL_CONFIG;
    }

    public static function reset(): void
    {
        self::$configuration = null;
    }
}
