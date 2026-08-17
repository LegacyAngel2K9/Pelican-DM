<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Access denied</title>
    <link rel="stylesheet" href="<?= esc(base_url('assets/app.css'), 'attr') ?>">
</head>
<body>
<main class="error-page">
    <div class="panel error-panel">
        <span class="eyebrow">403</span>
        <h1>Access denied</h1>
        <p>You do not have the role required to access this page.</p>
        <a class="button button-primary" href="<?= esc(site_url('dashboard'), 'attr') ?>">Back to dashboard</a>
    </div>
</main>
</body>
</html>
