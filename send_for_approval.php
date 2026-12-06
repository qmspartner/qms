<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/documents.php';

$user = require_permission('documents', 'create');
$db = get_db();

$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$stmt = $db->prepare('SELECT * FROM documents WHERE id = ? AND organization_id = ?');
$stmt->execute([$id, $user['organization_id']]);
$doc = $stmt->fetch();

if (!$doc) {
    http_response_code(404);
    exit(t('doc.not_found'));
}

if ($doc['status'] !== 'Kladde') {
    header('Location: document.php?id=' . $id);
    exit;
}

// Samme dokument-reservationsregel som upload_version.php: kan dokumentet (fx en
// endnu-ikke-godkendt kladde) være reserveret af en anden, blokeres denne side helt,
// da den også kan udskifte filens indhold (se "attach_new_file" nedenfor).
if (document_checkout_blocks_user($doc, $user)) {
    http_response_code(403);
    render_header(t('error.forbidden'));
    echo '<div class="card"><p>' . h(t('doc.checkout.upload_blocked')) . '</p></div>';
    render_footer();
    exit;
}

$stmt = $db->prepare('SELECT * FROM document_versions WHERE document_id = ? ORDER BY uploaded_at DESC LIMIT 1');
$stmt->execute([$id]);
$version = $stmt->fetch();

if (!$version || $version['status'] !== 'Kladde') {
    header('Location: document.php?id=' . $id);
    exit;
}

$stmt = $db->prepare("SELECT id, name FROM users WHERE organization_id = ? AND role = 'approver' AND active = 1 ORDER BY name");
$stmt->execute([$user['organization_id']]);
$approvers = $stmt->fetchAll();

// En "skal" (oprettet uden fil, fx via "Jeg har ikke filen klar endnu") har slet ingen fil at
// beholde — her er det ikke valgfrit at vedhæfte en fil, det er den eneste måde at komme videre.
$isSkeleton = !$version['stored_filename'];

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $approverId = (int) ($_POST['approver_id'] ?? 0);
    $attachNewFile = $isSkeleton || isset($_POST['attach_new_file']);
    $file = $_FILES['file'] ?? null;

    $stmt = $db->prepare("SELECT id, name, email FROM users WHERE id = ? AND organization_id = ? AND role = 'approver' AND active = 1");
    $stmt->execute([$approverId, $user['organization_id']]);
    $selectedApprover = $stmt->fetch();

    if (!$selectedApprover) {
        $error = t('upload.error.invalid_approver');
    } elseif ($attachNewFile && (!$file || $file['error'] !== UPLOAD_ERR_OK)) {
        $error = t('upload.error.choose_file');
    } elseif ($attachNewFile && $file['size'] > MAX_FILE_SIZE) {
        $error = t('upload.error.too_large');
    } else {
        $newStoredName = null;
        $newOriginalFilename = null;
        $newSourceStoredName = null;
        $newSourceOriginalFilename = null;
        $fileReady = true;
        // Se upload_version.php for samme begrundelse: sat til sandt når den (nye)
        // fil skal igennem asynkron PDF-konvertering (cron_process_conversions.php),
        // ikke konverteret med det samme her i selve sideforespørgslen.
        $needsConversion = false;

        if ($attachNewFile) {
            // Samme asynkrone Word/Excel → PDF-konvertering som upload_version.php —
            // se document_process_uploaded_file() i includes/documents.php.
            $result = document_process_uploaded_file($file, $user['organization_id']);
            if (!$result['ok']) {
                $error = $result['error'];
                $fileReady = false;
            } else {
                $newStoredName = $result['stored_filename'];
                $newOriginalFilename = $result['original_filename'];
                $newSourceStoredName = $result['source_stored_filename'];
                $newSourceOriginalFilename = $result['source_original_filename'];
                $needsConversion = $result['needs_conversion'];
            }
        }

        if ($fileReady) {
            // "Opdater kladde" opdaterer den EKSISTERENDE kladde-version på stedet (samme række),
            // fremfor at oprette en ny — der er jo ikke tale om en ny officiel version endnu,
            // kun at den afventende kladde nu er klar og sendes til godkendelse.
            if ($attachNewFile) {
                $stmt = $db->prepare("UPDATE document_versions SET assigned_approver_id = ?, status = 'Til godkendelse', stored_filename = ?, original_filename = ?, source_stored_filename = ?, source_original_filename = ? WHERE id = ?");
                $stmt->execute([$selectedApprover['id'], $newStoredName, $newOriginalFilename, $newSourceStoredName, $newSourceOriginalFilename, $version['id']]);

                // Filen bliver udskiftet på den SAMME kladde-række (Option B-mønstret,
                // se CLAUDE.md) — ryd derfor den gamle fysiske fil (og en ev. gammel
                // kildefil) op, så vi ikke efterlader forældreløse filer på disken.
                if ($version['stored_filename']) {
                    @unlink(UPLOAD_DIR . $version['stored_filename']);
                }
                if (!empty($version['source_stored_filename'])) {
                    @unlink(UPLOAD_DIR . $version['source_stored_filename']);
                }
            } else {
                $stmt = $db->prepare("UPDATE document_versions SET assigned_approver_id = ?, status = 'Til godkendelse' WHERE id = ?");
                $stmt->execute([$selectedApprover['id'], $version['id']]);
            }

            $stmt = $db->prepare("UPDATE documents SET status = 'Til godkendelse' WHERE id = ?");
            $stmt->execute([$id]);

            // Se upload_version.php for samme begrundelse: en eventuel reservation er nu
            // indfriet, da dokumentet er sendt til godkendelse.
            if ($doc['checked_out_by']) {
                $stmt = $db->prepare('UPDATE documents SET checked_out_by = NULL, checked_out_at = NULL WHERE id = ?');
                $stmt->execute([$id]);
            }

            if ($needsConversion) {
                document_queue_conversion($db, (int) $version['id'], $user['organization_id']);

                // Se upload_version.php for samme begrundelse: godkenderen underrettes først
                // af cron_process_conversions.php, når filen rent faktisk er klar.
                log_action($id, (int) $version['id'], 'Sendt til godkendelse', 'Sendt til PDF-konvertering, afventer godkendelse hos ' . $selectedApprover['name']);

                header('Location: document.php?id=' . $id . '&msg=queued_for_conversion');
                exit;
            }

            log_action($id, (int) $version['id'], 'Sendt til godkendelse', 'Sendt til godkendelse hos ' . $selectedApprover['name'] . ($attachNewFile ? ' (med opdateret fil)' : ''));

            require_once __DIR__ . '/includes/notifications.php';
            notify_assigned_approver($selectedApprover, $id, $doc['title'], $doc['doc_number'], '', $user['name']);

            header('Location: document.php?id=' . $id . '&msg=sent_for_approval');
            exit;
        }
    }
}

