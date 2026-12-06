<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/platform.php';

$db = get_db();
$adminCount = (int) $db->query('SELECT COUNT(*) AS c FROM platform_admins')->fetch()['c'];

if ($adminCount > 0) {
    render_header('Platform-opsætning', true);
    echo '<div class="card login-card"><p>Der findes allerede en platform-administrator. Af sikkerhedshensyn kan denne side ikke bruges igen.</p>';
    echo '<p><strong>Slet platform_setup.php fra serveren nu.</strong></p></div>';
    render_footer();
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $name = trim($_POST['name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($name === '' || $email === '' || strlen($password) < 8) {
        $error = 'Udfyld navn og e-mail, og vælg en adgangskode på mindst 8 tegn.';
    } else {
        try {
            $stmt = $db->prepare('INSERT INTO platform_admins (name, email, password_hash) VALUES (?, ?, ?)');
            $stmt->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);

            render_header('Platform-opsætning', true);
            echo '<div class="card login-card"><p>Platform-administratoren er oprettet.</p>';
            echo '<p><strong>Slet platform_setup.php fra serveren nu, af sikkerhedshensyn.</strong></p>';
            echo '<p><a href="platform_login.php">Gå til platform-login</a></p></div>';
            render_footer();
            exit;
        } catch (\PDOException $e) {
            $error = 'Der opstod en fejl under oprettelsen. Prøv igen.';
        }
    }
}

render_header('Platform-opsætning', true);
?>
<div class="card login-card">
    <h1>Opret platform-administrator</h1>
    <p class="muted">Dette er den første og eneste gang, du kan oprette denne konto her. Slet filen bagefter.</p>
    <?php if ($error): ?>
        <p class="alert alert-danger"><?= h($error) ?></p>
    <?php endif; ?>
    <form method="post">
    <?= csrf_field() ?>
        <label>Dit navn
            <input type="text" name="name" required>
        </label>
        <label>E-mail
            <input type="email" name="email" required>
        </label>
        <label>Adgangskode (min. 8 tegn)
            <input type="password" name="password" required minlength="8">
        </label>
        <button type="submit">Opret</button>
    </form>
</div>
<?php render_footer(); ?>
