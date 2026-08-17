<?php

declare(strict_types=1);

$title = 'Release monitor – Pelican Deployment Manager';
?>
<?= $this->extend('layouts/app') ?>
<?= $this->section('content') ?>
<section class="page-heading">
    <div>
        <span class="eyebrow">Administrator / Releases</span>
        <h1>Release monitor</h1>
        <p>The newest publication wins. Alpha, beta, and RC releases are included; drafts are ignored.</p>
    </div>
    <div class="form-actions">
        <form action="<?= esc(site_url('admin/releases/check'), 'attr') ?>" method="post">
            <?= csrf_field() ?>
            <button class="button button-primary" type="submit">Check releases now</button>
        </form>
        <a class="button button-ghost" href="<?= esc(site_url('admin'), 'attr') ?>">Administration</a>
    </div>
</section>

<section class="release-strip panel" aria-label="Automatic release check">
    <div>
        <strong>Automatic check</strong>
        <span class="badge <?= $releaseSchedule['due'] ? 'badge-warning' : 'badge-success' ?>">
            <?= $releaseSchedule['due'] ? 'Ready to run' : 'Run today' ?>
        </span>
        <small>Daily at 00:00 · <?= esc($releaseSchedule['timezone']) ?></small>
    </div>
    <small>
        <?php if ($releaseSchedule['due']): ?>
            Due since <?= esc($releaseSchedule['due_since_local']) ?> · the worker will run it shortly
        <?php else: ?>
            Next check <?= esc($releaseSchedule['next_local']) ?>
        <?php endif ?>
        <?php if ($releaseSchedule['last_scheduled_at'] !== null): ?>
            · last automatic run <?= esc($releaseSchedule['last_scheduled_at']) ?> UTC
        <?php endif ?>
    </small>
</section>

<section class="content-grid">
    <?php foreach (['panel' => 'Pelican Panel', 'wings' => 'Pelican Wings'] as $component => $label): ?>
        <?php $release = $latest[$component] ?? null; ?>
        <article class="panel release-card">
            <div class="panel-heading">
                <h2><?= esc($label) ?></h2>
                <?php if (is_array($release) && $release['is_prerelease']): ?><span class="badge badge-warning">Prerelease</span><?php endif ?>
            </div>
            <?php if (is_array($release)): ?>
                <strong class="release-version"><?= esc($release['tag']) ?></strong>
                <dl class="detail-list">
                    <div><dt>Published</dt><dd><?= esc($release['published_at']) ?> UTC</dd></div>
                    <div><dt>Last checked</dt><dd><?= esc($release['checked_at']) ?> UTC</dd></div>
                </dl>
                <a class="button button-ghost button-small" href="<?= esc($release['html_url'], 'attr') ?>" target="_blank" rel="noopener noreferrer">Open on GitHub</a>
            <?php else: ?>
                <p class="muted">No release has been retrieved yet.</p>
            <?php endif ?>
        </article>
    <?php endforeach ?>
</section>

<section class="vault-section">
    <div class="section-heading">
        <div><h2>Check history</h2><p>ETags are stored internally but never shown in the interface.</p></div>
        <code>php spark pelican:check-releases</code>
    </div>

    <?php if ($recentChecks === []): ?>
        <div class="empty-state">No release checks have been run.</div>
    <?php else: ?>
        <div class="panel table-panel"><div class="table-scroll"><table>
            <thead><tr><th>Time</th><th>Component</th><th>Status</th><th>HTTP</th><th>Releases</th><th>Rate limit</th><th>Retry</th><th>Error</th></tr></thead>
            <tbody>
            <?php foreach ($recentChecks as $check): ?>
                <?php
                $badgeClass = match ($check['status']) {
                    'success', 'not_modified' => 'badge-success',
                    'failed', 'rate_limited' => 'badge-error',
                    default => 'badge-warning',
                };
                ?>
                <tr>
                    <td><?= esc($check['checked_at']) ?></td>
                    <td><?= esc($check['component']) ?></td>
                    <td><span class="badge <?= esc($badgeClass, 'attr') ?>"><?= esc($check['status']) ?></span></td>
                    <td><?= esc($check['http_status'] === null ? '—' : (string) $check['http_status']) ?></td>
                    <td><?= esc((string) $check['release_count']) ?></td>
                    <td><?= esc($check['rate_limit_remaining'] === null ? '—' : (string) $check['rate_limit_remaining']) ?></td>
                    <td><?= esc($check['retry_after_at'] ?? '—') ?></td>
                    <td><?= esc($check['error_message'] ?? '—') ?></td>
                </tr>
            <?php endforeach ?>
            </tbody>
        </table></div></div>
    <?php endif ?>
</section>
<?= $this->endSection() ?>
