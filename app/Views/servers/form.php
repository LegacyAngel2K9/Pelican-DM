<?php

declare(strict_types=1);

$editing   = is_array($server);
$safeInput = session()->getFlashdata('safe_input');
$safeInput = is_array($safeInput) ? $safeInput : [];
$values    = $editing ? $server : $safeInput;
$title     = ($editing ? 'Edit server' : 'Register server') . ' – Pelican Deployment Manager';
$action    = $editing ? site_url('servers/' . $server['id']) : site_url('servers');
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>
<section class="page-heading compact-heading">
    <div>
        <span class="eyebrow"><?= $editing ? 'Server settings' : 'Installation wizard' ?></span>
        <h1><?= $editing ? 'Edit server' : 'Register server' ?></h1>
        <p><?= $editing ? 'Update the saved settings. No remote operation will start.' : 'Guided registration from server identity to a safe, explicit installation workflow.' ?></p>
    </div>
</section>

<?php if (! $editing): ?>
    <nav class="wizard-progress" aria-label="Installation steps" data-wizard-progress>
        <?php foreach (['Server', 'Role', 'Domain', 'Preflight', 'Review', 'Install'] as $index => $label): ?>
            <button type="button" data-wizard-go="<?= esc((string) ($index + 1), 'attr') ?>" aria-current="<?= $index === 0 ? 'step' : 'false' ?>">
                <span><?= esc((string) ($index + 1)) ?></span><?= esc($label) ?>
            </button>
        <?php endforeach ?>
    </nav>
<?php endif ?>

