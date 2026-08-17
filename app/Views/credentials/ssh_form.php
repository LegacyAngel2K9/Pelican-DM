<?php

declare(strict_types=1);

$editing   = is_array($credential);
$safeInput = session()->getFlashdata('safe_input');
$safeInput = is_array($safeInput) ? $safeInput : [];
$values    = $editing ? $credential : $safeInput;
$title     = ($editing ? 'Edit SSH credential' : 'New SSH credential') . ' – Pelican Deployment Manager';
$action    = $editing
    ? site_url('credentials/ssh/' . $credential['id'])
    : site_url('credentials/ssh');
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>
<section class="page-heading compact-heading">
    <div>
        <span class="eyebrow">Credentials / SSH</span>
        <h1><?= $editing ? 'Edit SSH credential' : 'New SSH credential' ?></h1>
        <p>Sensitive fields are encrypted before storage and are never shown again.</p>
    </div>
</section>

<div class="panel form-panel">
    <form action="<?= esc($action, 'attr') ?>" method="post" class="form-stack">
        <?= csrf_field() ?>
        <div class="form-grid">
            <label>
                <span>Credential name</span>
                <input type="text" name="name" minlength="2" maxlength="120" value="<?= esc((string) ($values['name'] ?? ''), 'attr') ?>" required autofocus>
                <small>Example: Production root key</small>
            </label>
            <label>
                <span>SSH username</span>
                <input type="text" name="ssh_username" maxlength="64" value="<?= esc((string) ($values['ssh_username'] ?? 'root'), 'attr') ?>" required>
            </label>
            <label>
                <span>SSH port</span>
                <input type="number" name="ssh_port" min="1" max="65535" value="<?= esc((string) ($values['ssh_port'] ?? '22'), 'attr') ?>" required>
            </label>
            <label>
                <span>Authentication type</span>
                <select name="auth_type" required>
                    <?php foreach ($authTypes as $type): ?>
                        <option value="<?= esc($type->value, 'attr') ?>" <?= ($values['auth_type'] ?? 'password') === $type->value ? 'selected' : '' ?>><?= esc($type->label()) ?></option>
                    <?php endforeach ?>
                </select>
            </label>
        </div>

        <div class="secret-zone">
            <div>
                <h2>Secrets</h2>
                <p>Only complete fields that belong to the selected authentication type.<?= $editing ? ' Leave relevant fields blank to preserve the existing value.' : '' ?></p>
            </div>
            <label>
                <span>Password</span>
                <input type="password" name="password" maxlength="4096" autocomplete="new-password">
            </label>
            <label>
                <span>SSH private key</span>
                <textarea name="private_key" rows="10" maxlength="262144" spellcheck="false" autocomplete="off"></textarea>
            </label>
            <label>
                <span>Private key passphrase</span>
                <input type="password" name="private_key_passphrase" maxlength="4096" autocomplete="new-password">
            </label>
        </div>

        <div class="form-actions">
            <a class="button button-ghost" href="<?= esc(site_url('credentials'), 'attr') ?>">Cancel</a>
            <button class="button button-primary" type="submit"><?= $editing ? 'Save changes' : 'Save encrypted' ?></button>
        </div>
    </form>
</div>
<?= $this->endSection() ?>
