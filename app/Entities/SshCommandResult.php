<?php

declare(strict_types=1);

namespace App\Entities;

final readonly class SshCommandResult
{
    public function __construct(public string $output, public ?int $exitStatus)
    {
    }
}
