<?php

declare(strict_types=1);

namespace App\Entities;

final class PelicanPanelConnectionException extends CredentialException
{
    public function __construct(string $message, public readonly string $connectionStatus = 'failed')
    {
        parent::__construct($message);
    }
}
