<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_role(['admin', 'approver']);
$db = get_db();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

$versionId = (int) $_POST['version_id'];
$documentId = (int) $_POST['document_id'];
$decision = $_POST['decision'] ?? '';
$reason = trim($_POST['reason'] ?? '');

if (!in_array($decision, ['approve', 'reject'], true)) {
    header('Location: document.php?id=' . $documentId);
    exit;
}

$stmt = $db->prepare('SELECT id, title, doc_number, is_configuration_item, current_version_id FROM documents WHERE id = ? AND organization_id = ?');
$stmt->execute([$documentId, $user['organization_id']]);
$document = $stmt->fetch();
if (!$document) {
    http_response_code(404);
    exit('Dokumentet blev ikke fundet.');
}

// Konfigurationsstyrede dokumenter må kun behandles (godkendes/afvises) af en Administrator.
if ($document['is_configuration_item'] && $user['role'] !== 'admin') {
    header('Location: document.php?id=' . $documentId . '&error=config_approval_restricted');
    exit;
}

// En version uden stored_filename endnu (afventer eller er fejlet i asynkron
// PDF-konvertering, se cron_process_conversions.php/includes/documents.php) kan ikke
// godkendes eller afvises — der er intet læsbart indhold at tage stilling til endnu.
// UI'et skjuler allerede godkend/afvis-knapperne i dette tilfælde (se document.php), men
// håndhæves her igen, da denne side også kan nås direkte.
$stmt = $db->prepare('SELECT stored_filename FROM document_versions WHERE id = ? AND document_id = ?');
$stmt->execute([$versionId, $documentId]);
$storedFilenameCheck = $stmt->fetchColumn();
if ($storedFilenameCheck === false || $storedFilenameCheck === null) {
    header('Location: document.php?id=' . $documentId . '&error=conversion_pending');
    exit;
}

// Ved afvisning er en begrundelse obligatorisk.
if ($decision === 'reject' && $reason === '') {
    header('Location: document.php?id=' . $documentId . '&error=reason_required');
    exit;
}

$db->beginTransaction();
try {
    if ($decision === 'approve') {
        // Versionsnummeret er normalt kun en pladsholder ("0.0") indtil nu — det er først ved
        // selve godkendelsen, at det rigtige nummer kendes. Undtagelse: hvis der allerede ligger
        // et rigtigt tal (import, eller manuelt fallback ved uregelmæssige tidligere numre),
        // beholdes det uændret.
        $stmt = $db->prepare('SELECT version_number, revision_type FROM document_versions WHERE id = ?');
        $stmt->execute([$versionId]);
        $approvingVersion = $stmt->fetch();
        $newVersionNumber = $approvingVersion['version_number'] ?? '0.0';

        if ($newVersionNumber === '0.0') {
            $priorVersionNumber = null;
            if ($document['current_version_id']) {
                $stmt = $db->prepare('SELECT version_number FROM document_versions WHERE id = ?');
                $stmt->execute([$document['current_version_id']]);
                $priorVersionNumber = $stmt->fetchColumn() ?: null;
            }

            if ($priorVersionNumber === null) {
                // Aldrig godkendt før — første godkendelse er altid 1.0.
                $newVersionNumber = '1.0';
            } elseif (preg_match('/^(\d+)\.(\d+)$/', $priorVersionNumber, $m) && in_array($approvingVersion['revision_type'] ?? null, ['major', 'minor'], true)) {
                $newVersionNumber = $approvingVersion['revision_type'] === 'major'
                    ? (((int) $m[1]) + 1) . '.0'
                    : $m[1] . '.' . (((int) $m[2]) + 1);
            } else {
                // Burde ikke kunne ske (uploadsiden tvinger manuel indtastning i de tilfælde) —
                // men hellere beholde det forrige kendte tal end at gætte forkert.
                $newVersionNumber = $priorVersionNumber;
            }
        }

        $stmt = $db->prepare("UPDATE document_versions SET status = 'Godkendt', approved_by = ?, approved_at = NOW(), review_comment = ?, version_number = ? WHERE id = ?");
        $stmt->execute([$user['id'], $reason ?: null, $newVersionNumber, $versionId]);

        // Arkivér tidligere godkendte versioner af samme dokument
        $stmt = $db->prepare("UPDATE document_versions SET status = 'Arkiveret' WHERE document_id = ? AND id != ? AND status = 'Godkendt'");
        $stmt->execute([$documentId, $versionId]);

        $stmt = $db->prepare("UPDATE documents SET status = 'Godkendt', current_version_id = ?, next_review_date = DATE_ADD(CURDATE(), INTERVAL 1 YEAR) WHERE id = ?");
        $stmt->execute([$versionId, $documentId]);

        $action = 'Version godkendt';
    } else {
        $stmt = $db->prepare("UPDATE document_versions SET status = 'Afvist', approved_by = ?, approved_at = NOW(), review_comment = ? WHERE id = ?");
        $stmt->execute([$user['id'], $reason, $versionId]);

        // Har dokumentet allerede en gyldig, tidligere godkendt version (current_version_id),
        // falder det tilbage til "Godkendt" ved en afvisning — den godkendte version er
        // stadig i kraft. Kun hvis dokumentet aldrig har været godkendt før, bliver det en kladde.
        $fallbackStatus = $document['current_version_id'] ? 'Godkendt' : 'Kladde';
        $stmt = $db->prepare('UPDATE documents SET status = ? WHERE id = ?');
        $stmt->execute([$fallbackStatus, $documentId]);

        $action = 'Version afvist';
    }

    $db->commit();
    log_action($documentId, $versionId, $action, 'Behandlet af ' . $user['name'] . ($reason ? ' — Begrundelse: ' . $reason : ''));

    if ($decision === 'approve' && $document['is_configuration_item']) {
        $stmt = $db->prepare("SELECT comment FROM document_versions WHERE id = ?");
        $stmt->execute([$versionId]);
        $versionRow = $stmt->fetch();

        $stmt = $db->prepare("SELECT version_number FROM document_versions WHERE id = ?");
        $stmt->execute([$versionId]);
        $vNum = $stmt->fetch();

        $stmt = $db->prepare("SELECT name, email FROM users WHERE organization_id = ? AND role IN ('admin', 'editor') AND active = 1");
        $stmt->execute([$user['organization_id']]);
        $recipients = $stmt->fetchAll();

        require_once __DIR__ . '/includes/notifications.php';
        foreach ($recipients as $recipient) {
            notify_configuration_change(
                $recipient,
                $documentId,
                $document['title'],
                $document['doc_number'],
                $vNum['version_number'] ?? '',
                $user['name'],
                $versionRow['comment'] ?? ''
            );
        }
    }
} catch (Exception $e) {
    $db->rollBack();
}

header('Location: document.php?id=' . $documentId);
exit;
