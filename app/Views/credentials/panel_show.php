<?php

declare(strict_types=1);

$title = $panel['name'] . ' – Pelican Deployment Manager';
$statusLabel = match ($panel['connection_status']) {
    'connected' => 'Connected',
    'limited' => 'Missing permissions',
    'invalid' => 'Invalid key',
    'failed' => 'Connection failed',
    default => 'Not validated',
};
$statusClass = match ($panel['connection_status']) {
    'connected' => 'badge-success',
    'invalid', 'failed' => 'badge-error',
    'limited' => 'badge-warning',
    default => 'badge-neutral',
};
$permissionLabel = static fn (string $status): string => match ($status) {
    'granted' => 'Confirmed',
    'missing' => 'Missing',
    default => 'Not tested',
};
$permissionClass = static fn (string $status): string => match ($status) {
    'granted' => 'badge-success',
    'missing' => 'badge-error',
    default => 'badge-neutral',
};
$roleLabel = static fn (?string $role): string => match ($role) {
    'panel' => 'Panel',
    'node' => 'Node',
    'panel_node' => 'Panel + Node',
    default => 'Not selected',
};
$sourceLabel = static fn (string $source): string => match ($source) {
    'manual' => 'Manual link',
    'automatic' => 'Automatic FQDN match',
    default => 'Not linked',
};
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>
<section class="page-heading">
    <div>
        <span class="eyebrow">Credentials / Existing Panel</span>
        <h1><?= esc($panel['name']) ?></h1>
        <p><a href="<?= esc($panel['base_url'], 'attr') ?>" target="_blank" rel="noopener noreferrer"><?= esc($panel['base_url']) ?></a></p>
    </div>
    <div class="record-actions">
        <a class="button button-ghost" href="<?= esc(site_url('credentials/panels/' . $panel['id'] . '/edit'), 'attr') ?>">Edit</a>
        <a class="button button-ghost" href="<?= esc(site_url('credentials'), 'attr') ?>">Credentials</a>
    </div>
</section>

<section class="metric-grid" aria-label="Panel status">
    <article class="metric-card"><span>Connection</span><strong><span class="badge <?= esc($statusClass, 'attr') ?>"><?= esc($statusLabel) ?></span></strong><small><?= esc($panel['last_validated_at'] ?? 'Not tested') ?></small></article>
    <article class="metric-card"><span>TLS</span><strong><?= esc($panel['tls_status'] === 'valid' ? 'Valid' : 'Not confirmed') ?></strong><small>Certificate and hostname are verified</small></article>
    <article class="metric-card"><span>Panel version</span><strong><?= esc($panel['observed_version'] ?? 'Unknown') ?></strong><small>From matched SSH discovery</small></article>
    <article class="metric-card metric-card-accent"><span>Existing nodes</span><strong><?= esc((string) count($panel['nodes'])) ?></strong><small>Read only from the Application API</small></article>
</section>

<section class="content-grid">
    <article class="panel">
        <div class="panel-heading"><h2>API permissions</h2></div>
        <dl class="detail-list">
            <?php foreach (['nodes_read' => 'Node Read', 'nodes_write' => 'Node Write', 'allocations_read' => 'Allocation Read', 'allocations_write' => 'Allocation Write'] as $key => $label): ?>
                <div><dt><?= esc($label) ?></dt><dd><span class="badge <?= esc($permissionClass($panel['permissions'][$key]), 'attr') ?>"><?= esc($permissionLabel($panel['permissions'][$key])) ?></span></dd></div>
            <?php endforeach ?>
        </dl>
    </article>
    <article class="panel">
        <div class="panel-heading"><h2>Local link</h2></div>
        <dl class="detail-list">
            <div><dt>Matched Panel server</dt><dd><?= esc($panel['matched_server_name'] ?? 'No automatic match') ?></dd></div>
            <div><dt>Server role</dt><dd><span class="badge <?= in_array($panel['matched_server_role'], ['panel', 'panel_node'], true) ? 'badge-success' : ($panel['matched_server_id'] === null ? 'badge-neutral' : 'badge-warning') ?>"><?= esc($roleLabel($panel['matched_server_role'])) ?></span></dd></div>
            <div><dt>Match method</dt><dd><?= esc($sourceLabel($panel['matched_server_source'])) ?></dd></div>
            <div><dt>Application API key</dt><dd class="masked-secret"><?= esc($panel['api_key_masked']) ?></dd></div>
            <div><dt>Last validated</dt><dd><?= esc($panel['last_validated_at'] ?? 'Not tested') ?></dd></div>
        </dl>
        <form action="<?= esc(site_url('credentials/panels/' . $panel['id'] . '/server'), 'attr') ?>" method="post" class="form-stack compact-form">
            <?= csrf_field() ?>
            <label>
                <span>Link to a registered Panel server</span>
                <select name="server_id">
                    <option value="">No manual link</option>
                    <?php foreach ($panel['available_panel_servers'] as $server): ?>
                        <option value="<?= esc((string) $server['id'], 'attr') ?>" <?= $panel['matched_server_source'] === 'manual' && $panel['matched_server_id'] === $server['id'] ? 'selected' : '' ?>><?= esc($server['name'] . ' · ' . $server['host']) ?></option>
                    <?php endforeach ?>
                </select>
                <small>Only servers with the Panel or Panel + Node role can be selected.</small>
            </label>
            <div class="form-actions"><button class="button button-ghost button-small" type="submit">Save link</button></div>
        </form>
    </article>
