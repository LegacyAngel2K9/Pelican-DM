<?php

declare(strict_types=1);

$title = 'Jobs – Pelican Deployment Manager';
$administrator = in_array('administrator', $user['roles'] ?? [], true);
?>
<?= $this->extend('layouts/app') ?>
<?= $this->section('content') ?>
<section class="page-heading">
    <div>
        <span class="eyebrow">Queue / Live console</span>
        <h1>Jobs</h1>
        <p><?= $administrator ? 'All database-queued operations in the system.' : 'Database-queued operations for your servers.' ?></p>
    </div>
</section>

<?php if ($jobs === []): ?>
    <div class="empty-state">No jobs have been created.</div>
<?php else: ?>
    <div class="panel table-panel">
        <div class="table-scroll">
            <table>
                <thead><tr><th>ID</th><?php if ($administrator): ?><th>Account</th><?php endif ?><th>Type</th><th>Server</th><th>Status</th><th>Progress</th><th>Attempts</th><th>Created</th></tr></thead>
                <tbody>
                <?php foreach ($jobs as $job): ?>
                    <tr>
                        <td><a href="<?= esc(site_url('jobs/' . $job['id']), 'attr') ?>">#<?= esc((string) $job['id']) ?></a></td>
                        <?php if ($administrator): ?><td>#<?= esc((string) $job['user_id']) ?></td><?php endif ?>
                        <td><?= esc($job['type']) ?></td>
                        <td>#<?= esc((string) $job['server_id']) ?></td>
                        <td><span class="badge <?= $job['status'] === 'completed' ? 'badge-success' : 'badge-neutral' ?>"><?= esc($job['status']) ?></span></td>
                        <td><?= esc(number_format((float) $job['progress_percent'], 2)) ?>%</td>
                        <td><?= esc((string) $job['attempts']) ?>/<?= esc((string) $job['max_attempts']) ?></td>
                        <td><?= esc($job['created_at']) ?></td>
                    </tr>
                <?php endforeach ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif ?>
<?= $this->endSection() ?>
