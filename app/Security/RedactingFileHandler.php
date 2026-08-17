<?php

declare(strict_types=1);

namespace App\Security;

use CodeIgniter\Log\Handlers\FileHandler;

final class RedactingFileHandler extends FileHandler
{
    private readonly SecretRedactionService $redactor;

    /**
     * @param array{handles?: list<string>, path?: string, fileExtension?: string, filePermissions?: int} $config
     */
    public function __construct(array $config = [])
    {
        parent::__construct($config);

        $this->redactor = new SecretRedactionService();
    }

    /**
     * @param string $level
     * @param string $message
     */
    public function handle($level, $message): bool
    {
        return parent::handle($level, $this->redactor->redact($message));
    }
}
