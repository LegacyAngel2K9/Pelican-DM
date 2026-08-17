<?php

declare(strict_types=1);

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Services;
use DomainException;
use Throwable;

final class CreateAdministrator extends BaseCommand
{
    protected $group = 'Authentication';
    protected $name = 'auth:create-admin';
    protected $description = 'Creates an administrator using a password read from a protected file.';
    protected $usage = 'auth:create-admin <email> <display-name> --password-file <path>';
    protected $arguments = [
        'email'        => 'Administrator email address.',
        'display-name' => 'Display name (quote it if it contains spaces).',
    ];
    protected $options = [
        '--password-file' => 'Path to a file containing only the password. The password is never accepted as a command argument.',
    ];

    /**
     * @param list<string> $params
     */
    public function run(array $params): void
    {
        $email        = $params[0] ?? '';
        $displayName  = $params[1] ?? '';
        $passwordFile = CLI::getOption('password-file');

        if ($email === '' || $displayName === '' || ! is_string($passwordFile) || $passwordFile === '') {
            CLI::error('Usage: php spark auth:create-admin <email> <display-name> --password-file <path>');

            return;
        }

        $resolvedPasswordFile = realpath($passwordFile);

        if ($resolvedPasswordFile === false || ! is_file($resolvedPasswordFile) || ! is_readable($resolvedPasswordFile)) {
            CLI::error('The password file does not exist or is not readable.');

            return;
        }

        if (DIRECTORY_SEPARATOR === '/') {
            $permissions = fileperms($resolvedPasswordFile);

            if ($permissions !== false && ($permissions & 0o077) !== 0) {
                CLI::error('The password file must not be readable or writable by group/others (use chmod 600).');

                return;
            }
        }

        $password = rtrim((string) file_get_contents($resolvedPasswordFile), "\r\n");

        try {
            $userId = Services::authService()->register(
                $email,
                $displayName,
                $password,
                'administrator',
            );

            CLI::write(sprintf('Administrator created (user id %d).', $userId), 'green');
            CLI::write('Delete the password file securely now.', 'yellow');
        } catch (DomainException $exception) {
            CLI::error($exception->getMessage());
        } catch (Throwable) {
            CLI::error('Administrator creation failed. Check database configuration and logs.');
        }
    }
}
