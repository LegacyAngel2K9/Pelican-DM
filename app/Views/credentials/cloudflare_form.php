<?php

declare(strict_types=1);

$editing   = is_array($account);
$safeInput = session()->getFlashdata('safe_input');
$safeInput = is_array($safeInput) ? $safeInput : [];
$values    = $editing ? $account : $safeInput;
$title     = ($editing ? 'Edit Cloudflare' : 'New Cloudflare account') . ' – Pelican Deployment Manager';
$action    = $editing
    ? site_url('credentials/cloudflare/' . $account['id'])
    : site_url('credentials/cloudflare');
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>
<section class="page-heading compact-heading">
    <div>
        <span class="eyebrow">Credentials / Cloudflare</span>
        <h1><?= $editing ? 'Edit Cloudflare account' : 'New Cloudflare account' ?></h1>
        <p>Use a scoped API token. The legacy global API key is not supported by default.</p>
    </div>
</section>

<div class="panel form-panel form-panel-narrow">
    <form action="<?= esc($action, 'attr') ?>" method="post" class="form-stack">
        <?= csrf_field() ?>
        <label>
            <span>Name</span>
            <input type="text" name="name" minlength="2" maxlength="120" value="<?= esc((string) ($values['name'] ?? ''), 'attr') ?>" required autofocus>
            <small>Example: Customer Network</small>
        </label>
        <label>
            <span>Cloudflare Account ID</span>
            <input type="text" name="account_identifier" minlength="32" maxlength="32" value="<?= esc((string) ($values['account_identifier'] ?? ''), 'attr') ?>" autocomplete="off">
            <small>Required for account-owned tokens (as shown on the “Token created successfully” screen); optional for user tokens. It is not a secret.</small>
        </label>
        <label>
            <span>Cloudflare API token</span>
            <input type="password" name="api_token" maxlength="4096" autocomplete="new-password" <?= $editing ? '' : 'required' ?>>
            <small><?= $editing ? 'Leave this field blank to preserve the stored token.' : 'The token is encrypted and cannot be read back in the UI.' ?></small>
        </label>
        <div class="info-box">Certbot requires <strong>Zone → DNS → Edit</strong> and the relevant zones in the token resource scope. “Account DNS Settings”, “DNS View”, or all account permissions do not replace Zone DNS. The test reads zones and records without creating records.</div>
        <div class="form-actions">
            <a class="button button-ghost" href="<?= esc(site_url('credentials'), 'attr') ?>">Cancel</a>
            <button class="button button-primary" type="submit"><?= $editing ? 'Save changes' : 'Save encrypted' ?></button>
        </div>
    </form>
</div>
<?= $this->endSection() ?>
