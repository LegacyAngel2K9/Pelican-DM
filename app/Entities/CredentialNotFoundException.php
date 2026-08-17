<?php

declare(strict_types=1);

namespace App\Entities;

final class CredentialNotFoundException extends CredentialException
{
    public function __construct()
    {
        parent::__construct('The credential was not found.');
    }
}