<div class="panel form-panel <?= $editing ? '' : 'wizard-panel' ?>">
    <form action="<?= esc($action, 'attr') ?>" method="post" class="form-stack"<?= $editing ? '' : ' data-server-wizard' ?>>
        <?= csrf_field() ?>

        <fieldset class="form-section"<?= $editing ? '' : ' data-wizard-step="1"' ?>>
            <legend><span><?= $editing ? 'Server' : 'Step 1' ?></span> Server and SSH</legend>
            <p class="form-section-copy">Specify where the manager should connect. IPv4 and IPv6 addresses are read automatically from the server during preflight.</p>
            <div class="form-grid">
                <label>
                    <span>Name</span>
                    <input type="text" name="name" minlength="2" maxlength="120" value="<?= esc((string) ($values['name'] ?? ''), 'attr') ?>" required autofocus data-review-source="name">
                </label>
                <label>
                    <span>Host or IP address</span>
                    <input type="text" name="host" maxlength="253" value="<?= esc((string) ($values['host'] ?? ''), 'attr') ?>" placeholder="203.0.113.10" required data-review-source="host">
                    <small>Do not include <code>ssh://</code> or another protocol.</small>
                </label>
                <label>
                    <span>SSH-port</span>
                    <input type="number" name="ssh_port" min="1" max="65535" value="<?= esc((string) ($values['ssh_port'] ?? '22'), 'attr') ?>" required data-review-source="ssh_port">
                </label>
                <label>
                    <span>SSH credential</span>
                    <select name="ssh_credential_id" required data-review-source="credential">
                        <option value="">Select SSH credential</option>
                        <?php foreach ($sshCredentials as $credential): ?>
                            <option value="<?= esc((string) $credential['id'], 'attr') ?>" <?= (string) ($values['ssh_credential_id'] ?? '') === (string) $credential['id'] ? 'selected' : '' ?>>
                                <?= esc($credential['name'] . ' · ' . $credential['ssh_username']) ?>
                            </option>
                        <?php endforeach ?>
                    </select>
                    <?php if ($sshCredentials === []): ?><small>Create an SSH credential in the credential vault first.</small><?php endif ?>
                </label>
                <label>
                    <span>Optional sudo password</span>
                    <input type="password" name="sudo_password" maxlength="4096" autocomplete="new-password">
                    <small><?= $editing ? 'Leave blank to keep the saved password.' : 'Encrypted with server-bound context and never returned to the UI.' ?></small>
                </label>
                <label>
                    <span>Time zone</span>
                    <input type="text" name="timezone" maxlength="64" value="<?= esc((string) ($values['timezone'] ?? 'Europe/Oslo'), 'attr') ?>" required data-review-source="timezone">
                    <small>IANA name, for example Europe/Oslo.</small>
                </label>
            </div>
            <?php if ($editing && $server['has_sudo_password']): ?>
                <label class="checkbox-row"><input type="checkbox" name="clear_sudo_password" value="1"> <span>Remove saved sudo password</span></label>
            <?php endif ?>
        </fieldset>

        <fieldset class="form-section"<?= $editing ? '' : ' data-wizard-step="2"' ?>>
            <legend><span><?= $editing ? 'Role' : 'Step 2' ?></span> What should be installed?</legend>
            <p class="form-section-copy">The role determines which components are detected and displayed. Selecting a role does not install or uninstall anything.</p>
            <div class="role-choice-grid">
                <?php foreach (['panel' => ['Panel', 'Web panel and related services.'], 'node' => ['Node', 'Wings connected to an existing Pelican Panel.'], 'panel_node' => ['Panel + Node', 'The Panel is installed first, then the local Wings node is connected.']] as $value => [$label, $description]): ?>
                    <label class="role-choice">
                        <input type="radio" name="deployment_role" value="<?= esc($value, 'attr') ?>" <?= ($values['deployment_role'] ?? '') === $value ? 'checked' : '' ?> required data-review-source="role">
                        <span><strong><?= esc($label) ?></strong><small><?= esc($description) ?></small></span>
                    </label>
                <?php endforeach ?>
            </div>
            <div class="info-box role-guidance" data-role-guidance>Select a role to see the relevant workflow.</div>
        </fieldset>

        <fieldset class="form-section"<?= $editing ? '' : ' data-wizard-step="3"' ?>>
            <legend><span><?= $editing ? 'Network' : 'Step 3' ?></span> Domain, DNS, and SSL</legend>
            <p class="form-section-copy">Selecting a Cloudflare account enables DNS-01. Without Cloudflare, Let’s Encrypt HTTP-01 is used when SSL is configured.</p>
            <div class="form-grid">
                <label>
                    <span>Domain / FQDN</span>
                    <input type="text" name="domain" maxlength="253" value="<?= esc((string) ($values['domain'] ?? ''), 'attr') ?>" placeholder="node01.example.com" data-review-source="domain">
                    <small>Public name for Panel or Wings. It can be added later.</small>
                </label>
                <label>
                    <span>Cloudflare account</span>
                    <select name="cloudflare_account_id" data-review-source="cloudflare">
                        <option value="">None · Let’s Encrypt HTTP-01</option>
                        <?php foreach ($cloudflareAccounts as $account): ?>
                            <option value="<?= esc((string) $account['id'], 'attr') ?>" <?= (string) ($values['cloudflare_account_id'] ?? '') === (string) $account['id'] ? 'selected' : '' ?>><?= esc($account['name']) ?> · DNS-01</option>
                        <?php endforeach ?>
                    </select>
                </label>
            </div>
            <div class="wizard-safety-grid">
                <div><span class="check">✓</span><p><strong>Multiple IPv4/IPv6 addresses</strong><small>Read from interfaces; IP addresses are not entered manually.</small></p></div>
                <div><span class="check">✓</span><p><strong>Proxy-aware</strong><small>The origin address and certificate name are checked separately.</small></p></div>
                <div><span class="check">✓</span><p><strong>Certbot</strong><small>The actual certificate, HTTPS, and renewal are verified.</small></p></div>
            </div>
        </fieldset>

        <?php if (! $editing): ?>
            <fieldset class="form-section" data-wizard-step="4">
                <legend><span>Step 4</span> Read-only preflight</legend>
                <p class="form-section-copy">After registration, confirm the SSH host key before running preflight. Preflight makes no remote changes.</p>
                <div class="preflight-preview" aria-label="Planned preflight checks">
                    <?php foreach (['SSH and host key', 'Root / sudo', 'OS and architecture', 'systemd and virtualization', 'Docker capacity', 'DNS and ports', 'RAM and disk', 'Existing Pelican installations'] as $check): ?>
                        <div><span class="status-dot status-dot-pending" aria-hidden="true"></span><span><?= esc($check) ?></span><strong>Pending</strong></div>
                    <?php endforeach ?>
                </div>
                <div class="info-box">If one component is blocked, operations that are safe for the selected role remain available. Existing or partial installations are never overwritten.</div>
            </fieldset>

            <fieldset class="form-section" data-wizard-step="5">
                <legend><span>Step 5</span> Review the plan</legend>
                <p class="form-section-copy">Review the registration. Secrets are not shown in the summary.</p>
                <dl class="detail-list wizard-review">
                    <div><dt>Server</dt><dd data-review-value="name">—</dd></div>
                    <div><dt>SSH</dt><dd><span data-review-value="host">—</span>:<span data-review-value="ssh_port">22</span></dd></div>
                    <div><dt>Credential</dt><dd data-review-value="credential">—</dd></div>
                    <div><dt>Role</dt><dd data-review-value="role">—</dd></div>
                    <div><dt>Domain</dt><dd data-review-value="domain">Not set</dd></div>
                    <div><dt>SSL method</dt><dd data-review-value="cloudflare">Let’s Encrypt HTTP-01</dd></div>
                    <div><dt>Time zone</dt><dd data-review-value="timezone">Europe/Oslo</dd></div>
                </dl>
            </fieldset>

            <fieldset class="form-section" data-wizard-step="6">
                <legend><span>Step 6</span> Ready for the installation workflow</legend>
                <div class="install-handoff">
                    <span class="install-handoff-icon" aria-hidden="true">✓</span>
                    <div><h2>Register without remote changes</h2><p>The button below saves the server locally. You can then continue with fingerprint verification, preflight, review, and a separate explicit installation operation.</p></div>
                </div>
                <label>
                    <span>Notes</span>
                    <textarea name="notes" rows="4" maxlength="10000"><?= esc((string) ($values['notes'] ?? '')) ?></textarea>
                </label>
                <div class="info-box">Registering a server does not install packages, change DNS, or restart services.</div>
            </fieldset>
        <?php else: ?>
            <fieldset class="form-section">
                <legend><span>Notes</span> Internal documentation</legend>
                <label><span>Notes</span><textarea name="notes" rows="5" maxlength="10000"><?= esc((string) ($values['notes'] ?? '')) ?></textarea></label>
            </fieldset>
        <?php endif ?>

        <div class="form-actions wizard-actions">
            <a class="button button-ghost" href="<?= esc($editing ? site_url('servers/' . $server['id']) : site_url('servers'), 'attr') ?>">Cancel</a>
            <?php if (! $editing): ?>
                <button class="button button-ghost" type="button" data-wizard-previous hidden>Back</button>
                <button class="button button-primary" type="button" data-wizard-next hidden>Next step</button>
            <?php endif ?>
            <button class="button button-primary" type="submit" <?= $sshCredentials === [] ? 'disabled' : '' ?><?= $editing ? '' : ' data-wizard-submit' ?>><?= $editing ? 'Save changes' : 'Register server and continue' ?></button>
        </div>
    </form>
</div>
<?= $this->endSection() ?>

<?php if (! $editing): ?>
    <?= $this->section('scripts') ?>
    <script src="<?= esc(base_url('assets/server-wizard.js'), 'attr') ?>" defer></script>
    <?= $this->endSection() ?>
<?php endif ?>
