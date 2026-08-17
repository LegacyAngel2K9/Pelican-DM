<?php

declare(strict_types=1);

namespace Config;

use CodeIgniter\Config\BaseConfig;
use RuntimeException;

final class Github extends BaseConfig
{
    public const API_VERSION = '2026-03-10';

    /**
     * Optional for public repositories. Keep it in the external application.php,
     * never in this file, the repository, frontend code, logs, or MariaDB.
     */
    public ?string $apiToken = null;

    /** @param array<string,mixed>|null $settings */
    public function __construct(?array $settings = null)
    {
        parent::__construct();

        $settings ??= ExternalConfiguration::section('github');
        $token = $settings['apiToken'] ?? null;

        if ($token === null || $token === '') {
            return;
        }

        if (! is_string($token)) {
            throw new RuntimeException('GitHub API token must be a string.');
        }

        $token = trim($token);
        if ($token === '' || strlen($token) > 4096 || preg_match('/[\r\n]/', $token) === 1) {
            throw new RuntimeException('GitHub API token configuration is invalid.');
        }

        $this->apiToken = $token;
    }

    public function tokenForRepository(bool $private): ?string
    {
        if ($private && $this->apiToken === null) {
            throw new RuntimeException('A GitHub API token is required for private repositories.');
        }

        return $this->apiToken;
    }
}
