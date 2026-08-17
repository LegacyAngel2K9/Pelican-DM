<?php $title = 'Administration – Pelican Deployment Manager'; ?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>
<section class="page-heading">
    <div>
        <span class="eyebrow">Administrator</span>
        <h1>System administration</h1>
        <p>Manage users and follow every system job from one place.</p>
    </div>
</section>

<section class="content-grid">
    <a class="panel action-panel" href="<?= esc(site_url('admin/users'), 'attr') ?>">
        <span class="action-icon">U</span>
        <span><strong>Users</strong><small>View registered customers and roles</small></span>
        <span aria-hidden="true">→</span>
    </a>
    <a class="panel action-panel" href="<?= esc(site_url('jobs'), 'attr') ?>">
        <span class="action-icon">J</span>
        <span><strong>Jobs</strong><small>View progress, steps, and authorized live logs</small></span>
        <span aria-hidden="true">→</span>
    </a>
    <a class="panel action-panel" href="<?= esc(site_url('admin/releases'), 'attr') ?>">
        <span class="action-icon">R</span>
        <span><strong>Release monitor</strong><small>View the latest Panel/Wings releases and check history</small></span>
        <span aria-hidden="true">→</span>
    </a>
</section>
<?= $this->endSection() ?>
