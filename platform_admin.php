<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/platform.php';

$admin = require_platform_admin();

$createdOrg = null;
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'create_organization') {
        $orgName = trim($_POST['org_name'] ?? '');
        $adminName = trim($_POST['admin_name'] ?? '');
        $adminEmail = trim($_POST['admin_email'] ?? '');

        if ($orgName === '' || $adminName === '' || $adminEmail === '') {
            $error = t('platform.create.error.required');
        } elseif (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
            $error = t('platform.create.error.invalid_email');
        } else {
            try {
                $createdOrg = platform_create_organization($orgName, $adminName, $adminEmail, [
                    'aqap2210_enabled' => !empty($_POST['aqap2210_enabled']),
                    'fai_enabled' => !empty($_POST['fai_enabled']),
                    'delivery_tracking_enabled' => !empty($_POST['delivery_tracking_enabled']),
                ]);
            } catch (PlatformDuplicateEmailException $e) {
                $error = t('platform.create.error.duplicate_email');
            }
        }
    } elseif ($action === 'toggle_active') {
        $orgId = (int) ($_POST['organization_id'] ?? 0);
        $newActive = ($_POST['new_active'] ?? '') === '1';
        platform_set_organization_active($orgId, $newActive);
        header('Location: platform_admin.php');
        exit;
    }
}

$organizations = platform_list_organizations();

render_header(t('platform.dashboard.title'), true);
?>
<h1><?= h(t('platform.dashboard.title')) ?></h1>
<p class="muted">
    <?= h(t('platform.dashboard.logged_in_as', ['name' => $admin['email']])) ?>
    &middot; <a href="platform_logout.php"><?= h(t('nav.logout')) ?></a>
</p>

<?php if ($createdOrg): ?>
    <div class="alert alert-success">
        <p><strong><?= h(t('platform.create.success', ['org' => $createdOrg['organization_name']])) ?></strong></p>
        <p>
            <?= h(t('platform.create.temp_password_label')) ?>:
            <code><?= h($createdOrg['admin_email']) ?> / <?= h($createdOrg['temp_password']) ?></code>
        </p>
        <p class="muted"><?= h(t('platform.create.temp_password_hint')) ?></p>
    </div>
<?php endif; ?>
<?php if ($error): ?>
    <p class="alert alert-danger"><?= h($error) ?></p>
<?php endif; ?>

<div class="card">
    <p class="form-section-label"><?= h(t('platform.create.heading')) ?></p>
    <form method="post" class="inline-grid-form" style="max-width:680px;">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create_organization">
        <label><?= h(t('platform.create.org_name')) ?>
            <input type="text" name="org_name" required>
        </label>
        <label><?= h(t('platform.create.admin_name')) ?>
            <input type="text" name="admin_name" required>
        </label>
        <label><?= h(t('platform.create.admin_email')) ?>
            <input type="email" name="admin_email" required>
        </label>
        <label style="display:flex; align-items:center; gap:6px; font-weight:400; margin-bottom:0;">
            <input type="checkbox" name="aqap2210_enabled" value="1" style="width:auto;">
            <?= h(t('platform.create.flag_aqap2210')) ?>
        </label>
        <label style="display:flex; align-items:center; gap:6px; font-weight:400; margin-bottom:0;">
            <input type="checkbox" name="fai_enabled" value="1" style="width:auto;">
            <?= h(t('platform.create.flag_fai')) ?>
        </label>
        <label style="display:flex; align-items:center; gap:6px; font-weight:400; margin-bottom:0;">
            <input type="checkbox" name="delivery_tracking_enabled" value="1" style="width:auto;">
            <?= h(t('platform.create.flag_delivery')) ?>
        </label>
        <button type="submit" class="button" style="align-self:center;"><?= h(t('platform.create.submit')) ?></button>
    </form>
</div>

<div class="card">
    <p class="form-section-label"><?= h(t('platform.list.heading')) ?></p>
    <table class="doc-table">
        <thead>
        <tr>
            <th><?= h(t('platform.list.col_name')) ?></th>
            <th><?= h(t('platform.list.col_created')) ?></th>
            <th><?= h(t('platform.list.col_users')) ?></th>
            <th><?= h(t('platform.list.col_status')) ?></th>
            <th></th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($organizations as $org): ?>
            <tr>
                <td><?= h($org['name']) ?></td>
                <td><?= format_date($org['created_at']) ?></td>
                <td><?= (int) $org['users_count'] ?></td>
                <td>
                    <span class="badge <?= $org['active'] ? 'badge-success' : 'badge-neutral' ?>">
                        <?= $org['active'] ? h(t('platform.list.status_active')) : h(t('platform.list.status_inactive')) ?>
                    </span>
                </td>
                <td>
                    <form method="post" class="inline-form" onsubmit="return confirm('<?= $org['active'] ? h(t('platform.list.confirm_deactivate')) : h(t('platform.list.confirm_activate')) ?>');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="toggle_active">
                        <input type="hidden" name="organization_id" value="<?= (int) $org['id'] ?>">
                        <input type="hidden" name="new_active" value="<?= $org['active'] ? '0' : '1' ?>">
                        <button type="submit" class="button-small <?= $org['active'] ? 'button-danger' : 'button-secondary' ?>">
                            <?= $org['active'] ? h(t('platform.list.deactivate')) : h(t('platform.list.activate')) ?>
                        </button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php render_footer(); ?>
