<?php

declare(strict_types=1);

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Services;
use Throwable;

final class DiscoverServerFingerprint extends BaseCommand
{
    protected $group = 'Deployment Manager';
    protected $name = 'servers:ssh-fingerprint';
    protected $description = 'Discovers or explicitly trusts an SSH host fingerprint.';
    protected $usage = 'servers:ssh-fingerprint <server-id> [--trust SHA256:...]';
    protected $arguments = ['server-id' => 'Database ID of the server.'];
    protected $options = ['--trust' => 'Fingerprint previously verified out of band and shown by discovery.'];

    /** @param list<string> $params */
    public function run(array $params): void
    {
        $serverId = isset($params[0]) ? (int) $params[0] : 0;
        $ownerId  = $serverId > 0 ? $this->ownerId($serverId) : null;

        if ($ownerId === null) {
            CLI::error('The server does not exist.');

            return;
        }

        try {
            $trust = CLI::getOption('trust');
            $key = is_string($trust) && $trust !== ''
                ? Services::sshHostKeyService()->trustForUser($serverId, $ownerId, $trust)
                : Services::sshHostKeyService()->discoverForUser($serverId, $ownerId);

            CLI::write('Algorithm: ' . $key->algorithm);
            CLI::write('Fingerprint: ' . $key->fingerprintSha256, 'yellow');
            CLI::write(is_string($trust) && $trust !== ''
                ? 'Fingerprint trusted.'
                : 'Verify it out of band, then rerun with --trust="SHA256:...".', 'green');
        } catch (Throwable $exception) {
            CLI::error($exception->getMessage());
        }
    }

    private function ownerId(int $serverId): ?int
    {
        $row = db_connect()->table('servers')->select('user_id')->where('id', $serverId)->get()->getRowArray();

        return is_array($row) ? (int) $row['user_id'] : null;
    }
}
