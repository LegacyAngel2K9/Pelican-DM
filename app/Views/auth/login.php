<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>
<section class="auth-wrap">
    <div class="auth-copy">
        <span class="eyebrow">Pelican infrastructure management</span>
        <h1>One workspace for your Pelican environments.</h1>
        <p>Install, connect, monitor, and update Pelican Panel and Wings from one place. Sensitive credentials stay encrypted, and remote changes only run after explicit confirmation.</p>
        <ul class="feature-list">
            <li>Credentials and API tokens are encrypted at rest</li>
            <li>SSH host keys are verified before a server is trusted</li>
            <li>Updates use verified releases, backups, and automatic rollback where supported</li>
        </ul>
    </div>

    <div class="panel auth-panel">
        <div class="panel-heading">
            <span class="status-dot"></span>
            <span>Pelican Deployment Manager</span>
        </div>
        <h2>Sign in</h2>
        <p class="muted">Use your account to open the control panel.</p>

        <form action="<?= esc(site_url('login'), 'attr') ?>" method="post" class="form-stack">
            <?= csrf_field() ?>
            <label>
                <span>Email address</span>
                <input type="email" name="email" maxlength="254" autocomplete="username" required autofocus>
            </label>
            <label>
                <span>Password</span>
                <input type="password" name="password" maxlength="4096" autocomplete="current-password" required>
            </label>
            <button class="button button-primary" type="submit">Sign in</button>
        </form>

        <p class="auth-switch">New customer? <a href="<?= esc(site_url('register'), 'attr') ?>">Create an account</a></p>
    </div>
</section>
<?= $this->endSection() ?>
