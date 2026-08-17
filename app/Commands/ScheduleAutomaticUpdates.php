<?php

declare(strict_types=1);

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Services;
use Throwable;

final class ScheduleAutomaticUpdates extends BaseCommand
{
    protected $group = 'Deployment Manager';
    protected $name = 'pelican:schedule-updates';
    protected $description = 'Refreshes Pelican releases and schedules enabled component updates at their local maintenance time.';
    protected $usage = 'pelican:schedule-updates [--refresh-releases]';
    protected $options = [
        '--refresh-releases' => 'Call GitHub before evaluating policies; otherwise use the persisted release cache.',
    ];

    /** @param list<string> $params */
    public function run(array $params): void
    {
        try {
            $result = Services::automaticUpdateService()->scheduleAll(
                refreshReleases: CLI::getOption('refresh-releases') !== null,
            );
        } catch (Throwable $exception) {
            CLI::error('Automatic update scheduling failed: ' . $exception->getMessage());

            return;
        }

        CLI::write(sprintf(
            'Checked %d policies: %d scheduled, %d targets replaced, %d deduplicated, %d cancelled, %d skipped, %d failed.',
            $result['checked'], $result['scheduled'], $result['replaced'], $result['deduplicated'],
            $result['cancelled'], $result['skipped'], $result['failed'],
        ), $result['failed'] === 0 ? 'green' : 'yellow');

        foreach ($result['errors'] as $error) {
            CLI::error($error);
        }
    }
}
