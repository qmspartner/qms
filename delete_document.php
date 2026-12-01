<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_permission('documents', 'delete');
$db = get_db();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

$documentId = (int) ($_POST['document_id'] ?? 0);
$confirmedLinks = isset($_POST['confirm_links']);

$stmt = $db->prepare('SELECT id, title FROM documents WHERE id = ? AND organization_id = ?');
$stmt->execute([$documentId, $user['organization_id']]);
$document = $stmt->fetch();
if (!$document) {
    http_response_code(404);
    exit('Dokumentet blev ikke fundet.');
}

// Find alle steder dokumentet er linket fra. cases/audits/risks har bevidst ingen
// ON DELETE-regel på linked_document_id (for ikke lydløst at lade en sags-/audit-/
// risikohistorik miste sin dokumentreference via en automatisk FK-cascade) - sletningen
// ville derfor fejle med en rå FK-fejl, hvis vi ikke selv rydder dem. software_releases
// og deliveries (via document_versions) rydder sig selv (ON DELETE SET NULL/CASCADE) og
// blokerer ikke sletningen, men nævnes alligevel i advarslen, så brugeren ikke
// overraskes af at referencen forsvinder derfra.
$stmt = $db->prepare('SELECT id, title FROM cases WHERE linked_document_id = ? AND organization_id = ? ORDER BY id');
$stmt->execute([$documentId, $user['organization_id']]);
$linkedCases = $stmt->fetchAll();

$stmt = $db->prepare('SELECT id, title FROM audits WHERE linked_document_id = ? AND organization_id = ? ORDER BY id');
$stmt->execute([$documentId, $user['organization_id']]);
$linkedAudits = $stmt->fetchAll();

$stmt = $db->prepare('SELECT id, title FROM risks WHERE linked_document_id = ? AND organization_id = ? ORDER BY id');
$stmt->execute([$documentId, $user['organization_id']]);
$linkedRisks = $stmt->fetchAll();

$stmt = $db->prepare('SELECT id, contract_reference, build_version FROM software_releases WHERE linked_document_id = ? AND organization_id = ? ORDER BY id');
$stmt->execute([$documentId, $user['organization_id']]);
$linkedSoftwareReleases = $stmt->fetchAll();

