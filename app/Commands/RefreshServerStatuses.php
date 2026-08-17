<?php

declare(strict_types=1);

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Services;
use Throwable;

final class RefreshServerStatuses extends BaseCommand
{
    protected $group = 'Deployment Manager';
    protected $name = 'servers:refresh-status';
    protected $description = 'Queues periodic read-only status refreshes for enabled servers.';
    protected $usage = 'servers:refresh-status [server-id]';
    protected $arguments = [
        'server-id' => 'Optional numeric server ID. Without it, all enabled servers are considered.',
    ];

    /** @param list<string> $params */
    public function run(array $params): void
    {
        $serverId = null;
        if (isset($params[0])) {
            $validated = filter_var($params[0], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($validated === false) {
                CLI::error('Server ID must be a positive integer.');

                return;
            }
            $serverId = (int) $validated;
        }

        $builder = db_connect()->table('servers')->select('id, user_id, name')->where('is_enabled', 1);
        if ($serverId !== null) {
            $builder->where('id', $serverId);
        }
        $servers = $builder->orderBy('id', 'ASC')->get()->getResultArray();
        if ($servers === []) {
            CLI::write('No enabled servers matched.');

            return;
        }

        $queued = 0;
        $failed = 0;
        foreach ($servers as $server) {
            try {
                $jobId = Services::jobQueueService()->enqueueStatusRefresh((int) $server['user_id'], (int) $server['id']);
                CLI::write(sprintf('[%d] %s -> job %d', (int) $server['id'], (string) $server['name'], $jobId), 'green');
                ++$queued;
            } catch (Throwable $exception) {
                CLI::error(sprintf('[%d] %s -> %s', (int) $server['id'], (string) $server['name'], $exception->getMessage()));
                ++$failed;
            }
        }

        CLI::newLine();
        CLI::write(sprintf('Status refresh: %d queued/deduplicated, %d failed.', $queued, $failed), $failed === 0 ? 'green' : 'yellow');
    }
}
