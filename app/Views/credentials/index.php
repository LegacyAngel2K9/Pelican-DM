<?php

declare(strict_types=1);

$title = 'Credentials – Pelican Deployment Manager';
$statusLabel = static fn (string $status): string => match ($status) {
    'connected' => 'Connected',
    'limited'   => 'Missing permissions',
    'missing_permissions' => 'Must be tested again',
    'failed'    => 'Connection failed',
    'invalid'   => 'Invalid',
    default     => 'Not validated',
};
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>
<section class="page-heading">
    <div>
        <span class="eyebrow">Credentials / Phase 2</span>
        <h1>Secure credential vault</h1>
        <p>Secrets are encrypted before storage and are never shown again in the frontend. Panel connections can be validated without changing remote nodes.</p>
    </div>
    <span class="health-pill"><span class="status-dot"></span> Encryption active</span>
</section>

<section class="vault-section">
    <div class="section-heading">
        <div>
            <h2>SSH credentials</h2>
            <p>Reusable credentials for future server registration.</p>
        </div>
        <a class="button button-primary" href="<?= esc(site_url('credentials/ssh/new'), 'attr') ?>">Add SSH</a>
    </div>

    <?php if ($sshCredentials === []): ?>
        <div class="empty-state">No SSH credentials are registered.</div>
    <?php else: ?>
        <div class="record-grid">
            <?php foreach ($sshCredentials as $credential): ?>
                <article class="panel record-card">
                    <div class="record-card-heading">
                        <div><span class="record-icon">SSH</span><h3><?= esc($credential['name']) ?></h3></div>
                        <span class="badge badge-neutral"><?= esc($credential['auth_type_label']) ?></span>
                    </div>
                    <dl class="record-details">
                        <div><dt>Login</dt><dd><?= esc($credential['ssh_username']) ?>@port <?= esc((string) $credential['ssh_port']) ?></dd></div>
                        <div><dt>Secret</dt><dd class="masked-secret"><?= esc($credential['secret_masked']) ?></dd></div>
                    </dl>
                    <div class="record-actions">
                        <a class="button button-ghost button-small" href="<?= esc(site_url('credentials/ssh/' . $credential['id'] . '/edit'), 'attr') ?>">Edit</a>
                        <form action="<?= esc(site_url('credentials/ssh/' . $credential['id'] . '/delete'), 'attr') ?>" method="post">
                            <?= csrf_field() ?>
                            <button class="button button-danger button-small" type="submit">Delete</button>
                        </form>
                    </div>
                </article>
            <?php endforeach ?>
        </div>
    <?php endif ?>
</section>

<section class="vault-section">
    <div class="section-heading">
        <div>
            <h2>Cloudflare</h2>
            <p>The token is used by Certbot dns-cloudflare. Account ID is an optional scope and is not sent to Certbot.</p>
        </div>
        <a class="button button-primary" href="<?= esc(site_url('credentials/cloudflare/new'), 'attr') ?>">Add Cloudflare</a>
    </div>

    <?php if ($cloudflareAccounts === []): ?>
        <div class="empty-state">No Cloudflare accounts are registered.</div>
    <?php else: ?>
        <div class="record-grid">
            <?php foreach ($cloudflareAccounts as $account): ?>
                <article class="panel record-card">
                    <div class="record-card-heading">
                        <div><span class="record-icon">CF</span><h3><?= esc($account['name']) ?></h3></div>
                        <span class="badge badge-neutral"><?= esc($statusLabel($account['connection_status'])) ?></span>
                    </div>
                    <dl class="record-details">
                        <div><dt>Account ID</dt><dd><?= esc($account['account_identifier'] ?? 'Not set') ?></dd></div>
                        <div><dt>Token</dt><dd class="masked-secret"><?= esc($account['token_masked']) ?></dd></div>
                        <div><dt>Last validated</dt><dd><?= esc($account['last_validated_at'] ?? 'Not tested') ?></dd></div>
                        <div><dt>Zones</dt><dd><?= esc((string) ($account['accessible_zone_count'] ?? 0)) ?></dd></div>
                        <div><dt>DNS access</dt><dd><?= ($account['dns_write_status'] ?? 'untested') === 'unverified' ? 'Read verified · Write checked on use' : esc($account['dns_write_status'] ?? 'untested') ?></dd></div>
                    </dl>
                    <div class="record-actions">
                        <a class="button button-ghost button-small" href="<?= esc(site_url('credentials/cloudflare/' . $account['id'] . '/edit'), 'attr') ?>">Edit</a>
                        <form action="<?= esc(site_url('credentials/cloudflare/' . $account['id'] . '/validate'), 'attr') ?>" method="post">
                            <?= csrf_field() ?>
                            <button class="button button-primary button-small" type="submit">Test token and zones</button>
                        </form>
                        <form action="<?= esc(site_url('credentials/cloudflare/' . $account['id'] . '/delete'), 'attr') ?>" method="post">
                            <?= csrf_field() ?>
                            <button class="button button-danger button-small" type="submit">Delete</button>
                        </form>
                    </div>
                </article>
            <?php endforeach ?>
        </div>
    <?php endif ?>
</section>

<section class="vault-section">
    <div class="section-heading">
        <div>
            <h2>Pelican Panels</h2>
            <p>Existing Panel installations and encrypted Application API keys.</p>
        </div>
        <a class="button button-primary" href="<?= esc(site_url('credentials/panels/new'), 'attr') ?>">Add Panel</a>
    </div>

    <?php if ($pelicanPanels === []): ?>
        <div class="empty-state">No Pelican Panels are registered.</div>
    <?php else: ?>
        <div class="record-grid">
            <?php foreach ($pelicanPanels as $panel): ?>
                <article class="panel record-card">
                    <div class="record-card-heading">
                        <div><span class="record-icon">P</span><h3><?= esc($panel['name']) ?></h3></div>
                        <span class="badge <?= $panel['connection_status'] === 'connected' ? 'badge-success' : ($panel['connection_status'] === 'unvalidated' ? 'badge-neutral' : 'badge-warning') ?>"><?= esc($statusLabel($panel['connection_status'])) ?></span>
                    </div>
                    <dl class="record-details">
                        <div><dt>URL</dt><dd><a href="<?= esc($panel['base_url'], 'attr') ?>" rel="noreferrer"><?= esc($panel['base_url']) ?></a></dd></div>
                        <div><dt>API key</dt><dd class="masked-secret"><?= esc($panel['api_key_masked']) ?></dd></div>
                        <div><dt>Version</dt><dd><?= esc($panel['observed_version'] ?? 'Not observed') ?></dd></div>
                    </dl>
                    <div class="record-actions">
                        <a class="button button-primary button-small" href="<?= esc(site_url('credentials/panels/' . $panel['id']), 'attr') ?>">Open / test</a>
                        <a class="button button-ghost button-small" href="<?= esc(site_url('credentials/panels/' . $panel['id'] . '/edit'), 'attr') ?>">Edit</a>
                        <form action="<?= esc(site_url('credentials/panels/' . $panel['id'] . '/delete'), 'attr') ?>" method="post">
                            <?= csrf_field() ?>
                            <button class="button button-danger button-small" type="submit">Delete</button>
                        </form>
                    </div>
                </article>
            <?php endforeach ?>
        </div>
    <?php endif ?>
</section>
<?= $this->endSection() ?>
