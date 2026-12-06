<?php

// Platform-administration (besluttet 2026-12-06, se CLAUDE.md/memory):
// indtil nu kunne en ny kundeorganisation kun oprettes via setup.php, som er
// en engangs-bootstrap der låser sig selv, så snart der findes ÉN bruger i
// HELE systemet (ikke pr. organisation) — der var reelt ingen gentagelig vej
// til at oprette kunde nr. 2. Dette modul er et helt selvstændigt lag OVEN
// PÅ organisations-/brugermodellen, ikke en del af den almindelige
// rolle-/rettighedsmodel (se CLAUDE.md's "Rettighedsmodel"-afsnit) — en
// platform-administrator har intet med nogen organisations users-tabel at
// gøre og er ikke en 'admin'-rolle i role_permissions-forstand. Sessionen
// bruger derfor sin egen nøgle ($_SESSION['platform_admin']), adskilt fra
// den almindelige $_SESSION['user'], så de to aldrig kan forveksles af
// require_login()/require_role() m.fl.
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/functions.php';

function platform_current_admin(): ?array {
    return $_SESSION['platform_admin'] ?? null;
}

function require_platform_admin(): array {
    $admin = platform_current_admin();
    if (!$admin) {
        header('Location: platform_login.php');
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
    }
    return $admin;
}

// Genbruger bevidst samme bremse-mekanisme (login_attempts-tabellen) som
// almindeligt login og adgangskode-nulstilling, under sit eget 'action' —
// se is_login_locked()/record_failed_login()/clear_login_attempts() i
// includes/auth.php.
function attempt_platform_login(string $email, string $password): bool {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    if (is_login_locked($email, $ip, 'platform_login')) {
        return false;
    }

    $db = get_db();
    $stmt = $db->prepare('SELECT * FROM platform_admins WHERE email = ?');
    $stmt->execute([$email]);
    $admin = $stmt->fetch();

    if ($admin && password_verify($password, $admin['password_hash'])) {
        clear_login_attempts($email, $ip, 'platform_login');
        session_regenerate_id(true);
        $_SESSION['platform_admin'] = ['id' => (int) $admin['id'], 'name' => $admin['name'], 'email' => $admin['email']];
        return true;
    }

    record_failed_login($email, $ip, 'platform_login');
    return false;
}

// Simpel, læsbar engangs-adgangskode (12 hex-tegn, ~48 bit) — kunden bør selv
// sætte sin egen via "Glemt adgangskode" (reset_password.php) efter første
// login, men indtil videre er planen bevidst at du selv giver den videre
// (besluttet 2026-12-06 — kan ændres til et "sæt din egen adgangskode"-link
// senere uden at røre resten af dette modul).
function platform_generate_temp_password(): string {
    return bin2hex(random_bytes(6));
}

final class PlatformDuplicateEmailException extends \RuntimeException {
}

// Opretter en ny kundeorganisation + dens første admin-bruger, og seeder den
// med de samme standardlister/-rettigheder som setup.php altid har gjort for
// organisation 1 (seed_default_lists()/seed_default_permissions(), begge i
// includes/functions.php — uændrede, kaldes nu bare herfra i stedet for kun
// fra setup.php). E-mail er UNIQUE på tværs af HELE users-tabellen (login
// sker på e-mail alene, ikke e-mail+organisation, se attempt_login()) —
// fanges her som en navngiven undtagelse, så den kaldende side kan vise en
// klar fejl i stedet for at lade en rå PDOException boble op.
function platform_create_organization(string $orgName, string $adminName, string $adminEmail, array $featureFlags): array {
    $db = get_db();

    $stmt = $db->prepare('SELECT COUNT(*) FROM users WHERE email = ?');
    $stmt->execute([$adminEmail]);
    if ((int) $stmt->fetchColumn() > 0) {
        throw new PlatformDuplicateEmailException($adminEmail);
    }

    $tempPassword = platform_generate_temp_password();

    $db->beginTransaction();
    try {
        $stmt = $db->prepare('INSERT INTO organizations (name, aqap2210_enabled, fai_enabled, delivery_tracking_enabled) VALUES (?, ?, ?, ?)');
        $stmt->execute([
            $orgName,
            !empty($featureFlags['aqap2210_enabled']) ? 1 : 0,
            !empty($featureFlags['fai_enabled']) ? 1 : 0,
            !empty($featureFlags['delivery_tracking_enabled']) ? 1 : 0,
        ]);
        $orgId = (int) $db->lastInsertId();

        $stmt = $db->prepare('INSERT INTO users (organization_id, name, email, password_hash, role) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$orgId, $adminName, $adminEmail, password_hash($tempPassword, PASSWORD_DEFAULT), 'admin']);

        seed_default_lists($orgId);
        seed_default_permissions($orgId);

        $db->commit();
    } catch (\Throwable $e) {
        $db->rollBack();
        throw $e;
    }

    return [
        'organization_id' => $orgId,
        'organization_name' => $orgName,
        'admin_email' => $adminEmail,
        'temp_password' => $tempPassword,
    ];
}

function platform_list_organizations(): array {
    $db = get_db();
    $stmt = $db->query('
        SELECT o.id, o.name, o.active, o.created_at, COUNT(u.id) AS users_count
        FROM organizations o
        LEFT JOIN users u ON u.organization_id = o.id
        GROUP BY o.id
        ORDER BY o.created_at DESC
    ');
    return $stmt->fetchAll();
}

function platform_set_organization_active(int $organizationId, bool $active): void {
    $db = get_db();
    $stmt = $db->prepare('UPDATE organizations SET active = ? WHERE id = ?');
    $stmt->execute([$active ? 1 : 0, $organizationId]);
}
