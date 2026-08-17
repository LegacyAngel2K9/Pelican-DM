<?php

declare(strict_types=1);

$session = session();
$currentUser = isset($user) && is_array($user) ? $user : null;
$cssPath = FCPATH . 'assets/app.css';
$cssModifiedAt = is_file($cssPath) ? filemtime($cssPath) : false;
$cssVersion = $cssModifiedAt === false ? '1' : (string) $cssModifiedAt;
$logoPath = FCPATH . 'assets/pelican-logo.png';
$logoModifiedAt = is_file($logoPath) ? filemtime($logoPath) : false;
$logoVersion = $logoModifiedAt === false ? '1' : (string) $logoModifiedAt;
$logoUrl = base_url('assets/pelican-logo.png') . '?v=' . $logoVersion;
$footerClockPath = FCPATH . 'assets/footer-clock.js';
$footerClockModifiedAt = is_file($footerClockPath) ? filemtime($footerClockPath) : false;
$footerClockVersion = $footerClockModifiedAt === false ? '1' : (string) $footerClockModifiedAt;
$footerNow = new DateTimeImmutable('now', new DateTimeZone('Europe/Oslo'));
$currentPath = trim(service('uri')->getPath(), '/');
$isCurrent = static function (string $path) use ($currentPath): bool {
    return $currentPath === $path || ($path !== 'dashboard' && str_starts_with($currentPath, $path . '/'));
};
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="dark">
    <title><?= esc($title ?? 'Pelican Deployment Manager') ?></title>
    <link rel="icon" type="image/png" href="<?= esc($logoUrl, 'attr') ?>">
    <link rel="apple-touch-icon" href="<?= esc($logoUrl, 'attr') ?>">
    <link rel="stylesheet" href="<?= esc(base_url('assets/app.css') . '?v=' . $cssVersion, 'attr') ?>">
</head>
<body>
<a class="skip-link" href="#main-content">Skip to main content</a>
<div class="app-shell">
    <header class="topbar">
        <a class="brand" href="<?= esc(site_url('/'), 'attr') ?>" aria-label="Pelican Deployment Manager">
            <img class="brand-mark" src="<?= esc($logoUrl, 'attr') ?>" alt="" width="42" height="42" aria-hidden="true">
            <span>
                <strong>Pelican</strong>
                <small>Deployment Manager</small>
            </span>
        </a>

        <?php if ($currentUser !== null): ?>
            <nav class="topnav" aria-label="Main navigation">
                <a href="<?= esc(site_url('dashboard'), 'attr') ?>"<?= $isCurrent('dashboard') ? ' aria-current="page"' : '' ?>>Dashboard</a>
                <a href="<?= esc(site_url('servers'), 'attr') ?>"<?= $isCurrent('servers') ? ' aria-current="page"' : '' ?>>Servers</a>
                <a href="<?= esc(site_url('jobs'), 'attr') ?>"<?= $isCurrent('jobs') ? ' aria-current="page"' : '' ?>>Jobs</a>
                <a href="<?= esc(site_url('credentials'), 'attr') ?>"<?= $isCurrent('credentials') ? ' aria-current="page"' : '' ?>>Credentials</a>
                <?php if (in_array('administrator', $currentUser['roles'] ?? [], true)): ?>
                    <a href="<?= esc(site_url('admin'), 'attr') ?>"<?= $isCurrent('admin') ? ' aria-current="page"' : '' ?>>Administration</a>
                <?php endif ?>
                <form action="<?= esc(site_url('logout'), 'attr') ?>" method="post">
                    <?= csrf_field() ?>
                    <button class="button button-ghost button-small" type="submit">Sign out</button>
                </form>
            </nav>
        <?php endif ?>
    </header>

    <main class="page" id="main-content" tabindex="-1">
        <?php if ($message = $session->getFlashdata('success')): ?>
            <div class="alert alert-success" role="status"><?= esc((string) $message) ?></div>
        <?php endif ?>
        <?php if ($message = $session->getFlashdata('error')): ?>
            <div class="alert alert-error" role="alert"><?= esc((string) $message) ?></div>
        <?php endif ?>

        <?= $this->renderSection('content') ?>
    </main>

    <footer class="site-footer">
        <div class="site-footer-inner">
            <div class="site-footer-left">Made with <span class="footer-heart" role="img" aria-label="love">♥</span> for Pelican <span class="footer-version">(v1.0.0.0)</span></div>
            <div class="site-footer-center">Copyright &copy; 2026 - <span data-current-year><?= esc($footerNow->format('Y')) ?></span> <a href="https://angel.legacyhosting.xyz/" target="_blank" rel="noopener noreferrer">Angel Knutsen Aune</a></div>
            <time class="site-footer-clock" data-oslo-clock datetime="<?= esc($footerNow->format(DATE_ATOM), 'attr') ?>"><?= esc($footerNow->format('H:i:s d/m/Y')) ?></time>
        </div>
    </footer>
</div>
<script src="<?= esc(base_url('assets/footer-clock.js') . '?v=' . $footerClockVersion, 'attr') ?>" defer></script>
<?= $this->renderSection('scripts') ?>
</body>
</html>