render_header($isSkeleton ? t('sendforapproval.title_attach', ['title' => $doc['title']]) : t('sendforapproval.title', ['title' => $doc['title']]));
?>
<p class="breadcrumb"><a href="document.php?id=<?= (int) $id ?>"><?= h($doc['title']) ?></a> &raquo; <?= h($isSkeleton ? t('sendforapproval.title_attach', ['title' => $doc['title']]) : t('sendforapproval.title', ['title' => $doc['title']])) ?></p>

<div class="card login-card">
    <h1><?= h($isSkeleton ? t('sendforapproval.title_attach', ['title' => $doc['title']]) : t('sendforapproval.title', ['title' => $doc['title']])) ?></h1>
    <?php if ($error): ?><p class="alert alert-danger"><?= h($error) ?></p><?php endif; ?>
    <p class="muted"><?= h($isSkeleton ? t('sendforapproval.intro_attach') : t('sendforapproval.intro')) ?></p>

    <?php if (!$approvers): ?>
        <p class="alert alert-danger"><?= h(t('upload.no_approvers')) ?></p>
    <?php else: ?>
        <form method="post" enctype="multipart/form-data" data-convert-notice>
    <?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= (int) $id ?>">

            <?php if ($isSkeleton): ?>
                <div class="field">
                    <label><?= h(t('upload.field.file')) ?></label>
                    <input type="file" name="file" required>
                </div>
            <?php else: ?>
                <?php if ($version['stored_filename']): ?>
                    <div style="background: #fff; border: 1px solid #e3e5ea; border-radius: 8px; padding: 12px 14px; margin-bottom: 14px; font-size: 13px;">
                        <strong><?= h(t('sendforapproval.current_file')) ?></strong> <?= h($version['original_filename']) ?>
                    </div>
                <?php endif; ?>

                <label style="display:flex; align-items:flex-start; gap:10px; border:1px solid #d7dae0; border-radius:8px; padding:12px 14px; margin-bottom:14px; cursor:pointer; font-weight:400;">
                    <input type="checkbox" name="attach_new_file" id="attach_new_file" value="1" style="width:auto; margin-top:2px;" onchange="document.getElementById('new-file-field').style.display = this.checked ? 'block' : 'none';">
                    <span style="font-size:13.5px;">
                        <strong><?= h(t('sendforapproval.field.attach_file')) ?></strong><br>
                        <span class="muted" style="font-size:12px;"><?= h(t('sendforapproval.field.attach_file_help')) ?></span>
                    </span>
                </label>

                <div id="new-file-field" style="display:none;">
                    <label><?= h(t('upload.field.file')) ?>
                        <input type="file" name="file">
                    </label>
                </div>
            <?php endif; ?>

            <label><?= h(t('upload.field.approver')) ?>
                <select name="approver_id" required>
                    <option value=""><?= h(t('upload.field.approver_choose')) ?></option>
                    <?php foreach ($approvers as $approver): ?>
                        <option value="<?= (int) $approver['id'] ?>"><?= h($approver['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <div class="button-row">
                <button type="submit"><?= h(t('sendforapproval.submit')) ?></button>
                <a class="button button-secondary" href="document.php?id=<?= (int) $id ?>"><?= h(t('edituser.cancel')) ?></a>
            </div>
        </form>
    <?php endif; ?>
</div>
<?php render_footer(); ?>
