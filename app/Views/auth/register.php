<?php
$safeInput = session()->getFlashdata('safe_input');
$safeInput = is_array($safeInput) ? $safeInput : [];
$errors = session()->getFlashdata('errors');
$errors = is_array($errors) ? $errors : [];
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>
<section class="auth-wrap auth-wrap-compact">
    <div class="auth-copy">
        <span class="eyebrow">Secure account setup</span>
        <h1>Start with a secure foundation.</h1>
        <p>Your account gives you one place to connect servers, monitor their health, and manage Pelican Panel and Wings. Passwords are protected with Argon2id.</p>
    </div>

    <div class="panel auth-panel">
        <h2>Create an account</h2>
        <p class="muted">Choose a unique password with at least 12 characters.</p>

        <?php if ($errors !== []): ?>
            <div class="alert alert-error" role="alert">
                <ul>
                    <?php foreach ($errors as $error): ?>
                        <li><?= esc((string) $error) ?></li>
                    <?php endforeach ?>
                </ul>
            </div>
        <?php endif ?>

        <form action="<?= esc(site_url('register'), 'attr') ?>" method="post" class="form-stack">
            <?= csrf_field() ?>
            <label>
                <span>Name</span>
                <input type="text" name="display_name" minlength="2" maxlength="120" autocomplete="name" value="<?= esc((string) ($safeInput['display_name'] ?? ''), 'attr') ?>" required autofocus>
            </label>
            <label>
                <span>Email address</span>
                <input type="email" name="email" maxlength="254" autocomplete="email" value="<?= esc((string) ($safeInput['email'] ?? ''), 'attr') ?>" required>
            </label>
            <label>
                <span>Password</span>
                <input type="password" name="password" minlength="12" maxlength="4096" autocomplete="new-password" required>
            </label>
            <label>
                <span>Confirm password</span>
                <input type="password" name="password_confirm" minlength="12" maxlength="4096" autocomplete="new-password" required>
            </label>
            <button class="button button-primary" type="submit">Create account</button>
        </form>

        <p class="auth-switch">Already have an account? <a href="<?= esc(site_url('login'), 'attr') ?>">Sign in</a></p>
    </div>
</section>
<?= $this->endSection() ?>
