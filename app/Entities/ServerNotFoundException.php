<?php

declare(strict_types=1);

namespace App\Entities;

final class ServerNotFoundException extends ServerException
{
    public function __construct()
    {
        parent::__construct('The server does not exist or does not belong to your account.');
    }
}
