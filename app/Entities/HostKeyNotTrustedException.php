<?php

declare(strict_types=1);

namespace App\Entities;

final class HostKeyNotTrustedException extends SshConnectionException
{
    public function __construct()
    {
        parent::__construct('The SSH host fingerprint must be confirmed before authentication or preflight.');
    }
}
