<?php

declare(strict_types=1);

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Services;

final class CheckPelicanReleases extends BaseCommand
{
    protected $group = 'Deployment Manager';
    protected $name = 'pelican:check-releases';
    protected $description = 'Checks the official Pelican Panel and Wings GitHub releases.';
    protected $usage = 'pelican:check-releases';

    public function run(array $params): void
    {
        $run = Services::releaseCheckCoordinator()->run('cli');
        if (($run['busy'] ?? false) === true) {
            CLI::error('A release check is already running. Try again in a moment.');

            return;
        }

        $results = $run['results'] ?? [];

        foreach ($results as $result) {
            $line = sprintf(
                '%s: %s%s – %s',
                ucfirst($result['component']),
                $result['status'],
                $result['latest_tag'] === null ? '' : ' (' . $result['latest_tag'] . ')',
                $result['message'],
            );

            if (in_array($result['status'], ['failed', 'rate_limited'], true)) {
                CLI::error($line);
            } else {
                CLI::write($line, $result['status'] === 'updated' ? 'green' : 'yellow');
            }
        }

        $scheduled = $run['automatic'] ?? [
            'checked' => 0, 'scheduled' => 0, 'replaced' => 0,
            'deduplicated' => 0, 'failed' => 0, 'errors' => [],
        ];
        CLI::write(sprintf(
            'Automatic policies: %d checked, %d scheduled, %d replaced, %d deduplicated, %d failed.',
            $scheduled['checked'], $scheduled['scheduled'], $scheduled['replaced'],
            $scheduled['deduplicated'], $scheduled['failed'],
        ), $scheduled['failed'] === 0 ? 'green' : 'yellow');
        foreach ($scheduled['errors'] as $error) {
            CLI::error($error);
        }
    }
}
