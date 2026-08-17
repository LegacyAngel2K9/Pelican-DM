<?php

declare(strict_types=1);

namespace App\Cloudflare\Api;

use RuntimeException;

final class CloudflareApiException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $statusCode = null)
    {
        parent::__construct($message);
    }
}
