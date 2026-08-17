<?php

declare(strict_types=1);

$title = 'Servers – Pelican Deployment Manager';
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>
<section class="page-heading">
    <div>
        <span class="eyebrow">Infrastructure</span>
        <h1>Servers</h1>
        <p>Compact status for registered Panel, Node, and combined servers.</p>
    </div>
    <a class="button button-primary" href="<?= esc(site_url('servers/new'), 'attr') ?>">Register server</a>
</section>

<section class="summary-strip" aria-label="Server summary">
    <span><strong><?= esc((string) $metrics['total_servers']) ?></strong> total</span>
    <span class="summary-success"><strong><?= esc((string) $metrics['online']) ?></strong> online</span>
    <span class="summary-danger"><strong><?= esc((string) $metrics['offline']) ?></strong> offline</span>
    <span><strong><?= esc((string) $metrics['unknown']) ?></strong> not checked</span>
    <span class="summary-warning"><strong><?= esc((string) $metrics['update_available']) ?></strong> with updates</span>
</section>

<?php if ($servers === []): ?>
    <div class="empty-state">No servers have been registered yet.</div>
<?php else: ?>
    <section class="operations-server-grid" aria-label="Registered servers">
        <?php foreach ($servers as $server): ?>
            <?= view('components/server_card', ['server' => $server]) ?>
        <?php endforeach ?>
    </section>
<?php endif ?>
<?= $this->endSection() ?>
