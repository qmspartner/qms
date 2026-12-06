<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/platform.php';

if (platform_current_admin()) {
    header('Location: platform_admin.php');
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    if ($email === '' || $password === '') {
        $error = t('login.error.empty');
    } elseif (is_login_locked($email, $_SERVER['REMOTE_ADDR'] ?? '', 'platform_login')) {
        $error = t('login.error.locked');
    } elseif (attempt_platform_login($email, $password)) {
        header('Location: platform_admin.php');
        exit;
    } else {
        $error = t('login.error.invalid');
    }
}

render_header(t('platform.login.title'), true);
?>
<div class="card login-card">
    <h1><?= h(t('platform.login.title')) ?></h1>
    <?php if ($error): ?>
        <p class="alert alert-danger"><?= h($error) ?></p>
    <?php endif; ?>
    <form method="post">
    <?= csrf_field() ?>
        <label><?= h(t('login.email')) ?>
            <input type="email" name="email" required autofocus>
        </label>
        <label><?= h(t('login.password')) ?>
            <input type="password" name="password" required>
        </label>
        <button type="submit"><?= h(t('login.submit')) ?></button>
    </form>
</div>
<?php render_footer(); ?>
