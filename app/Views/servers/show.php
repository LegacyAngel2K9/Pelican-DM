<?php

declare(strict_types=1);

$title = $server['name'] . ' – Pelican Deployment Manager';
$fingerprintCandidate = $fingerprintCandidate ?? null;
$panelComponent = $panelComponent ?? null;
$wingsComponent = $wingsComponent ?? null;
$wantsPanel = in_array($server['deployment_role'], ['panel', 'panel_node'], true);
$wantsNode = in_array($server['deployment_role'], ['node', 'panel_node'], true);
$nodeProvisioning = $nodeProvisioning ?? ['ready' => false, 'blockers' => [], 'resource_plan' => null, 'panels' => [], 'latest_deployment' => null];
$wingsLifecycle = $wingsLifecycle ?? ['ready' => false, 'action' => null, 'blockers' => [], 'target_version' => null, 'latest_operation' => null];
$panelUpdate = $panelUpdate ?? ['ready' => false, 'blockers' => [], 'current_version' => null, 'target_version' => null, 'target_tag' => null];
$panelAutoUpdate = $panelAutoUpdate ?? null;
$wingsAutoUpdate = $wingsAutoUpdate ?? null;
$updateHistory = $updateHistory ?? [];
$serverJobs = $serverJobs ?? [];
$dnsSsl = $dnsSsl ?? ['ready' => false, 'blockers' => [], 'desired_records' => [], 'certificates' => [], 'proxy_allowed' => false, 'ssl_ready' => false];
$runtimeStatus = $runtimeStatus ?? null;
$panelCanQueue = $trustedFingerprint !== null
    && $server['preflight_status'] === 'passed'
    && is_string($server['domain'])
    && $server['domain'] !== ''
    && is_array($panelComponent)
    && $panelComponent['status'] === 'not_installed'
    && $wantsPanel;
$componentBadgeClass = static fn (?array $component): string => match ($component['status'] ?? null) {
    'installed' => 'badge-success',
    'update_available', 'installed_unknown_version', 'manual_review_required', 'failed' => 'badge-warning',
    default => 'badge-neutral',
};
$defaultAdminUsername = preg_replace('/[^A-Za-z0-9._-]/', '-', strstr((string) ($user['email'] ?? 'admin'), '@', true) ?: 'admin') ?: 'admin';
$defaultAdminUsername = strlen($defaultAdminUsername) < 3 ? 'admin' : substr($defaultAdminUsername, 0, 32);
$credentialNames = [];
foreach ($sshCredentials as $credential) {
    $credentialNames[(int) $credential['id']] = (string) $credential['name'];
}
$cloudflareNames = [];
foreach ($cloudflareAccounts as $account) {
    $cloudflareNames[(int) $account['id']] = (string) $account['name'];
}
$formatCapacity = static function (int $bytes): string {
    if ($bytes >= 1_099_511_627_776) {
        return number_format($bytes / 1_099_511_627_776, 2, '.', ',') . ' TiB';
    }
    if ($bytes >= 1_073_741_824) {
        return number_format($bytes / 1_073_741_824, 2, '.', ',') . ' GiB';
    }

    return number_format($bytes / 1_048_576, 0, '.', ',') . ' MiB';
};
$formatUsage = static fn (?float $percent): string => $percent === null ? '—' : number_format($percent, 1, '.', ',') . '%';
$needsFreshPreflight = static function (array $blockers): bool {
    foreach ($blockers as $blocker) {
        if (stripos((string) $blocker, 'preflight') !== false) {
            return true;
        }
    }

    return false;
};
$healthBadgeClass = static fn (string $health): string => match ($health) {
    'healthy' => 'badge-success',
    'warning', 'critical' => 'badge-warning',
    default => 'badge-neutral',
};
$jobBadgeClass = static fn (string $status): string => match ($status) {
    'completed' => 'badge-success',
    'failed', 'cancelled' => 'badge-error',
    'retrying', 'scheduled' => 'badge-warning',
    default => 'badge-neutral',
};
$systemObservation = is_array($latestPreflight['system'] ?? null) ? $latestPreflight['system'] : [];
$osObservation = is_array($latestPreflight['os'] ?? null) ? $latestPreflight['os'] : [];
$resourceObservation = is_array($latestPreflight['resources'] ?? null) ? $latestPreflight['resources'] : [];
$cpuObservation = is_array($resourceObservation['cpu'] ?? null) ? $resourceObservation['cpu'] : [];
$memoryObservation = is_array($resourceObservation['memory'] ?? null) ? $resourceObservation['memory'] : [];
$storageObservation = is_array($latestPreflight['storage'] ?? null) ? $latestPreflight['storage'] : [];
$networkObservation = is_array($latestPreflight['network'] ?? null) ? $latestPreflight['network'] : [];
$componentObservation = is_array($latestPreflight['components'] ?? null) ? $latestPreflight['components'] : [];
$listeningPorts = is_array($networkObservation['listening_ports'] ?? null) ? $networkObservation['listening_ports'] : [];
$portIsListening = static function (int $port) use ($listeningPorts): bool {
    foreach ($listeningPorts as $line) {
        if (preg_match('/:' . preg_quote((string) $port, '/') . '\s/', (string) $line) === 1) {
            return true;
        }
    }

    return false;
};
$primaryDisk = null;
foreach (is_array($storageObservation['disks'] ?? null) ? $storageObservation['disks'] : [] as $disk) {
    if (! is_array($disk)) {
        continue;
    }
    if (($disk['mount_point'] ?? null) === '/') {
        $primaryDisk = $disk;
        break;
    }
    if ($primaryDisk === null || (int) ($disk['total_bytes'] ?? 0) > (int) ($primaryDisk['total_bytes'] ?? 0)) {
        $primaryDisk = $disk;
    }
}
$uptimeSeconds = isset($systemObservation['uptime_seconds']) && is_numeric($systemObservation['uptime_seconds'])
    ? (int) floor((float) $systemObservation['uptime_seconds'])
    : null;
$formatUptime = static function (?int $seconds): string {
    if ($seconds === null) {
        return 'Not observed';
    }
    $days = intdiv($seconds, 86_400);
    $hours = intdiv($seconds % 86_400, 3_600);

    return $days > 0 ? $days . 'd ' . $hours . 'h' : $hours . 'h ' . intdiv($seconds % 3_600, 60) . 'm';
};
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>
<datalist id="automatic-update-timezones">
    <option value="Europe/Oslo"></option><option value="UTC"></option><option value="Europe/Stockholm"></option><option value="Europe/Copenhagen"></option>
</datalist>
<section class="page-heading">
    <div>
        <span class="eyebrow">Server / <?= esc($server['deployment_role_label']) ?></span>
        <h1><?= esc($server['name']) ?></h1>
        <p><?= esc($server['host']) ?>:<?= esc((string) $server['ssh_port']) ?><?= $server['domain'] ? ' · ' . esc($server['domain']) : '' ?></p>
    </div>
    <div class="record-actions">
        <a class="button button-ghost" href="<?= esc(site_url('servers/' . $server['id'] . '/edit'), 'attr') ?>">Edit</a>
        <a class="button button-ghost" href="<?= esc(site_url('servers'), 'attr') ?>">All servers</a>
    </div>
</section>

