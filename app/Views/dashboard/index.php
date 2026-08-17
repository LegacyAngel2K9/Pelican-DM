<?php

declare(strict_types=1);

$title = 'Dashboard – Pelican Deployment Manager';
$metrics = $overview['metrics'];
$jobBadge = static fn (string $status): string => match ($status) {
    'completed' => 'badge-success',
    'failed', 'cancelled' => 'badge-error',
    'retrying', 'scheduled' => 'badge-warning',
    default => 'badge-neutral',
};
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>
<section class="page-heading dashboard-heading">
    <div>
        <span class="eyebrow">Operations overview</span>
        <h1>Welcome, <?= esc($user['display_name']) ?>.</h1>
        <p>Live operational status for your servers, based on the latest verified read-only observation.</p>
    </div>
    <div class="record-actions">
        <a class="button button-ghost" href="<?= esc(site_url('jobs'), 'attr') ?>">Open jobs</a>
        <a class="button button-primary" href="<?= esc(site_url('servers/new'), 'attr') ?>">Register server</a>
    </div>
</section>

<section class="metric-grid dashboard-metrics" aria-label="System overview">
    <article class="metric-card"><span>Total servers</span><strong><?= esc((string) $metrics['total_servers']) ?></strong><small>Your account only</small></article>
    <article class="metric-card metric-card-success"><span>Online</span><strong><?= esc((string) $metrics['online']) ?></strong><small>Verified healthy SSH</small></article>
    <article class="metric-card metric-card-danger"><span>Offline</span><strong><?= esc((string) $metrics['offline']) ?></strong><small><?= esc((string) $metrics['unknown']) ?> not checked</small></article>
    <article class="metric-card metric-card-accent"><span>Update available</span><strong><?= esc((string) $metrics['update_available']) ?></strong><small>Servers with a relevant component</small></article>
    <article class="metric-card"><span>Running jobs</span><strong><?= esc((string) $metrics['running_jobs']) ?></strong><small>Queued, scheduled, or active</small></article>
    <article class="metric-card"><span>Failed jobs</span><strong><?= esc((string) $metrics['failed_jobs']) ?></strong><small>Persistent logs for review</small></article>
</section>

<section class="dashboard-activity-grid dashboard-release-grid" aria-label="Latest Pelican versions">
    <article class="metric-card dashboard-release-card">
        <span class="eyebrow">Pelican Panel</span>
        <strong><?= esc($latestVersions['panel']['tag'] ?? 'Not checked') ?></strong>
    </article>
    <article class="metric-card dashboard-release-card">
        <span class="eyebrow">Pelican Wings</span>
        <strong><?= esc($latestVersions['wings']['tag'] ?? 'Not checked') ?></strong>
    </article>
</section>

<section class="section-heading dashboard-section-heading">
    <div><h2>Servers</h2><p>Health, versions, resources, and SSL at a glance.</p></div>
    <a href="<?= esc(site_url('servers'), 'attr') ?>">View all servers</a>
</section>

<?php if ($overview['servers'] === []): ?>
    <div class="empty-state">No servers are registered. Start with the guided registration workflow.</div>
<?php else: ?>
    <section class="operations-server-grid" aria-label="Server status">
        <?php foreach ($overview['servers'] as $server): ?>
            <?= view('components/server_card', ['server' => $server]) ?>
        <?php endforeach ?>
    </section>
<?php endif ?>

<section class="dashboard-activity-grid">
    <article class="panel activity-panel">
        <div class="panel-heading"><h2>Latest jobs</h2><a href="<?= esc(site_url('jobs'), 'attr') ?>">All</a></div>
        <?php if ($overview['recent_jobs'] === []): ?>
            <p class="muted">No jobs have been created.</p>
        <?php else: ?>
            <ol class="activity-list">
                <?php foreach ($overview['recent_jobs'] as $job): ?>
                    <li>
                        <div><a href="<?= esc(site_url('jobs/' . $job['id']), 'attr') ?>"><strong>Job #<?= esc((string) $job['id']) ?> · <?= esc($job['type']) ?></strong></a><small><?= esc($job['server_name']) ?> · <?= esc($job['created_at']) ?></small></div>
                        <span class="badge <?= esc($jobBadge($job['status']), 'attr') ?>"><?= esc($job['status']) ?></span>
                    </li>
                <?php endforeach ?>
            </ol>
        <?php endif ?>
    </article>

    <article class="panel activity-panel">
        <div class="panel-heading"><h2>Update history</h2><span class="badge badge-neutral">Panel + Wings</span></div>
        <?php if ($overview['recent_updates'] === []): ?>
            <p class="muted">No updates have been run yet.</p>
        <?php else: ?>
            <ol class="activity-list">
                <?php foreach ($overview['recent_updates'] as $update): ?>
                    <li>
                        <div>
                            <?php if ($update['job_id'] !== null): ?><a href="<?= esc(site_url('jobs/' . $update['job_id']), 'attr') ?>"><?php endif ?>
                            <strong><?= esc(ucfirst($update['component'])) ?> · <?= esc($update['target_version']) ?></strong>
                            <?php if ($update['job_id'] !== null): ?></a><?php endif ?>
                            <small><?= esc($update['server_name']) ?> · <?= esc($update['trigger_type']) ?></small>
                        </div>
                        <span class="badge <?= esc($jobBadge($update['status']), 'attr') ?>"><?= esc($update['status']) ?></span>
                    </li>
                <?php endforeach ?>
            </ol>
        <?php endif ?>
    </article>
</section>
<?= $this->endSection() ?>
