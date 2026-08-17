<?php

declare(strict_types=1);

namespace App\Entities;

final class HostKeyMismatchException extends SshConnectionException
{
    public function __construct()
    {
        parent::__construct('SECURITY WARNING: The SSH host key has changed. The connection was stopped before authentication.');
    }
}
