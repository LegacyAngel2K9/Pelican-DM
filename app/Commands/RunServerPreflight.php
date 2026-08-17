<?php

declare(strict_types=1);

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Services;
use Throwable;

final class RunServerPreflight extends BaseCommand
{
    protected $group = 'Deployment Manager';
    protected $name = 'servers:preflight';
    protected $description = 'Queues a read-only preflight job.';
    protected $usage = 'servers:preflight <server-id>';
    protected $arguments = ['server-id' => 'Database ID of the server.'];

    /** @param list<string> $params */
    public function run(array $params): void
    {
        $serverId = isset($params[0]) ? (int) $params[0] : 0;
        $row = $serverId > 0
            ? db_connect()->table('servers')->select('user_id')->where('id', $serverId)->get()->getRowArray()
            : null;

        if (! is_array($row)) {
            CLI::error('The server does not exist.');

            return;
        }

        try {
            $jobId = Services::jobQueueService()->enqueuePreflight((int) $row['user_id'], $serverId);
            CLI::write('Queued job ID: ' . $jobId, 'green');
            CLI::write('Run: php spark jobs:work --once');
        } catch (Throwable $exception) {
            CLI::error($exception->getMessage());
        }
    }
}