<nav class="server-tabs" aria-label="Server sections" data-server-tabs>
    <?php foreach (['overview' => 'Overview', 'components' => 'Components', 'resources' => 'Resources', 'dns' => 'DNS', 'ssl' => 'SSL', 'updates' => 'Updates', 'jobs' => 'Jobs', 'console' => 'Console', 'settings' => 'Settings'] as $tab => $label): ?>
        <button type="button" id="tab-<?= esc($tab, 'attr') ?>" data-server-tab="<?= esc($tab, 'attr') ?>" aria-pressed="<?= $tab === 'overview' ? 'true' : 'false' ?>"><?= esc($label) ?></button>
    <?php endforeach ?>
</nav>

<section class="metric-grid server-status-grid" aria-label="Server status" data-server-tab-panel="overview">
    <article class="metric-card"><span>SSH</span><strong><?= esc($server['ssh_status']) ?></strong><small><?= esc($server['last_ssh_check_at'] ?? 'Not checked') ?></small></article>
    <article class="metric-card"><span>Preflight</span><strong><?= esc($server['preflight_status']) ?></strong><small><?= esc($server['last_preflight_at'] ?? 'Not run') ?></small></article>
    <article class="metric-card metric-card-accent"><span>Detected OS</span><strong><?= esc($server['detected_os'] ?? '—') ?></strong><small><?= esc($server['detected_os_version'] ?? 'Awaiting preflight') ?></small></article>
</section>

<section class="panel overview-facts" data-server-tab-panel="overview" aria-labelledby="tab-overview">
    <div class="panel-heading"><h2>Server overview</h2><span class="badge <?= esc($healthBadgeClass((string) ($runtimeStatus['overall_health'] ?? 'unknown')), 'attr') ?>"><?= esc($runtimeStatus['overall_health'] ?? 'not checked') ?></span></div>
    <dl class="overview-fact-grid">
        <div><dt>Hostname</dt><dd><?= esc($server['host']) ?></dd></div>
        <div><dt>IP addresses</dt><dd><?= $server['ip_addresses'] === [] ? 'Not observed' : esc(implode(', ', array_column($server['ip_addresses'], 'address'))) ?></dd></div>
        <div><dt>OS</dt><dd><?= esc(trim(($server['detected_os'] ?? 'Not observed') . ' ' . ($server['detected_os_version'] ?? ''))) ?></dd></div>
        <div><dt>Kernel</dt><dd><?= esc((string) ($systemObservation['kernel'] ?? 'Not observed')) ?></dd></div>
        <div><dt>Uptime</dt><dd><?= esc($formatUptime($uptimeSeconds)) ?></dd></div>
        <div><dt>CPU</dt><dd><?= esc((string) ($cpuObservation['logical_cpus'] ?? '—')) ?> threads<?= empty($cpuObservation['model']) ? '' : ' · ' . esc((string) $cpuObservation['model']) ?></dd></div>
        <div><dt>RAM</dt><dd><?= esc(is_array($runtimeStatus) ? $formatCapacity((int) ($runtimeStatus['memory_used_bytes'] ?? 0)) . ' / ' . $formatCapacity((int) ($runtimeStatus['memory_total_bytes'] ?? 0)) : 'Not observed') ?></dd></div>
        <div><dt>Disk</dt><dd><?= esc(is_array($runtimeStatus) ? $formatCapacity((int) ($runtimeStatus['disk_used_bytes'] ?? 0)) . ' / ' . $formatCapacity((int) ($runtimeStatus['disk_total_bytes'] ?? 0)) : 'Not observed') ?></dd></div>
        <div><dt>Last SSH check</dt><dd><?= esc($server['last_ssh_check_at'] ?? 'Never') ?></dd></div>
    </dl>
</section>

<section class="panel role-first-panel" aria-labelledby="server-role-title" data-server-tab-panel="settings">
    <div class="role-first-copy">
        <span class="eyebrow">Server role</span>
        <div class="role-first-title">
            <h2 id="server-role-title">What should this server be used for?</h2>
            <span class="badge badge-success"><?= esc($server['deployment_role_label']) ?></span>
        </div>
        <p>Your selection controls the workflow below. Irrelevant components and notices are hidden.</p>
    </div>
    <form action="<?= esc(site_url('servers/' . $server['id'] . '/deployment-role'), 'attr') ?>" method="post" class="role-first-form">
        <?= csrf_field() ?>
        <label>
            <span>Server role</span>
            <select name="deployment_role" required>
                <option value="" <?= $server['deployment_role'] === 'unassigned' ? 'selected' : '' ?> disabled>Select server role</option>
                <option value="panel" <?= $server['deployment_role'] === 'panel' ? 'selected' : '' ?>>Panel</option>
                <option value="node" <?= $server['deployment_role'] === 'node' ? 'selected' : '' ?>>Node</option>
                <option value="panel_node" <?= $server['deployment_role'] === 'panel_node' ? 'selected' : '' ?>>Panel + Node</option>
            </select>
        </label>
        <button class="button button-primary" type="submit">Save role</button>
    </form>
</section>

<section class="panel server-health-panel" aria-labelledby="server-health-title" data-server-tab-panel="overview">
    <div class="panel-heading">
        <div>
            <span class="eyebrow">Read-only health</span>
            <h2 id="server-health-title">Operational status</h2>
        </div>
        <span class="badge <?= esc($healthBadgeClass((string) ($runtimeStatus['overall_health'] ?? 'unknown')), 'attr') ?>"><?= esc($runtimeStatus['overall_health'] ?? 'not checked') ?></span>
    </div>
    <?php if (is_array($runtimeStatus)): ?>
        <div class="health-summary-grid">
            <div><span>SSH</span><strong><?= esc($runtimeStatus['ssh_health']) ?></strong></div>
            <?php if ($wantsPanel): ?><div><span>Panel</span><strong><?= esc($runtimeStatus['panel_health']) ?></strong></div><?php endif ?>
            <?php if ($wantsNode): ?><div><span>Wings / Docker</span><strong><?= esc($runtimeStatus['wings_health']) ?> / <?= esc($runtimeStatus['docker_health']) ?></strong></div><?php endif ?>
            <div><span>RAM / Disk</span><strong><?= esc($formatUsage($runtimeStatus['memory_usage_percent'])) ?> / <?= esc($formatUsage($runtimeStatus['disk_usage_percent'])) ?></strong></div>
            <div><span>SSL</span><strong><?= esc($runtimeStatus['ssl_health']) ?></strong></div>
            <div><span>Last checked</span><strong><?= esc($runtimeStatus['observed_at'] ?? '—') ?></strong></div>
        </div>
        <?php if (! empty($runtimeStatus['last_error'])): ?><p class="muted"><?= esc($runtimeStatus['last_error']) ?></p><?php endif ?>
    <?php else: ?>
        <p class="muted">No periodic status has been saved yet.</p>
    <?php endif ?>
    <form action="<?= esc(site_url('servers/' . $server['id'] . '/refresh-status'), 'attr') ?>" method="post" class="form-actions">
        <?= csrf_field() ?>
        <button class="button button-ghost button-small" type="submit" <?= $trustedFingerprint ? '' : 'disabled' ?>>Refresh status now</button>
    </form>
</section>

<?php if ($fingerprintCandidate !== null): ?>
    <section class="panel security-panel" aria-labelledby="fingerprint-title" data-server-tab-panel="settings">
        <span class="eyebrow">Trust on first use</span>
        <h2 id="fingerprint-title">Verify the fingerprint out of band</h2>
        <p>Compare it with the provider console or <code>ssh-keygen -lf /etc/ssh/ssh_host_*.pub</code> on the server.</p>
        <dl class="detail-list">
            <div><dt>Algorithm</dt><dd><?= esc($fingerprintCandidate->algorithm) ?></dd></div>
            <div><dt>SHA-256 fingerprint</dt><dd class="fingerprint-value"><?= esc($fingerprintCandidate->fingerprintSha256) ?></dd></div>
        </dl>
        <form action="<?= esc(site_url('servers/' . $server['id'] . '/ssh/trust'), 'attr') ?>" method="post" class="form-actions">
            <?= csrf_field() ?>
            <input type="hidden" name="fingerprint" value="<?= esc($fingerprintCandidate->fingerprintSha256, 'attr') ?>">
            <button class="button button-primary" type="submit">I have verified it — trust this key</button>
        </form>
    </section>
