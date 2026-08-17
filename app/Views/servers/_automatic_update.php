<?php

declare(strict_types=1);

/** @var array<string, mixed> $policy */
/** @var array<string, mixed> $server */
$component = (string) $policy['component'];
$label = $component === 'panel' ? 'Panel' : 'Wings';
?>
<details class="component-auto-update">
    <summary>Automatic <?= esc($label) ?> updates · <?= $policy['enabled'] ? 'on' : 'off' ?></summary>
    <p class="muted">Runs only when a newer published version exists. The time is interpreted in the selected IANA timezone and stored as UTC with DST handling.</p>
    <?php if ($policy['next_local'] !== null): ?>
        <div class="info-box">Next scheduled run: <strong><?= esc($policy['next_local']) ?></strong> · <?= esc($policy['next_at']) ?> UTC</div>
    <?php endif ?>
    <form action="<?= esc(site_url('servers/' . $server['id'] . '/components/' . $component . '/auto-update'), 'attr') ?>" method="post" class="form-stack">
        <?= csrf_field() ?>
        <label class="checkbox-row">
            <input type="checkbox" name="auto_update" value="1" <?= $policy['enabled'] ? 'checked' : '' ?>>
            <span>Enable automatic <?= esc($label) ?> updates for this server.</span>
        </label>
        <div class="form-grid">
            <label>
                <span>Local time</span>
                <input type="time" name="auto_update_time" value="<?= esc($policy['time'], 'attr') ?>" required>
            </label>
            <label>
                <span>IANA timezone</span>
                <input type="text" name="auto_update_timezone" value="<?= esc($policy['timezone'], 'attr') ?>" maxlength="64" pattern="[A-Za-z0-9_+./-]{1,64}" list="automatic-update-timezones" required>
            </label>
        </div>
        <div class="form-actions"><button class="button button-ghost button-small" type="submit">Save automatic updates</button></div>
    </form>
</details>
