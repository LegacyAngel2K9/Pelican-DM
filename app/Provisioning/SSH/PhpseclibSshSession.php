<?php

declare(strict_types=1);

namespace App\Provisioning\SSH;

use App\Entities\SshAuthenticationType;
use App\Entities\SshCommandResult;
use App\Entities\SshConnectionException;
use App\Entities\SshCredentialMaterial;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SSH2;
use Throwable;

final class PhpseclibSshSession implements SshSessionInterface
{
    private bool $closed = false;

    public function __construct(private readonly SSH2 $ssh)
    {
    }

    public function publicHostKey(): string
    {
        try {
            $key = $this->ssh->getServerPublicHostKey();
        } catch (Throwable $exception) {
            throw new SshConnectionException('The SSH host key could not be retrieved.', previous: $exception);
        }

        if (! is_string($key) || trim($key) === '') {
            throw new SshConnectionException('The target server did not provide a valid SSH host key.');
        }

        return trim($key);
    }

    public function authenticate(SshCredentialMaterial $credential): void
    {
        try {
            $auth = match ($credential->authenticationType) {
                SshAuthenticationType::Password => (string) $credential->password,
                SshAuthenticationType::PrivateKey => PublicKeyLoader::loadPrivateKey((string) $credential->privateKey),
                SshAuthenticationType::PrivateKeyWithPassphrase => PublicKeyLoader::loadPrivateKey(
                    (string) $credential->privateKey,
                    (string) $credential->privateKeyPassphrase,
                ),
            };

            if (! $this->ssh->login($credential->username, $auth)) {
                throw new SshConnectionException('SSH authentication failed. Check the credential and user access.');
            }
        } catch (SshConnectionException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new SshConnectionException('SSH authentication failed. Check the credential and key format.', previous: $exception);
        }
    }

    public function execute(string $command, ?int $timeoutSeconds = null): SshCommandResult
    {
        try {
            if ($timeoutSeconds !== null) {
                $this->ssh->setTimeout(max(1, $timeoutSeconds));
            }

            $output = $this->ssh->exec($command);
            $status = $this->ssh->getExitStatus();
        } catch (Throwable $exception) {
            throw new SshConnectionException('The SSH command could not complete.', previous: $exception);
        }

        if (! is_string($output)) {
            throw new SshConnectionException('The SSH command did not return valid output.');
        }

        return new SshCommandResult($output, is_int($status) ? $status : null);
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->ssh->disconnect();
    }

    public function __destruct()
    {
        $this->close();
    }
}