<?php endif ?>

<section class="content-grid" data-server-tab-panel="settings">
    <article class="panel">
        <div class="panel-heading"><h2>Configuration</h2></div>
        <dl class="detail-list">
            <div><dt>Credential</dt><dd><?= esc($credentialNames[$server['ssh_credential_id']] ?? 'Unknown') ?></dd></div>
            <div><dt>Sudo password</dt><dd class="masked-secret"><?= $server['has_sudo_password'] ? '************' : 'Not saved' ?></dd></div>
            <div><dt>Cloudflare</dt><dd><?= esc($server['cloudflare_account_id'] ? ($cloudflareNames[$server['cloudflare_account_id']] ?? 'Unknown') : 'None') ?></dd></div>
            <div><dt>Timezone</dt><dd><?= esc($server['timezone']) ?></dd></div>
        </dl>
    </article>

    <article class="panel">
        <div class="panel-heading"><h2>SSH security</h2><span class="badge <?= $trustedFingerprint ? 'badge-success' : '' ?>"><?= $trustedFingerprint ? 'Trusted' : 'Untrusted' ?></span></div>
        <?php if ($trustedFingerprint): ?>
            <dl class="detail-list">
                <div><dt>Algorithm</dt><dd><?= esc($trustedFingerprint['algorithm']) ?></dd></div>
                <div><dt>Fingerprint</dt><dd class="fingerprint-value"><?= esc($trustedFingerprint['fingerprint_sha256']) ?></dd></div>
                <div><dt>Trusted at</dt><dd><?= esc($trustedFingerprint['trusted_at']) ?></dd></div>
            </dl>
            <form action="<?= esc(site_url('servers/' . $server['id'] . '/ssh/test'), 'attr') ?>" method="post" class="form-actions">
                <?= csrf_field() ?>
                <button class="button button-primary" type="submit">Test verified SSH</button>
            </form>
        <?php else: ?>
            <p class="muted">No key has been trusted. The fingerprint is retrieved before authentication.</p>
            <form action="<?= esc(site_url('servers/' . $server['id'] . '/ssh/discover'), 'attr') ?>" method="post" class="form-actions">
                <?= csrf_field() ?>
                <button class="button button-primary" type="submit">Retrieve SSH fingerprint</button>
            </form>
        <?php endif ?>
    </article>
</section>

<details class="panel preflight-panel" data-server-tab-panel="dns">
    <summary>Detected IP addresses (<?= esc((string) count($server['ip_addresses'])) ?>)</summary>
    <?php if ($server['ip_addresses'] === []): ?>
        <p>No addresses have been observed yet. They are retrieved automatically after a successful preflight.</p>
    <?php else: ?>
        <div class="table-scroll">
            <table>
                <thead><tr><th>Family</th><th>Address</th><th>Interface</th><th>Scope</th><th>Type</th><th>Last seen</th></tr></thead>
                <tbody>
                <?php foreach ($server['ip_addresses'] as $address): ?>
                    <tr>
                        <td><?= esc(strtoupper($address['family'])) ?></td>
                        <td class="fingerprint-value"><?= esc($address['address']) ?><?= $address['prefix_length'] === null ? '' : '/' . esc((string) $address['prefix_length']) ?></td>
                        <td><?= esc($address['interface_name'] === '' ? 'Unknown' : $address['interface_name']) ?></td>
                        <td><?= esc($address['scope']) ?></td>
                        <td><?= $address['is_public'] ? '<span class="badge badge-success">Public</span>' : '<span class="badge badge-neutral">Private/local</span>' ?></td>
                        <td><?= esc($address['last_seen_at']) ?></td>
                    </tr>
                <?php endforeach ?>
                </tbody>
            </table>
        </div>
    <?php endif ?>
</details>

