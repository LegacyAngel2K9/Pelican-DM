<?php

declare(strict_types=1);

namespace App\Commands;

use App\Jobs\WorkerIdentity;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Services;
use Throwable;

final class WorkJobs extends BaseCommand
{
    protected $group = 'Deployment Manager';
    protected $name = 'jobs:work';
    protected $description = 'Processes database-backed provisioning jobs and the daily release check.';
    protected $usage = 'jobs:work [--once] [--sleep 3] [--max-jobs 0] [--worker-id name]';
    protected $options = [
        '--once'     => 'Exit after one claim attempt.',
        '--sleep'    => 'Idle seconds, 1-60.',
        '--max-jobs' => 'Exit after N processed jobs; 0 is unlimited.',
        '--worker-id'=> 'Stable worker identifier.',
    ];

    public function run(array $params): void
    {
        $sleep = max(1, min(60, (int) (CLI::getOption('sleep') ?: 3)));
        $max = max(0, (int) (CLI::getOption('max-jobs') ?: 0));
        $once = CLI::getOption('once') !== null;
        $worker = (string) (CLI::getOption('worker-id') ?: WorkerIdentity::default());

        if (preg_match('/\A[A-Za-z0-9_.:@-]{1,120}\z/', $worker) !== 1) {
            CLI::error('Invalid worker ID.');

            return;
        }

        $count = 0;
        $nextReleasePoll = 0;
        CLI::write('Worker started: ' . $worker, 'green');

        while (true) {
            if (time() >= $nextReleasePoll) {
                $this->runDailyReleaseCheck();
                $nextReleasePoll = time() + 60;
            }

            $worked = Services::jobWorkerService()->runNext($worker);
            if ($worked) {
                ++$count;
                CLI::write('Processed job #' . $count);
            }

            if ($once || ($max > 0 && $count >= $max)) {
                return;
            }
            if (! $worked) {
                sleep($sleep);
            }
        }
    }

    private function runDailyReleaseCheck(): void
    {
        try {
            $result = Services::releaseCheckCoordinator()->runDailyIfDue();
            if (($result['ran'] ?? false) !== true) {
                return;
            }

            if (($result['has_failures'] ?? true) === true) {
                CLI::write('Daily release check completed with warnings.', 'yellow');
            } else {
                CLI::write('Daily release check completed.', 'green');
            }
        } catch (Throwable) {
            CLI::error('Daily release check could not complete. The worker will try again later.');
        }
    }
}
