<?php

declare(strict_types=1);

$editing   = is_array($panel);
$safeInput = session()->getFlashdata('safe_input');
$safeInput = is_array($safeInput) ? $safeInput : [];
$values    = $editing ? $panel : $safeInput;
$title     = ($editing ? 'Edit Pelican Panel' : 'New Pelican Panel') . ' – Pelican Deployment Manager';
$action    = $editing
    ? site_url('credentials/panels/' . $panel['id'])
    : site_url('credentials/panels');
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>
<section class="page-heading compact-heading">
    <div>
        <span class="eyebrow">Credentials / Pelican Panels</span>
        <h1><?= $editing ? 'Edit Pelican Panel' : 'Register Pelican Panel' ?></h1>
        <p>Register an existing Panel. The connection is tested only when you explicitly select “Test connection”.</p>
    </div>
</section>

<div class="panel form-panel form-panel-narrow">
    <form action="<?= esc($action, 'attr') ?>" method="post" class="form-stack">
        <?= csrf_field() ?>
        <label>
            <span>Panel name</span>
            <input type="text" name="name" minlength="2" maxlength="120" value="<?= esc((string) ($values['name'] ?? ''), 'attr') ?>" required autofocus>
        </label>
        <label>
            <span>Panel URL</span>
            <input type="url" name="base_url" maxlength="2048" placeholder="https://panel.example.com" value="<?= esc((string) ($values['base_url'] ?? ''), 'attr') ?>" required>
            <small>HTTPS is required. Query strings and URL credentials are rejected.</small>
        </label>
        <label>
            <span>Application API key</span>
            <input type="password" name="application_api_key" maxlength="4096" autocomplete="new-password" <?= $editing ? '' : 'required' ?>>
            <small><?= $editing ? 'Leave this field blank to preserve the stored API key.' : 'Use an Application API key (papp_…). The key is encrypted and never shown again.' ?></small>
        </label>
        <div class="info-box">The HTTPS certificate, key, and Node/Allocation Read + Write permissions are validated without creating or changing data. The Panel version is linked from read-only SSH discovery when the URL matches a registered server.</div>
        <div class="form-actions">
            <a class="button button-ghost" href="<?= esc(site_url('credentials'), 'attr') ?>">Cancel</a>
            <button class="button button-primary" type="submit"><?= $editing ? 'Save changes' : 'Save encrypted' ?></button>
        </div>
    </form>
</div>
<?= $this->endSection() ?>
