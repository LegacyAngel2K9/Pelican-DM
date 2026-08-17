<?php

declare(strict_types=1);

use App\Services\DashboardService;

$healthLabels = [
    'healthy' => 'Online',
    'warning' => 'Warning',
    'critical'=> 'Offline',
    'unknown' => 'Not checked',
];
$badgeClass = static fn (string $status): string => match ($status) {
    'healthy', 'installed', 'completed' => 'badge-success',
    'warning', 'update_available', 'retrying', 'scheduled' => 'badge-warning',
    'critical', 'failed' => 'badge-error',
    default => 'badge-neutral',
};
$componentLabel = static fn (string $component): string => $component === 'panel' ? 'Panel' : 'Wings';
$componentStatus = static function (?array $component): string {
    if (! is_array($component)) {
        return 'Not observed';
    }
    if (($component['status'] ?? null) === 'update_available') {
        return 'Update available';
    }
    if ((bool) ($component['installed'] ?? false)) {
        return 'Latest / installed';
    }

    return match ($component['status'] ?? null) {
        'incomplete', 'manual_review_required' => 'Requires review',
        'not_installed' => 'Not installed',
        default => 'Not observed',
    };
};
$memoryValue = $server['allocation_managed']
    ? DashboardService::formatCapacity($server['memory_allocated_bytes']) . ' / ' . DashboardService::formatCapacity($server['memory_total_bytes'])
    : DashboardService::formatCapacity($server['memory_used_bytes']) . ' / ' . DashboardService::formatCapacity($server['memory_total_bytes']);
$diskValue = $server['allocation_managed']
    ? DashboardService::formatCapacity($server['disk_allocated_bytes']) . ' / ' . DashboardService::formatCapacity($server['disk_total_bytes'])
    : DashboardService::formatCapacity($server['disk_used_bytes']) . ' / ' . DashboardService::formatCapacity($server['disk_total_bytes']);
?>
<article class="panel operations-server-card<?= $server['has_update'] ? ' operations-server-card-update' : '' ?>">
    <header class="operations-server-heading">
        <div>
            <span class="eyebrow"><?= esc($server['deployment_role_label']) ?></span>
            <h2><a href="<?= esc(site_url('servers/' . $server['id']), 'attr') ?>"><?= esc($server['name']) ?></a></h2>
        </div>
        <span class="badge <?= esc($badgeClass($server['overall_health']), 'attr') ?>">
            <span class="health-indicator health-indicator-<?= esc($server['overall_health'], 'attr') ?>" aria-hidden="true"></span>
            <?= esc($healthLabels[$server['overall_health']] ?? 'Not checked') ?>
        </span>
    </header>

    <p class="server-identity">
        <strong><?= esc($server['domain'] ?? $server['host']) ?></strong>
        <span><?= esc($server['detected_os'] ? trim($server['detected_os'] . ' ' . ($server['detected_os_version'] ?? '')) : 'OS awaiting preflight') ?></span>
    </p>

    <?php if ($server['components'] !== []): ?>
        <div class="component-status-grid">
            <?php foreach ($server['components'] as $componentName => $component): ?>
                <div>
                    <span><?= esc($componentLabel($componentName)) ?></span>
                    <strong><?= esc(is_array($component) ? ($component['installed_version'] ?? 'Unknown version') : '—') ?></strong>
                    <small class="status-text status-text-<?= esc(is_array($component) ? (string) $component['status'] : 'unknown', 'attr') ?>"><?= esc($componentStatus($component)) ?></small>
                </div>
            <?php endforeach ?>
        </div>
    <?php else: ?>
        <div class="compact-notice">Select a server role before starting the component workflow.</div>
    <?php endif ?>

    <dl class="server-signal-list">
        <div><dt>RAM</dt><dd><?= esc($memoryValue) ?><small><?= $server['allocation_managed'] ? 'allocatable · managed automatically' : 'used · latest observation' ?></small></dd></div>
        <div><dt>Disk</dt><dd><?= esc($diskValue) ?><small><?= $server['allocation_managed'] ? 'allocatable · managed automatically' : 'used · latest observation' ?></small></dd></div>
        <?php if (in_array($server['deployment_role'], ['node', 'panel_node'], true)): ?>
            <div><dt>Docker</dt><dd><span class="badge <?= esc($badgeClass($server['docker_health']), 'attr') ?>"><?= esc($server['docker_service_status']) ?></span></dd></div>
            <div><dt>Wings</dt><dd><span class="badge <?= esc($badgeClass($server['wings_health']), 'attr') ?>"><?= esc($healthLabels[$server['wings_health']] ?? 'Not checked') ?></span></dd></div>
        <?php endif ?>
        <div><dt>SSL</dt><dd><span class="badge <?= esc($badgeClass($server['ssl_health']), 'attr') ?>"><?= esc($server['ssl_health']) ?></span></dd></div>
    </dl>

    <footer class="operations-server-footer">
        <small>Last observed: <?= esc($server['observed_at'] ?? 'never') ?></small>
        <a class="button button-ghost button-small" href="<?= esc(site_url('servers/' . $server['id']), 'attr') ?>">Manage</a>
    </footer>
</article>