<section class="panel preflight-panel" data-server-tab-panel="resources">
    <div class="panel-heading"><h2>Read-only preflight</h2><span class="badge"><?= esc($server['preflight_status']) ?></span></div>
    <p>Preflight runs without installation or configuration changes. The HTTP request only creates a short database record; SSH is performed by the CLI worker.</p>
    <form action="<?=esc(site_url('servers/'.$server['id'].'/preflight'),'attr')?>" method="post" class="form-actions"><?=csrf_field()?><button class="button button-primary" type="submit" <?= $trustedFingerprint ? '' : 'disabled' ?>>Queue preflight</button></form>
    <?php if (is_array($latestPreflight)): ?>
        <p><small>Latest run: <?= esc($latestPreflight['run_id']) ?> · <?= esc($latestPreflight['observed_at']) ?></small></p>
        <div class="preflight-result-grid" aria-label="Preflight results">
            <div><span>SSH</span><strong><?= $trustedFingerprint && $server['ssh_status'] === 'connected' ? 'Passed' : 'Not verified' ?></strong></div>
            <div><span>Root / sudo</span><strong><?= ($systemObservation['uid'] ?? null) === '0' || ($systemObservation['sudo_passwordless'] ?? null) === 'yes' || $server['has_sudo_password'] ? 'Passed' : 'Not verified' ?></strong></div>
            <div><span>OS</span><strong><?= esc(trim((string) ($osObservation['name'] ?? $server['detected_os'] ?? 'Unknown') . ' ' . (string) ($osObservation['version'] ?? $server['detected_os_version'] ?? ''))) ?></strong></div>
            <div><span>Architecture</span><strong><?= esc((string) ($systemObservation['architecture'] ?? 'Not observed')) ?></strong></div>
            <div><span>systemd</span><strong><?= ($systemObservation['systemd'] ?? null) === 'yes' ? 'Passed' : 'Not verified' ?></strong></div>
            <div><span>Docker</span><strong><?= ($componentObservation['docker'] ?? 'not_installed') !== 'not_installed' ? 'Installed' : 'Not installed' ?></strong></div>
            <div><span>Virtualization</span><strong><?= esc((string) ($systemObservation['virtualization'] ?? 'Not observed')) ?></strong></div>
            <div><span>DNS</span><strong><?= $server['domain'] ? 'Configured' : 'Not configured' ?></strong></div>
            <div><span>Port 80</span><strong><?= $portIsListening(80) ? 'In use' : 'Available' ?></strong></div>
            <div><span>Port 443</span><strong><?= $portIsListening(443) ? 'In use' : 'Available' ?></strong></div>
            <div><span>RAM</span><strong><?= isset($memoryObservation['MemTotal_bytes']) ? esc($formatCapacity((int) $memoryObservation['MemTotal_bytes'])) : 'Not observed' ?></strong></div>
            <div><span>Disk</span><strong><?= is_array($primaryDisk) ? esc($formatCapacity((int) ($primaryDisk['total_bytes'] ?? 0))) : 'Not observed' ?></strong></div>
        </div>
        <?php if ($wantsNode && ! (bool) ($wingsComponent['installed'] ?? false) && ! $nodeProvisioning['ready']): ?>
            <div class="alert alert-error"><strong>Wings cannot be installed yet.</strong><?php if ($nodeProvisioning['blockers'] !== []): ?><ul><?php foreach ($nodeProvisioning['blockers'] as $blocker): ?><li><?= esc($blocker) ?></li><?php endforeach ?></ul><?php endif ?></div>
            <?php if ($wantsPanel && ($panelComponent['status'] ?? null) === 'not_installed'): ?><div class="info-box">The Panel can still be installed once its requirements are met.</div><?php endif ?>
        <?php endif ?>
        <details>
            <summary>Show technical preflight details</summary>
        <div class="observation-grid">
            <?php foreach (['os', 'system', 'resources', 'storage', 'network'] as $key): ?>
                <?php if (array_key_exists($key, $latestPreflight)): ?>
                    <details>
                        <summary><?= esc(ucfirst($key)) ?></summary>
                        <pre><?= esc((string) json_encode($latestPreflight[$key], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?></pre>
                    </details>
                <?php endif ?>
            <?php endforeach ?>
        </div>
        </details>
    <?php endif ?>
</section>

<?php if ($wantsPanel): ?>
<section class="panel preflight-panel" aria-labelledby="panel-install-title" data-server-tab-panel="components">
    <div class="panel-heading">
        <h2 id="panel-install-title">Pelican Panel</h2>
        <span class="badge <?= esc($componentBadgeClass($panelComponent), 'attr') ?>">
            <?= esc(is_array($panelComponent) ? $panelComponent['status'] : 'must be detected') ?>
        </span>
    </div>
    <?php if (! is_array($panelComponent)): ?>
        <p>Panel status has not yet been observed over SSH. Run a read-only preflight before selecting an operation.</p>
    <?php elseif ((bool) $panelComponent['installed']): ?>
        <p>An existing Panel installation was detected. Installation is blocked and its configuration will not be overwritten.</p>
        <dl class="detail-list">
            <div><dt>Installed version</dt><dd><?= esc($panelComponent['installed_version'] ?? 'Unknown') ?></dd></div>
            <div><dt>Latest published</dt><dd><?= esc($panelComponent['latest_version'] ?? 'Not checked') ?></dd></div>
            <div><dt>Queue service</dt><dd><?= esc($panelComponent['service_status'] ?? 'unknown') ?></dd></div>
            <div><dt>Last observed over SSH</dt><dd><?= esc($panelComponent['last_observed_at'] ?? '—') ?></dd></div>
        </dl>
        <?php if (! empty($panelComponent['public_url'])): ?>
            <div class="form-actions">
                <a class="button button-primary" href="<?= esc((string) $panelComponent['public_url'], 'attr') ?>" target="_blank" rel="noopener noreferrer">Open Panel</a>
            </div>
        <?php endif ?>
        <?php if ($panelComponent['status'] === 'update_available' || $panelUpdate['ready']): ?>
        <section class="component-update-card" aria-labelledby="panel-manual-update-title">
            <div class="component-update-heading">
                <div>
                    <span class="eyebrow">Manual update</span>
                    <h3 id="panel-manual-update-title">Update Pelican Panel</h3>
                </div>
                <span class="badge <?= $panelUpdate['ready'] ? 'badge-success' : 'badge-warning' ?>"><?= $panelUpdate['ready'] ? 'Ready' : 'Requires review' ?></span>
            </div>
            <p>Creates application and database backups, verifies the release, and runs maintenance mode, Composer <code>install</code>, migrations, and a health check.</p>
            <dl class="update-version-flow">
                <div><dt>Installed</dt><dd><?= esc($panelUpdate['current_version'] ?? $panelComponent['installed_version'] ?? 'Unknown') ?></dd></div>
                <div><dt>New version</dt><dd><?= esc($panelUpdate['target_version'] ?? $panelComponent['latest_version'] ?? 'Not checked') ?></dd></div>
            </dl>
            <?php if ($panelUpdate['blockers'] !== []): ?>
                <div class="alert alert-error"><strong>Update is blocked:</strong><ul>
                    <?php foreach ($panelUpdate['blockers'] as $blocker): ?><li><?= esc($blocker) ?></li><?php endforeach ?>
                </ul></div>
            <?php endif ?>
            <?php if ($needsFreshPreflight($panelUpdate['blockers'])): ?>
                <form action="<?= esc(site_url('servers/' . $server['id'] . '/preflight'), 'attr') ?>" method="post" class="component-preflight-action">
                    <?= csrf_field() ?>
                    <span>A fresh read-only check must complete before the production update can be confirmed.</span>
                    <button class="button button-ghost button-small" type="submit" <?= $trustedFingerprint ? '' : 'disabled' ?>>Run new preflight</button>
                </form>
            <?php endif ?>
            <form action="<?= esc(site_url('servers/' . $server['id'] . '/panel/update'), 'attr') ?>" method="post" class="manual-update-form">
                <?= csrf_field() ?>
                <label class="checkbox-row">
                    <input type="checkbox" name="confirm_update_panel" value="1" required <?= $panelUpdate['ready'] ? '' : 'disabled' ?>>
                    <span>I confirm updating the production Panel to the displayed target version. A backup is created first, and a changed target must be confirmed again.</span>
                </label>
                <div class="form-actions"><button class="button button-primary" type="submit" <?= $panelUpdate['ready'] ? '' : 'disabled' ?>>Update Panel using a guarded queue job</button></div>
            </form>
        </section>
        <?php endif ?>
        <?php if (is_array($panelAutoUpdate)): ?>
            <?= view('servers/_automatic_update', ['server' => $server, 'policy' => $panelAutoUpdate]) ?>
        <?php endif ?>
    <?php elseif ($panelComponent['status'] === 'manual_review_required'): ?>
        <p>Panel-related files exist, but they could not be verified as a complete Pelican installation. All automatic write operations are blocked.</p>
        <p class="muted">Inspect <code><?= esc($panelComponent['installation_path'] ?? '/var/www/pelican') ?></code> manually. Deployment Manager does not delete or replace its contents.</p>
    <?php elseif ($panelComponent['status'] === 'not_installed' && ! $wantsPanel): ?>
        <p>Panel is not installed, and the <strong><?= esc($server['deployment_role_label']) ?></strong> server role does not include Panel.</p>
        <p class="muted">Change the server role to Panel or Panel + Node if Panel should be installed here.</p>
    <?php elseif ($panelComponent['status'] === 'not_installed'): ?>
        <p>Installs the latest verified published release to <code>/var/www/pelican</code> with MariaDB, PHP-FPM, Nginx, and Let&rsquo;s Encrypt. <?= $server['cloudflare_account_id'] ? 'Certbot uses Cloudflare DNS-01.' : 'Certbot uses Nginx/HTTP-01.' ?> An existing unknown installation directory is never overwritten.</p>
        <?php if (! $server['domain']): ?><p class="muted">Add a primary domain to the server first.</p><?php endif ?>
        <?php if ($server['preflight_status'] !== 'passed'): ?><p class="muted">A successful preflight is required before installation.</p><?php endif ?>
        <form action="<?= esc(site_url('servers/' . $server['id'] . '/panel/install'), 'attr') ?>" method="post">
            <?= csrf_field() ?>
            <div class="form-grid">
                <label>
                    <span>Panel administrator email</span>
                    <input type="email" name="admin_email" maxlength="254" value="<?= esc((string) ($user['email'] ?? ''), 'attr') ?>" autocomplete="email" required <?= $panelCanQueue ? '' : 'disabled' ?>>
                </label>
                <label>
                    <span>Panel administrator username</span>
                    <input type="text" name="admin_username" minlength="3" maxlength="32" pattern="[A-Za-z0-9._-]{3,32}" value="<?= esc($defaultAdminUsername, 'attr') ?>" autocomplete="username" required <?= $panelCanQueue ? '' : 'disabled' ?>>
                </label>
                <label>
                    <span>Panel administrator password</span>
                    <input type="password" name="admin_password" minlength="12" maxlength="4096" autocomplete="new-password" required <?= $panelCanQueue ? '' : 'disabled' ?>>
                </label>
                <label>
                    <span>Repeat Panel password</span>
                    <input type="password" name="admin_password_confirmation" minlength="12" maxlength="4096" autocomplete="new-password" required <?= $panelCanQueue ? '' : 'disabled' ?>>
                </label>
            </div>
            <label class="checkbox-row">
                <input type="checkbox" name="confirm_install" value="1" required <?= $panelCanQueue ? '' : 'disabled' ?>>
                <span>I confirm the installation and accept Let&rsquo;s Encrypt&rsquo;s terms of service; the email address above is also used as the ACME contact.</span>
            </label>
            <div class="form-actions">
                <button class="button button-primary" type="submit" <?= $panelCanQueue ? '' : 'disabled' ?>>Queue Panel installation</button>
            </div>
        </form>
    <?php else: ?>
        <p>Panel status is <strong><?= esc($panelComponent['status']) ?></strong>. Run a new read-only preflight before attempting another operation.</p>
    <?php endif ?>
</section>
<?php endif ?>

<?php if ($wantsNode): ?>
<section class="panel preflight-panel" aria-labelledby="wings-status-title" data-server-tab-panel="components">
    <div class="panel-heading">
        <h2 id="wings-status-title">Pelican Wings / Node</h2>
        <span class="badge <?= esc($componentBadgeClass($wingsComponent), 'attr') ?>">
            <?= esc(is_array($wingsComponent) ? $wingsComponent['status'] : 'must be detected') ?>
        </span>
    </div>
    <?php if (! is_array($wingsComponent)): ?>
        <p>Wings status has not yet been observed over SSH. Run a read-only preflight.</p>
    <?php elseif ((bool) $wingsComponent['installed']): ?>
        <p>An existing Wings node was detected. <code>/etc/pelican/config.yml</code> is preserved and is never replaced by an update job.</p>
        <dl class="detail-list">
            <div><dt>Installed version</dt><dd><?= esc($wingsComponent['installed_version'] ?? 'Unknown') ?></dd></div>
            <div><dt>Latest published</dt><dd><?= esc($wingsComponent['latest_version'] ?? 'Not checked') ?></dd></div>
            <div><dt>Wings service</dt><dd><?= esc($wingsComponent['service_status'] ?? 'unknown') ?></dd></div>
            <div><dt>Last observed over SSH</dt><dd><?= esc($wingsComponent['last_observed_at'] ?? '—') ?></dd></div>
        </dl>
        <?php if ($wingsComponent['status'] === 'update_available'): ?>
            <p class="muted">An update is available. The update workflow only replaces the verified binary, preserves the node configuration, and checks the service and Panel connection afterward.</p>
        <?php endif ?>
        <?php if ($wingsComponent['status'] === 'update_available' || $wingsLifecycle['action'] === 'update'): ?>
        <section class="component-update-card" aria-labelledby="wings-manual-update-title">
            <div class="component-update-heading">
                <div>
                    <span class="eyebrow">Manual update</span>
                    <h3 id="wings-manual-update-title">Update Pelican Wings</h3>
                </div>
                <span class="badge <?= $wingsLifecycle['ready'] ? 'badge-success' : 'badge-warning' ?>"><?= $wingsLifecycle['ready'] ? 'Ready' : 'Requires review' ?></span>
            </div>
            <p>Only replaces the SHA-256-verified Wings binary, creates a backup, and rolls back automatically on failure. <code>/etc/pelican/config.yml</code> remains unchanged.</p>
            <dl class="update-version-flow">
                <div><dt>Installed</dt><dd><?= esc($wingsComponent['installed_version'] ?? 'Unknown') ?></dd></div>
                <div><dt>New version</dt><dd><?= esc($wingsLifecycle['target_version'] ?? $wingsComponent['latest_version'] ?? 'Not checked') ?></dd></div>
            </dl>
            <?php if ($wingsLifecycle['blockers'] !== []): ?>
                <div class="alert alert-error"><strong>Update is blocked:</strong><ul>
                    <?php foreach ($wingsLifecycle['blockers'] as $blocker): ?><li><?= esc($blocker) ?></li><?php endforeach ?>
                </ul></div>
            <?php endif ?>
            <?php if ($needsFreshPreflight($wingsLifecycle['blockers'])): ?>
                <form action="<?= esc(site_url('servers/' . $server['id'] . '/preflight'), 'attr') ?>" method="post" class="component-preflight-action">
                    <?= csrf_field() ?>
                    <span>Preflight is older than the safety limit. Run a new read-only check to unlock the update button.</span>
                    <button class="button button-ghost button-small" type="submit" <?= $trustedFingerprint ? '' : 'disabled' ?>>Run new preflight</button>
                </form>
            <?php endif ?>
            <form action="<?= esc(site_url('servers/' . $server['id'] . '/wings/update'), 'attr') ?>" method="post" class="manual-update-form">
                <?= csrf_field() ?>
                <label class="checkbox-row">
                    <input type="checkbox" name="confirm_update_wings" value="1" required <?= $wingsLifecycle['ready'] ? '' : 'disabled' ?>>
                    <span>I confirm the manual Wings update to the version shown above.</span>
                </label>
                <div class="form-actions"><button class="button button-primary" type="submit" <?= $wingsLifecycle['ready'] ? '' : 'disabled' ?>>Update Wings using a guarded queue job</button></div>
            </form>
        </section>
        <?php endif ?>
        <?php if (is_array($wingsAutoUpdate)): ?>
            <?= view('servers/_automatic_update', ['server' => $server, 'policy' => $wingsAutoUpdate]) ?>
        <?php endif ?>
    <?php elseif ($wingsComponent['status'] === 'manual_review_required'): ?>
        <p>Only part of the Wings binary, configuration, or service exists. Installation and updates are blocked to prevent overwriting anything.</p>
    <?php else: ?>
        <p>Wings is not installed. A new node must first be created or selected in the registered Panel, then the node configuration is retrieved securely before Wings is installed.</p>
        <p class="muted">A standalone blind Wings installation is never run without an approved Panel connection and node configuration.</p>
    <?php endif ?>
</section>

<details class="panel preflight-panel" data-server-tab-panel="resources">
    <summary>Node in Pelican Panel · <?= $nodeProvisioning['ready'] ? 'ready' : 'blocked' ?></summary>
    <h2 id="node-create-title">Automatic node resources and Panel creation</h2>
    <p>The limits are calculated only from actual total RAM and total capacity of the filesystem containing <code>/var/lib/pelican/volumes</code>. They cannot be changed in the form.</p>

    <?php if (is_array($nodeProvisioning['resource_plan'])): ?>
        <?php $resourcePlan = $nodeProvisioning['resource_plan']; ?>
        <section class="metric-grid node-resource-grid" aria-label="Automatic node capacity">
            <article class="metric-card">
                <span>RAM detected</span>
                <strong><?= esc($formatCapacity((int) $resourcePlan['memory_total_bytes'])) ?></strong>
                <small><?= esc(number_format((int) $resourcePlan['memory_total_mib'])) ?> MiB total</small>
            </article>
            <article class="metric-card metric-card-accent">
                <span>RAM for Pelican</span>
                <strong><?= esc(number_format((int) $resourcePlan['memory_limit_mib'])) ?> MiB</strong>
                <small>95% · host reserve <?= esc(number_format((int) $resourcePlan['memory_reserved_mib'])) ?> MiB</small>
            </article>
            <article class="metric-card">
                <span>Disk detected</span>
                <strong><?= esc($formatCapacity((int) $resourcePlan['disk_total_bytes'])) ?></strong>
                <small><?= esc($resourcePlan['disk_filesystem']) ?> at <?= esc($resourcePlan['disk_mount_point']) ?></small>
            </article>
            <article class="metric-card metric-card-accent">
                <span>Disk for Pelican</span>
                <strong><?= esc(number_format((int) $resourcePlan['disk_limit_mib'])) ?> MiB</strong>
                <small>95% of total capacity</small>
            </article>
        </section>
        <dl class="detail-list managed-policy-list">
            <div><dt>Memory overallocate</dt><dd>0% · managed automatically</dd></div>
            <div><dt>Disk overallocate</dt><dd>0% · managed automatically</dd></div>
            <div><dt>CPU</dt><dd>Unlimited · API value 0</dd></div>
            <div><dt>Preflight</dt><dd><?= esc($resourcePlan['observed_at']) ?> · <?= esc($resourcePlan['preflight_run_id']) ?></dd></div>
        </dl>
    <?php endif ?>

    <?php if ($nodeProvisioning['blockers'] !== []): ?>
        <div class="alert alert-error">
            <strong>Node cannot be created yet:</strong>
            <ul><?php foreach ($nodeProvisioning['blockers'] as $blocker): ?><li><?= esc($blocker) ?></li><?php endforeach ?></ul>
        </div>
    <?php endif ?>

    <?php if (is_array($nodeProvisioning['latest_deployment'])): ?>
        <?php $nodeDeployment = $nodeProvisioning['latest_deployment']; ?>
        <div class="info-box">
            Latest node plan: <strong><?= esc($nodeDeployment['status']) ?></strong>
            · <?= esc($nodeDeployment['display_name']) ?> / <?= esc($nodeDeployment['fqdn']) ?>
            <?php if ($nodeDeployment['remote_node_id'] !== null): ?>· Panel node #<?= esc((string) $nodeDeployment['remote_node_id']) ?><?php endif ?>
            <?php if ($nodeDeployment['has_wings_configuration']): ?>· Wings configuration stored encrypted<?php endif ?>
            <?php if ($nodeDeployment['job_id'] !== null): ?>· <a href="<?= esc(site_url('jobs/' . $nodeDeployment['job_id']), 'attr') ?>">Open job</a><?php endif ?>
        </div>
    <?php endif ?>

    <form action="<?= esc(site_url('servers/' . $server['id'] . '/node/create'), 'attr') ?>" method="post" class="form-stack node-create-form">
        <?= csrf_field() ?>
        <div class="form-grid">
            <label>
                <span>Existing Pelican Panel</span>
                <select name="pelican_panel_id" required <?= $nodeProvisioning['ready'] ? '' : 'disabled' ?>>
                    <option value="">Select validated Panel</option>
                    <?php foreach ($nodeProvisioning['panels'] as $panelOption): ?>
                        <option value="<?= esc((string) $panelOption['id'], 'attr') ?>"><?= esc($panelOption['name'] . ' · ' . $panelOption['base_url']) ?></option>
                    <?php endforeach ?>
                </select>
                <small>A Panel can manage multiple nodes. This server will be linked as one node in the selected Panel.</small>
            </label>
            <label>
                <span>Display name</span>
                <input type="text" name="display_name" minlength="1" maxlength="100" value="<?= esc($server['name'], 'attr') ?>" required <?= $nodeProvisioning['ready'] ? '' : 'disabled' ?>>
            </label>
            <label>
                <span>Node FQDN</span>
                <input type="text" name="fqdn" maxlength="253" value="<?= esc((string) ($server['domain'] ?? ''), 'attr') ?>" placeholder="node01.example.com" required <?= $nodeProvisioning['ready'] ? '' : 'disabled' ?>>
            </label>
            <label>
                <span>Wings HTTPS-port</span>
                <input type="number" name="daemon_listen_port" min="1" max="65535" value="8080" required <?= $nodeProvisioning['ready'] ? '' : 'disabled' ?>>
            </label>
            <label>
                <span>SFTP-port</span>
                <input type="number" name="daemon_sftp_port" min="1" max="65535" value="2022" required <?= $nodeProvisioning['ready'] ? '' : 'disabled' ?>>
            </label>
        </div>
        <label class="checkbox-row">
            <input type="checkbox" name="confirm_create_node" value="1" required <?= $nodeProvisioning['ready'] ? '' : 'disabled' ?>>
            <span>I confirm that a new node should be created in the selected production Panel with the locked resource limits above.</span>
        </label>
        <div class="form-actions">
            <button class="button button-primary" type="submit" <?= $nodeProvisioning['ready'] ? '' : 'disabled' ?>>Create node using a guarded queue job</button>
        </div>
    </form>
    <p class="muted">Creating the node securely links this server to the selected Panel and stores the generated Wings configuration encrypted. When the job completes, use Wings installation below to apply the configuration and start the service.</p>
</details>

<?php if (! (bool) ($wingsComponent['installed'] ?? false)): ?>
<details class="panel preflight-panel" data-server-tab-panel="components">
    <summary>Wings installation · <?= $wingsLifecycle['ready'] ? 'ready' : 'blocked' ?></summary>
    <h2 id="wings-lifecycle-title">Wings lifecycle</h2>
    <p>The installation runs as a guarded worker job and requires an approved Panel node with an encrypted Wings configuration.</p>

    <?php if ($wingsLifecycle['target_version'] !== null): ?>
        <dl class="detail-list">
            <div><dt>Verified target</dt><dd><?= esc($wingsLifecycle['target_version']) ?></dd></div>
            <div><dt>Architecture</dt><dd><?= esc($wingsLifecycle['architecture'] ?? 'unknown') ?></dd></div>
            <div><dt>Release integrity</dt><dd>GitHub SHA-256 is required before installing the binary</dd></div>
        </dl>
    <?php endif ?>

    <?php if ($wingsLifecycle['blockers'] !== []): ?>
        <div class="alert alert-error">
            <strong>Wings operation is blocked:</strong>
            <ul><?php foreach ($wingsLifecycle['blockers'] as $blocker): ?><li><?= esc($blocker) ?></li><?php endforeach ?></ul>
        </div>
    <?php endif ?>

    <?php if (is_array($wingsLifecycle['latest_operation'])): ?>
        <?php $wingsOperation = $wingsLifecycle['latest_operation']; ?>
        <div class="info-box">
            Latest Wings operation: <strong><?= esc($wingsOperation['operation'] . ' · ' . $wingsOperation['status']) ?></strong>
            · target <?= esc($wingsOperation['target_version']) ?>
            <?php if ($wingsOperation['job_id'] !== null): ?>· <a href="<?= esc(site_url('jobs/' . $wingsOperation['job_id']), 'attr') ?>">Open job</a><?php endif ?>
        </div>
    <?php endif ?>

    <?php if ($wingsLifecycle['action'] === 'install'): ?>
        <form action="<?= esc(site_url('servers/' . $server['id'] . '/wings/install'), 'attr') ?>" method="post" class="form-stack">
            <?= csrf_field() ?>
            <label>
                <span>Let’s Encrypt email</span>
                <input type="email" name="acme_email" maxlength="254" value="<?= esc((string) ($user['email'] ?? ''), 'attr') ?>" required <?= $wingsLifecycle['ready'] ? '' : 'disabled' ?>>
            </label>
            <label class="checkbox-row">
                <input type="checkbox" name="confirm_install_wings" value="1" required <?= $wingsLifecycle['ready'] ? '' : 'disabled' ?>>
                <span>I confirm installation of Docker, the TLS certificate, required UFW/firewalld rules, the verified Wings binary, securely retrieved encrypted configuration, and systemd on the production server.</span>
            </label>
            <div class="form-actions"><button class="button button-primary" type="submit" <?= $wingsLifecycle['ready'] ? '' : 'disabled' ?>>Install and activate Wings using a guarded queue job</button></div>
        </form>
    <?php endif ?>
</details>
<?php endif ?>
<?php endif ?>

<?php if ($updateHistory !== []): ?>
<details class="panel preflight-panel" data-server-tab-panel="updates">
    <summary>Update history · <?= esc((string) count($updateHistory)) ?> events</summary>
    <div class="table-scroll"><table>
        <thead><tr><th>Component</th><th>Version</th><th>Trigger</th><th>Status</th><th>Time</th><th>Console</th></tr></thead>
        <tbody><?php foreach ($updateHistory as $entry): ?><tr>
            <td><?= esc(ucfirst((string) $entry['component'])) ?></td>
            <td><?= esc(($entry['old_version'] ?? '—') . ' → ' . $entry['target_version']) ?><?php if (! empty($entry['final_detected_version'])): ?><br><small>Actual: <?= esc($entry['final_detected_version']) ?></small><?php endif ?></td>
            <td><?= esc($entry['trigger_type']) ?></td>
            <td><?= esc($entry['effective_status']) ?></td>
            <td><?= esc((string) ($entry['effective_started_at'] ?? '—')) ?><br><small><?= esc((string) ($entry['effective_finished_at'] ?? 'in progress')) ?><?= $entry['duration_seconds'] === null ? '' : ' · ' . esc((string) $entry['duration_seconds']) . ' s' ?></small></td>
            <td><?php if ($entry['job_id'] !== null): ?><a href="<?= esc(site_url('jobs/' . $entry['job_id']), 'attr') ?>">Job #<?= esc((string) $entry['job_id']) ?></a><?php else: ?>—<?php endif ?></td>
        </tr><?php endforeach ?></tbody>
    </table></div>
</details>
<?php endif ?>

<?php if ($updateHistory === []): ?>
<section class="panel preflight-panel" data-server-tab-panel="updates" aria-labelledby="tab-updates">
    <div class="panel-heading"><h2>Update history</h2><span class="badge badge-neutral">0 events</span></div>
    <p class="muted">No Panel or Wings updates have run on this server.</p>
</section>
<?php endif ?>

<section class="panel preflight-panel" aria-labelledby="dns-ssl-title" data-server-tab-panel="ssl">
    <div class="panel-heading">
        <h2 id="dns-ssl-title">SSL</h2>
        <span class="badge <?= $dnsSsl['ssl_ready'] ? 'badge-success' : 'badge-warning' ?>"><?= $dnsSsl['ssl_ready'] ? 'Ready' : 'Awaiting component' ?></span>
    </div>
    <p><strong>Selected method:</strong> <?= esc($dnsSsl['ssl_challenge'] ?? ($server['cloudflare_account_id'] ? 'Let’s Encrypt via Cloudflare DNS-01' : 'Let’s Encrypt HTTP-01')) ?>.</p>
    <dl class="detail-list">
        <div><dt>Public TLS/Panel name</dt><dd><?= esc((string) ($dnsSsl['domain'] ?? '—')) ?></dd></div>
        <div><dt>Origin/SSH name</dt><dd><?= esc((string) ($dnsSsl['origin_host'] ?? $server['host'])) ?></dd></div>
    </dl>
    <?php if (! empty($dnsSsl['domain']) && ($dnsSsl['domain'] ?? null) !== ($dnsSsl['origin_host'] ?? $server['host'])): ?>
        <p class="muted">CNAME setups are supported: the certificate, HTTP Host, and SNI use the public name, while the origin/SSH name can be DNS only and point to the server&rsquo;s A/AAAA addresses.</p>
    <?php endif ?>
    <p class="muted"><?= $server['cloudflare_account_id']
        ? 'Certbot installs the dns-cloudflare plugin and stores the token root-only (0600) for automatic renewal. The Account ID is not sent to Certbot.'
        : 'No Cloudflare account is selected. Certbot uses Nginx/HTTP-01 for Panel or standalone HTTP-01 for Wings.' ?></p>

    <form action="<?= esc(site_url('servers/' . $server['id'] . '/ssl/configure'), 'attr') ?>" method="post" class="form-stack">
        <?= csrf_field() ?>
        <label><span>Let’s Encrypt email</span><input type="email" name="acme_email" maxlength="254" value="<?= esc((string) ($user['email'] ?? ''), 'attr') ?>" required <?= $dnsSsl['ssl_ready'] ? '' : 'disabled' ?>></label>
        <label class="checkbox-row"><input type="checkbox" name="verify_renewal" value="1" <?= $dnsSsl['ssl_ready'] ? '' : 'disabled' ?>> <span>Also run a targeted renewal dry run after setup.</span></label>
        <label class="checkbox-row"><input type="checkbox" name="confirm_ssl_configuration" value="1" required <?= $dnsSsl['ssl_ready'] ? '' : 'disabled' ?>> <span>I confirm the Certbot setup, certificate issuance/renewal, and origin TLS check.</span></label>
        <div class="form-actions"><button class="button button-primary" type="submit" <?= $dnsSsl['ssl_ready'] ? '' : 'disabled' ?>>Configure or renew SSL</button></div>
    </form>
</section>

<section class="panel preflight-panel" data-server-tab-panel="dns" aria-labelledby="server-dns-title">
    <div class="panel-heading"><h2 id="server-dns-title">DNS</h2><span class="badge <?= $dnsSsl['ready'] ? 'badge-success' : 'badge-warning' ?>"><?= $dnsSsl['ready'] ? 'Ready' : 'Review setup' ?></span></div>
    <h3>Optional: synchronize Cloudflare A/AAAA records</h3>
    <p>This is only for a primary domain that should have direct A/AAAA records. Do not use this operation when the public name is already a CNAME to the origin name. Unknown records, including CNAME records, are never overwritten.</p>

    <?php if (is_array($dnsSsl['account'] ?? null) || is_array($dnsSsl['zone'] ?? null)): ?>
        <dl class="detail-list">
            <div><dt>Cloudflare account</dt><dd><?= esc($dnsSsl['account']['name'] ?? '—') ?></dd></div>
            <div><dt>Matched zone</dt><dd><?= esc($dnsSsl['zone']['name'] ?? 'None') ?></dd></div>
            <div><dt>Record mode</dt><dd><?= $dnsSsl['proxy_allowed'] ? 'DNS only or proxied can be selected' : 'DNS only is required' ?></dd></div>
        </dl>
    <?php endif ?>

    <?php if ($dnsSsl['desired_records'] !== []): ?>
        <div class="table-scroll"><table>
            <thead><tr><th>Type</th><th>Name</th><th>Expected content</th><th>TTL</th></tr></thead>
            <tbody><?php foreach ($dnsSsl['desired_records'] as $record): ?><tr>
                <td><?= esc($record['type']) ?></td><td><?= esc($record['name']) ?></td>
                <td class="fingerprint-value"><?= esc($record['content']) ?></td><td>Automatic</td>
            </tr><?php endforeach ?></tbody>
        </table></div>
    <?php endif ?>

    <?php if ($dnsSsl['blockers'] !== []): ?>
        <div class="alert alert-error"><strong>DNS operation is blocked:</strong><ul>
            <?php foreach ($dnsSsl['blockers'] as $blocker): ?><li><?= esc($blocker) ?></li><?php endforeach ?>
        </ul></div>
    <?php endif ?>
    <?php $dnsWarnings = is_array($dnsSsl['warnings'] ?? null) ? $dnsSsl['warnings'] : []; ?>
    <?php if ($dnsWarnings !== [] || (! $dnsSsl['proxy_allowed'] && ! empty($dnsSsl['proxy_reason'])) || is_array($dnsSsl['latest_operation'] ?? null)): ?>
        <div class="dns-guidance-stack">
            <?php foreach ($dnsWarnings as $warning): ?>
                <div class="info-box"><?= esc($warning) ?></div>
            <?php endforeach ?>
            <?php if (! $dnsSsl['proxy_allowed'] && ! empty($dnsSsl['proxy_reason'])): ?>
                <div class="info-box"><?= esc($dnsSsl['proxy_reason']) ?></div>
            <?php endif ?>
            <?php if (is_array($dnsSsl['latest_operation'] ?? null)): ?>
                <div class="info-box">Latest DNS operation: <strong><?= esc($dnsSsl['latest_operation']['status']) ?></strong>
                    · propagation <?= esc($dnsSsl['latest_operation']['propagation_status']) ?>
                    <?php if ($dnsSsl['latest_operation']['job_id'] !== null): ?>· <a href="<?= esc(site_url('jobs/' . $dnsSsl['latest_operation']['job_id']), 'attr') ?>">Open job</a><?php endif ?>
                </div>
            <?php endif ?>
        </div>
    <?php endif ?>

    <form action="<?= esc(site_url('servers/' . $server['id'] . '/dns/configure'), 'attr') ?>" method="post" class="form-stack">
        <?= csrf_field() ?>
        <label class="checkbox-row">
            <input type="checkbox" name="proxied" value="1" <?= $dnsSsl['proxy_allowed'] ? '' : 'disabled' ?>>
            <span>Proxy HTTP/HTTPS through Cloudflare. Node hostnames with Wings/SFTP are forced to DNS only.</span>
        </label>
        <label class="checkbox-row">
            <input type="checkbox" name="verify_renewal" value="1" <?= $dnsSsl['ssl_ready'] ? '' : 'disabled' ?>>
            <span>Run a targeted <code>certbot renew --cert-name … --dry-run</code> after DNS propagation.</span>
        </label>
        <label class="checkbox-row">
            <input type="checkbox" name="confirm_dns" value="1" required <?= $dnsSsl['ready'] ? '' : 'disabled' ?>>
            <span>I confirm creation/synchronization of the record plan above and removal of obsolete records clearly owned by the manager for this server.</span>
        </label>
        <div class="form-actions"><button class="button button-primary" type="submit" <?= $dnsSsl['ready'] ? '' : 'disabled' ?>>Synchronize A/AAAA</button></div>
    </form>
</section>

<section class="panel preflight-panel" data-server-tab-panel="ssl" aria-labelledby="server-certificates">
    <h3 id="server-certificates">Observed certificates</h3>
    <?php if ($dnsSsl['certificates'] === []): ?><p class="muted">No certificate status has been saved yet.</p><?php else: ?>
        <div class="table-scroll"><table><thead><tr><th>Component</th><th>Provider</th><th>Status</th><th>Expires</th><th>Auto-renew</th></tr></thead><tbody>
        <?php foreach ($dnsSsl['certificates'] as $certificate): ?><tr>
            <td><?= esc($certificate['component']) ?></td><td><?= esc($certificate['provider']) ?></td>
            <td><?= esc($certificate['status']) ?></td><td><?= esc($certificate['expiry']) ?></td>
            <td><?= $certificate['auto_renew'] ? esc((string) $certificate['renewal_mechanism']) : 'No' ?></td>
        </tr><?php endforeach ?>
        </tbody></table></div>
    <?php endif ?>
</section>

<section class="panel table-panel" data-server-tab-panel="jobs" aria-labelledby="tab-jobs">
    <div class="panel-heading panel-table-heading"><h2>Jobs on this server</h2><span class="badge badge-neutral"><?= esc((string) count($serverJobs)) ?></span></div>
    <?php if ($serverJobs === []): ?>
        <p class="empty-state">No jobs have been created on this server.</p>
    <?php else: ?>
        <div class="table-scroll"><table>
            <thead><tr><th>Job</th><th>Type</th><th>Status</th><th>Progress</th><th>Created</th></tr></thead>
            <tbody><?php foreach ($serverJobs as $job): ?><tr>
                <td><a href="<?= esc(site_url('jobs/' . $job['id']), 'attr') ?>">#<?= esc((string) $job['id']) ?></a></td>
                <td><?= esc($job['type']) ?></td>
                <td><span class="badge <?= esc($jobBadgeClass($job['status']), 'attr') ?>"><?= esc($job['status']) ?></span></td>
                <td><?= esc(number_format($job['progress_percent'])) ?>%</td>
                <td><?= esc($job['created_at']) ?></td>
            </tr><?php endforeach ?></tbody>
        </table></div>
    <?php endif ?>
</section>

<section class="panel console-handoff" data-server-tab-panel="console" aria-labelledby="tab-console">
    <div class="panel-heading"><h2>Job console</h2><span class="badge badge-neutral">Read-only view</span></div>
    <p>Command output, steps, and real-time progress are available on each job. The console cannot be used to send arbitrary SSH commands.</p>
    <?php if ($serverJobs === []): ?>
        <p class="muted">No console sessions are available.</p>
    <?php else: ?>
        <div class="console-job-grid">
            <?php foreach (array_slice($serverJobs, 0, 8) as $job): ?>
                <a class="action-panel" href="<?= esc(site_url('jobs/' . $job['id']), 'attr') ?>"><span class="action-icon">#<?= esc((string) $job['id']) ?></span><span><strong><?= esc($job['type']) ?></strong><small><?= esc($job['status']) ?> · <?= esc($job['created_at']) ?></small></span><span aria-hidden="true">→</span></a>
            <?php endforeach ?>
        </div>
    <?php endif ?>
</section>

<?php if ($server['notes']): ?><section class="panel notes-panel" data-server-tab-panel="settings"><h2>Notes</h2><p><?= nl2br(esc($server['notes'])) ?></p></section><?php endif ?>

<section class="panel danger-zone" data-server-tab-panel="settings" aria-labelledby="delete-server-title">
    <div><h2 id="delete-server-title">Delete server</h2><p>This operation deletes the local server record and its associated history. It does not uninstall anything remotely.</p></div>
    <form action="<?= esc(site_url('servers/' . $server['id'] . '/delete'), 'attr') ?>" method="post" class="danger-confirm-form">
        <?= csrf_field() ?>
        <label><span>Type <strong><?= esc($server['name']) ?></strong> to confirm</span><input type="text" name="confirmation_name" required autocomplete="off"></label>
        <button class="button button-danger" type="submit">Delete server</button>
    </form>
</section>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="<?= esc(base_url('assets/server-tabs.js'), 'attr') ?>" defer></script>
<?= $this->endSection() ?>