</section>

<?php if ($panel['last_validation_error'] !== null): ?>
    <div class="<?= $panel['connection_status'] === 'limited' ? 'info-box' : 'alert alert-error' ?>"><?= esc($panel['last_validation_error']) ?></div>
<?php endif ?>

<section class="panel preflight-panel">
    <div class="panel-heading"><h2>Safe validation</h2><span class="badge badge-neutral">No remote changes</span></div>
    <p>The test verifies public HTTPS/TLS, the key, and the minimum API permissions. Write tests deliberately send invalid empty payloads that must be rejected by Pelican validation; they cannot create nodes or allocations.</p>
    <form action="<?= esc(site_url('credentials/panels/' . $panel['id'] . '/validate'), 'attr') ?>" method="post" class="form-actions">
        <?= csrf_field() ?>
        <button class="button button-primary" type="submit">Test connection and read nodes</button>
    </form>
</section>

<section class="panel table-panel">
    <div class="panel-heading panel-table-heading"><h2>Existing Panel nodes</h2><span class="badge badge-neutral"><?= esc((string) count($panel['nodes'])) ?></span></div>
    <?php if ($panel['nodes'] === []): ?>
        <div class="empty-state">No nodes have been read yet, or the API key is missing Node Read permission.</div>
    <?php else: ?>
        <div class="table-scroll">
            <table>
                <thead><tr><th>Panel ID</th><th>Node</th><th>FQDN</th><th>Resources</th><th>Matched server</th><th>Last read</th></tr></thead>
                <tbody>
                <?php foreach ($panel['nodes'] as $node): ?>
                    <tr>
                        <td><?= esc((string) $node['remote_node_id']) ?></td>
                        <td><?= esc($node['name']) ?><?= $node['maintenance_mode'] ? '<br><span class="badge badge-warning">Maintenance</span>' : '' ?></td>
                        <td><?= esc($node['fqdn']) ?></td>
                        <td><?= esc(($node['memory_mb'] ?? '—') . ' MB / ' . ($node['disk_mb'] ?? '—') . ' MB / CPU ' . ($node['cpu_percent'] ?? '—') . '%') ?></td>
                        <td>
                            <?php if ($node['matched_server_id'] !== null): ?>
                                <a href="<?= esc(site_url('servers/' . $node['matched_server_id']), 'attr') ?>"><?= esc($node['matched_server_name']) ?></a><br>
                                <span class="badge <?= in_array($node['matched_server_role'], ['node', 'panel_node'], true) ? 'badge-success' : 'badge-warning' ?>"><?= esc($roleLabel($node['matched_server_role'])) ?></span>
                            <?php else: ?>
                                Not matched
                            <?php endif ?>
                            <small class="match-source"><?= esc($sourceLabel($node['match_source'])) ?></small>
                            <form action="<?= esc(site_url('credentials/panels/' . $panel['id'] . '/nodes/' . $node['remote_node_id'] . '/server'), 'attr') ?>" method="post" class="inline-match-form">
                                <?= csrf_field() ?>
                                <label>
                                    <span class="visually-hidden">Link <?= esc($node['name']) ?> to server</span>
                                    <select name="server_id">
                                        <option value="">No manual link</option>
                                        <?php foreach ($panel['available_node_servers'] as $server): ?>
                                            <option value="<?= esc((string) $server['id'], 'attr') ?>" <?= $node['match_source'] === 'manual' && $node['matched_server_id'] === $server['id'] ? 'selected' : '' ?>><?= esc($server['name']) ?></option>
                                        <?php endforeach ?>
                                    </select>
                                </label>
                                <button class="button button-ghost button-small" type="submit">Link</button>
                            </form>
                        </td>
                        <td><?= esc($node['observed_at']) ?></td>
                    </tr>
                <?php endforeach ?>
                </tbody>
            </table>
        </div>
    <?php endif ?>
</section>
<?= $this->endSection() ?>
