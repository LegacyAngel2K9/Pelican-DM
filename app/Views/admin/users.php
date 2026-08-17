<?php $title = 'Users – Pelican Deployment Manager'; ?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>
<section class="page-heading">
    <div>
        <span class="eyebrow">Administrator / Users</span>
        <h1>Users</h1>
        <p><?= count($users) ?> registered accounts.</p>
    </div>
</section>

<div class="panel table-panel">
    <div class="table-scroll">
        <table>
            <thead>
            <tr>
                <th>Name</th>
                <th>Email</th>
                <th>Role</th>
                <th>Status</th>
                <th>Created</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($users as $listedUser): ?>
                <tr>
                    <td><?= esc($listedUser['display_name']) ?></td>
                    <td><?= esc($listedUser['email']) ?></td>
                    <td><?= esc(implode(', ', $listedUser['roles'])) ?></td>
                    <td><span class="badge badge-success"><?= esc($listedUser['status']) ?></span></td>
                    <td><?= esc($listedUser['created_at']) ?></td>
                </tr>
            <?php endforeach ?>
            </tbody>
        </table>
    </div>
</div>
<?= $this->endSection() ?>