$stmt = $db->prepare('
    SELECT dl.id, dl.contract_reference, dl.reference
    FROM deliveries dl
    INNER JOIN document_versions v ON v.id = dl.linked_version_id
    WHERE v.document_id = ? AND dl.organization_id = ?
    ORDER BY dl.id
');
$stmt->execute([$documentId, $user['organization_id']]);
$linkedDeliveries = $stmt->fetchAll();

$hasBlockingLinks = $linkedCases || $linkedAudits || $linkedRisks;
$hasAnyLinks = $hasBlockingLinks || $linkedSoftwareReleases || $linkedDeliveries;

if ($hasAnyLinks && !$confirmedLinks) {
    render_header(t('doc.delete.warning_title'));
    ?>
    <div class="card login-card">
        <p class="alert alert-danger"><?= h(t('doc.delete.warning_intro', ['title' => $document['title']])) ?></p>

        <?php if ($linkedCases): ?>
            <p><strong><?= h(t('doc.delete.linked_cases')) ?></strong></p>
            <ul>
                <?php foreach ($linkedCases as $row): ?>
                    <li><a href="case.php?id=<?= (int) $row['id'] ?>" target="_blank" rel="noopener"><?= h($row['title']) ?></a></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php if ($linkedAudits): ?>
            <p><strong><?= h(t('doc.delete.linked_audits')) ?></strong></p>
            <ul>
                <?php foreach ($linkedAudits as $row): ?>
                    <li><a href="audit.php?id=<?= (int) $row['id'] ?>" target="_blank" rel="noopener"><?= h($row['title']) ?></a></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php if ($linkedRisks): ?>
            <p><strong><?= h(t('doc.delete.linked_risks')) ?></strong></p>
            <ul>
                <?php foreach ($linkedRisks as $row): ?>
                    <li><a href="risk.php?id=<?= (int) $row['id'] ?>" target="_blank" rel="noopener"><?= h($row['title']) ?></a></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php if ($linkedSoftwareReleases): ?>
            <p><strong><?= h(t('doc.delete.linked_software_releases')) ?></strong></p>
            <ul>
                <?php foreach ($linkedSoftwareReleases as $row): ?>
                    <li><?= h($row['contract_reference'] . ' – ' . $row['build_version']) ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php if ($linkedDeliveries): ?>
            <p><strong><?= h(t('doc.delete.linked_deliveries')) ?></strong></p>
            <ul>
                <?php foreach ($linkedDeliveries as $row): ?>
                    <li><?= h($row['contract_reference'] . ' – ' . $row['reference']) ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php if ($hasBlockingLinks): ?>
            <p><?= h(t('doc.delete.blocking_note')) ?></p>
        <?php else: ?>
            <p><?= h(t('doc.delete.nonblocking_note')) ?></p>
        <?php endif; ?>

        <form method="post" action="delete_document.php" class="inline-form">
            <?= csrf_field() ?>
            <input type="hidden" name="document_id" value="<?= (int) $documentId ?>">
            <input type="hidden" name="confirm_links" value="1">
            <div class="button-row">
                <button type="submit" class="button button-danger" onclick="return confirm('<?= h(t('doc.delete_confirm')) ?>
');"><?= h(t('doc.delete.confirm_anyway')) ?></button>
                <a class="button button-secondary" href="document.php?id=<?= (int) $documentId ?>"><?= h(t('doc.back_to_document')) ?></a>
            </div>
        </form>
    </div>
    <?php
    render_footer();
    exit;
}

// Hent filnavnene for alle versioner - både selve den godkendte/historiske fil og en
// eventuel vedhæftet kildefil (PDF-ved-godkendelse) - så de fysiske filer kan slettes fra
// disken bagefter. Tidligere blev kun stored_filename ryddet, så kildefiler blev
// efterladt som forældreløse filer i uploads/ - rettet her.
$stmt = $db->prepare('SELECT stored_filename, source_stored_filename FROM document_versions WHERE document_id = ?');
$stmt->execute([$documentId]);
$filesToDelete = [];
foreach ($stmt->fetchAll() as $row) {
    if (!empty($row['stored_filename'])) {
        $filesToDelete[] = $row['stored_filename'];
    }
    if (!empty($row['source_stored_filename'])) {
        $filesToDelete[] = $row['source_stored_filename'];
    }
}

$db->beginTransaction();
try {
    // Ryd linked_document_id i cases/audits/risks før selve sletningen - se kommentaren
    // ovenfor om hvorfor disse tre ikke har en ON DELETE-regel i databasen.
    $stmt = $db->prepare('UPDATE cases SET linked_document_id = NULL WHERE linked_document_id = ? AND organization_id = ?');
    $stmt->execute([$documentId, $user['organization_id']]);
    $stmt = $db->prepare('UPDATE audits SET linked_document_id = NULL WHERE linked_document_id = ? AND organization_id = ?');
    $stmt->execute([$documentId, $user['organization_id']]);
    $stmt = $db->prepare('UPDATE risks SET linked_document_id = NULL WHERE linked_document_id = ? AND organization_id = ?');
    $stmt->execute([$documentId, $user['organization_id']]);

    // Sletning af selve dokumentet sletter automatisk dets versioner, kvitteringer og
    // audit-log (ON DELETE CASCADE i databasen), og nulstiller automatisk
    // software_releases.linked_document_id og deliveries.linked_version_id
    // (ON DELETE SET NULL) - så det er ikke muligt at fortryde bagefter.
    $stmt = $db->prepare('DELETE FROM documents WHERE id = ? AND organization_id = ?');
    $stmt->execute([$documentId, $user['organization_id']]);

    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    throw $e;
}

foreach ($filesToDelete as $filename) {
    $path = UPLOAD_DIR . $filename;
    if (is_file($path)) {
        @unlink($path);
    }
}

header('Location: index.php');
exit;
