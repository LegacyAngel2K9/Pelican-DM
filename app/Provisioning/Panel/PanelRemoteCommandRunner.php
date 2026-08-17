<?php

declare(strict_types=1);

namespace App\Provisioning\Panel;

use App\Entities\JobException;
use App\Provisioning\SSH\SshSessionInterface;
use App\Security\SecretRedactionService;

final class PanelRemoteCommandRunner
{
    private ?bool $root = null;

    /** @param list<string> $dynamicSecrets */
    public function __construct(
        private readonly SshSessionInterface $session,
        private readonly SecretRedactionService $redactor,
        private readonly ?string $sudoPassword,
        private readonly array $dynamicSecrets = [],
    ) {
    }

    public function privileged(string $script, int $timeoutSeconds = 1_800): string
    {
        $result = $this->session->execute($this->privilegedCommand($script), $timeoutSeconds);
        $output = $this->sanitize($result->output);

        if ($result->exitStatus !== 0) {
            throw new JobException('Remote command failed (exit '
                . ($result->exitStatus ?? 'unknown') . '): ' . mb_substr(trim($output), -2_000, null, 'UTF-8'));
        }

        return trim($output);
    }

    public function unprivileged(string $command, int $timeoutSeconds = 60): string
    {
        $result = $this->session->execute($command, $timeoutSeconds);
        $output = $this->sanitize($result->output);

        if ($result->exitStatus !== 0) {
            throw new JobException('Remote check failed (exit '
                . ($result->exitStatus ?? 'unknown') . '): ' . mb_substr(trim($output), -2_000, null, 'UTF-8'));
        }

        return trim($output);
    }

    public function privilegedSecret(string $script, int $timeoutSeconds = 60): string
    {
        $result = $this->session->execute($this->privilegedCommand($script), $timeoutSeconds);

        if ($result->exitStatus !== 0) {
            throw new JobException('Remote command for secure backup failed (exit '
                . ($result->exitStatus ?? 'unknown') . ').');
        }

        $secret = trim($result->output);

        if ($secret === '' || strlen($secret) > 4_096 || preg_match('/[\r\n]/', $secret) === 1) {
            throw new JobException('The remote command returned an invalid security value.');
        }

        return $secret;
    }

    public static function shellQuote(string $value): string
    {
        return "'" . str_replace("'", "'\"'\"'", $value) . "'";
    }

    private function isRoot(): bool
    {
        if ($this->root !== null) {
            return $this->root;
        }

        $result = $this->session->execute('id -u', 30);

        if ($result->exitStatus !== 0 || ! ctype_digit(trim($result->output))) {
            throw new JobException('Could not determine the SSH user UID.');
        }

        return $this->root = trim($result->output) === '0';
    }

    private function privilegedCommand(string $script): string
    {
        $payload = base64_encode("set -Eeuo pipefail\n" . $script . "\n");
        $inner = "printf '%s' " . self::shellQuote($payload) . ' | base64 -d | bash -se';

        if ($this->isRoot()) {
            return $inner;
        }

        if ($this->sudoPassword === null) {
            return 'sudo -n bash -c ' . self::shellQuote($inner);
        }

        return "printf '%s\\n' " . self::shellQuote($this->sudoPassword)
            . " | sudo -S -p '' bash -c " . self::shellQuote($inner);
    }

    private function sanitize(string $value): string
    {
        $value = $this->redactor->redact($value);

        foreach (array_filter([$this->sudoPassword, ...$this->dynamicSecrets], 'is_string') as $secret) {
            if ($secret !== '') {
                $value = str_replace($secret, '********', $value);
            }
        }

        return $value;
    }
}
