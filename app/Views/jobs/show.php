<?php

declare(strict_types=1);

$title            = 'Job #' . $job['id'] . ' – Pelican Deployment Manager';
$activeStatuses   = ['pending', 'scheduled', 'queued', 'running', 'retrying'];
$active           = in_array($job['status'], $activeStatuses, true);
$lastSequence     = $logs === [] ? 0 : (int) $logs[array_key_last($logs)]['sequence'];
$progress         = max(0, min(100, (float) $job['progress_percent']));
$initialLogCount  = count($logs);
?>
<?= $this->extend('layouts/app') ?>
<?= $this->section('content') ?>
<section
    class="job-live-page"
    data-job-console
    data-stream-url="<?= esc(site_url('jobs/' . $job['id'] . '/events'), 'attr') ?>"
    data-last-sequence="<?= esc((string) $lastSequence, 'attr') ?>"
    data-terminal="<?= $active ? '0' : '1' ?>"
>
    <section class="page-heading">
        <div>
            <span class="eyebrow"><?= esc($job['type']) ?> / Server #<?= esc((string) $job['server_id']) ?></span>
            <h1>Job #<?= esc((string) $job['id']) ?></h1>
            <p>Status: <strong data-job-status><?= esc($job['status']) ?></strong></p>
        </div>
        <a class="button button-ghost" href="<?= esc(site_url('jobs'), 'attr') ?>">All jobs</a>
    </section>

    <section class="panel job-progress">
        <div class="panel-heading">
            <h2>Actual progress</h2>
            <strong data-progress-label><?= esc(number_format($progress, 2)) ?>%</strong>
        </div>
        <progress class="progress-track" data-progress max="100" value="<?= esc((string) $progress, 'attr') ?>">
            <?= esc(number_format($progress, 2)) ?>%
        </progress>
        <p>
            Attempt <span data-job-field="attempts"><?= esc((string) $job['attempts']) ?></span>
            of <span data-job-field="max_attempts"><?= esc((string) $job['max_attempts']) ?></span>
            <span data-available-at<?= $job['available_at'] ? '' : ' hidden' ?>>
                · available <span data-job-field="available_at"><?= esc($job['available_at'] ?? '') ?></span>
            </span>
        </p>
        <div class="alert alert-error" data-job-error<?= $job['last_error'] ? '' : ' hidden' ?>>
            <?= esc($job['last_error'] ?? '') ?>
        </div>
        <?php if ($active): ?>
            <form action="<?= esc(site_url('jobs/' . $job['id'] . '/cancel'), 'attr') ?>" method="post" data-cancel-form>
                <?= csrf_field() ?>
                <button class="button button-danger" type="submit">Cancel job</button>
            </form>
        <?php endif ?>
    </section>

    <section class="content-grid">
        <article class="panel">
            <div class="panel-heading"><h2>Steps</h2></div>
            <div class="check-list" data-job-steps>
                <?php if ($steps === []): ?>
                    <p class="muted" data-empty-steps>Steps are created when a worker claims the job.</p>
                <?php endif ?>
                <?php foreach ($steps as $step): ?>
                    <div data-step-key="<?= esc($step['step_key'], 'attr') ?>">
                        <span class="check" data-step-symbol><?= $step['status'] === 'completed' ? '✓' : '·' ?></span>
                        <span>
                            <strong><span data-step-name><?= esc($step['name']) ?></span> · <span data-step-status><?= esc($step['status']) ?></span></strong>
                            <small><span data-step-message><?= esc($step['message'] ?? 'Waiting') ?></span> · weight <span data-step-weight><?= esc((string) $step['progress_weight']) ?></span></small>
                        </span>
                    </div>
                <?php endforeach ?>
            </div>
        </article>

        <article class="panel">
            <div class="panel-heading"><h2>Worker</h2></div>
            <dl class="detail-list">
                <div><dt>Claimed by</dt><dd data-job-field="claimed_by"><?= esc($job['claimed_by'] ?? 'Not claimed') ?></dd></div>
                <div><dt>Heartbeat</dt><dd data-job-field="heartbeat_at"><?= esc($job['heartbeat_at'] ?? '—') ?></dd></div>
                <div><dt>Started</dt><dd data-job-field="started_at"><?= esc($job['started_at'] ?? '—') ?></dd></div>
                <div><dt>Finished</dt><dd data-job-field="finished_at"><?= esc($job['finished_at'] ?? '—') ?></dd></div>
            </dl>
        </article>
    </section>

    <section class="panel preflight-panel live-console-panel">
        <div class="console-heading">
            <div>
                <div class="panel-heading console-title">
                    <h2>Live console</h2>
                    <span class="badge badge-neutral" data-connection-status aria-live="polite"><?= $active ? 'Connecting' : 'Finished' ?></span>
                </div>
                <p>Logs are persistent and redacted for secrets before they are sent here.</p>
            </div>
            <span class="badge"><span data-log-count><?= esc((string) $initialLogCount) ?></span>&nbsp;lines</span>
        </div>

        <div class="console-toolbar" aria-label="Console tools">
            <label>
                Level
                <select data-level-filter>
                    <option value="all">All</option>
                    <option value="debug">Debug</option>
                    <option value="info">Info</option>
                    <option value="warning">Warning</option>
                    <option value="error">Error</option>
                </select>
            </label>
            <button class="button button-ghost button-small" type="button" data-toggle-scroll aria-pressed="false">Pause autoscroll</button>
            <button class="button button-ghost button-small" type="button" data-copy-console>Copy visible output</button>
            <button class="button button-ghost button-small" type="button" data-clear-console>Clear local view</button>
        </div>

        <div class="job-log" data-console-output role="log" aria-live="polite" aria-relevant="additions">
            <?php if ($logs === []): ?>
                <p class="muted" data-empty-console>No output yet. Start the worker with <code>php spark jobs:work</code>.</p>
            <?php endif ?>
            <?php foreach ($logs as $log): ?>
                <div data-log-entry data-sequence="<?= esc((string) $log['sequence'], 'attr') ?>" data-level="<?= esc($log['level'], 'attr') ?>">
                    <time datetime="<?= esc($log['created_at'], 'attr') ?>Z"><?= esc($log['created_at']) ?></time>
                    <strong>[<?= esc(strtoupper($log['level'])) ?>]</strong>
                    <?php if ($log['step_key']): ?><span>[<?= esc($log['step_key']) ?>]</span><?php endif ?>
                    <span><?= esc($log['message']) ?></span>
                </div>
            <?php endforeach ?>
        </div>
        <p class="console-note" data-console-note>Autoscroll is active.</p>
    </section>
</section>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="<?= esc(base_url('assets/job-console.js'), 'attr') ?>" defer></script>
<?= $this->endSection() ?>
