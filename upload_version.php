<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/documents.php';

$user = require_permission('documents', 'create');
$db = get_db();

$documentId = (int) ($_GET['document_id'] ?? $_POST['document_id'] ?? 0);
$prefillCategory = $_GET['category'] ?? '';
$existingDoc = null;
if ($documentId) {
    $stmt = $db->prepare('SELECT * FROM documents WHERE id = ? AND organization_id = ?');
    $stmt->execute([$documentId, $user['organization_id']]);
    $existingDoc = $stmt->fetch();
    if (!$existingDoc) {
        http_response_code(404);
        exit(t('doc.not_found'));
    }
    // Dokument-reservation: kun den der reserverede dokumentet (eller admin) må uploade en
    // ny version, mens en ANDEN har det reserveret. Dette er samme regel som styrer
    // "Upload ny version"-knappens synlighed på document.php - håndhævet her igen, da
    // denne side også kan tilgås direkte via URL.
    if (document_checkout_blocks_user($existingDoc, $user)) {
        http_response_code(403);
        render_header(t('error.forbidden'));
        echo '<div class="card"><p>' . h(t('doc.checkout.upload_blocked')) . '</p></div>';
        render_footer();
        exit;
    }
}

$stmt = $db->prepare("SELECT id, name FROM users WHERE organization_id = ? AND role = 'approver' AND active = 1 ORDER BY name");
$stmt->execute([$user['organization_id']]);
$approvers = $stmt->fetchAll();

// Versionsnummeret er normalt automatisk: det sættes først til et rigtigt tal, når versionen
// rent faktisk bliver godkendt (se approve.php). Indtil da gemmes en pladsholder ('0.0').
// Undtagelser hvor brugeren selv skal angive et tal med det samme:
// 1) Importerede dokumenter (deres historiske nummer kan ikke udregnes af systemet).
// 2) "Ny version" af et dokument hvis seneste godkendte versionsnummer ikke følger
//    "tal.tal"-formatet (fx en uregelmæssig værdi fra en tidligere import) — vi kan ikke
//    udregne "mindre/større ændring" ud fra noget vi ikke kan tolke.
// Beregnes HER, uden for POST-blokken - formularen (nedenfor) bruger disse variable på BÅDE
// GET og POST, og de skal altså være sat allerede ved første sidevisning. Var tidligere kun
// beregnet inde i POST-blokken, hvilket betød at mindre/større-valget slet ikke blev vist ved
// første besøg - brugeren kunne uploade en fil og sende, og først DA (for sent) dukkede feltet
// op sammen med en fejlbesked om at det var påkrævet. Fundet 2026-12-02.
$priorVersionNumber = null;
if ($existingDoc && $existingDoc['current_version_id']) {
    $stmt = $db->prepare('SELECT version_number FROM document_versions WHERE id = ?');
    $stmt->execute([$existingDoc['current_version_id']]);
    $priorVersionNumber = $stmt->fetchColumn();
    if ($priorVersionNumber === false) {
        $priorVersionNumber = null;
    }
}
$priorVersionParses = $priorVersionNumber !== null && preg_match('/^(\d+)\.(\d+)$/', $priorVersionNumber, $priorVersionParts);
$offerRevisionChoice = $existingDoc && $priorVersionNumber !== null && $priorVersionParses;
$needsManualVersionFallback = $existingDoc && $priorVersionNumber !== null && !$priorVersionParses;
$minorPreview = $offerRevisionChoice ? ($priorVersionParts[1] . '.' . ((int) $priorVersionParts[2] + 1)) : null;
$majorPreview = $offerRevisionChoice ? (((int) $priorVersionParts[1] + 1) . '.0') : null;

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title = trim($_POST['title'] ?? '');
    $manualDocNumber = trim($_POST['doc_number'] ?? '');
    $category = $_POST['category'] ?? '';
    $isoClause = trim($_POST['iso_clause'] ?? '');
    $isConfigItem = isset($_POST['is_configuration_item']) ? 1 : 0;
    $baselineRef = trim($_POST['baseline_reference'] ?? '');
    $versionNumber = trim($_POST['version_number'] ?? '');
    $comment = trim($_POST['comment'] ?? '');
    $approverId = (int) ($_POST['approver_id'] ?? 0);
    $isImported = isset($_POST['is_imported']) ? 1 : 0;
    $originalIssueDate = trim($_POST['original_issue_date'] ?? '');
    $section = trim($_POST['section'] ?? '');
    $operation = trim($_POST['operation'] ?? '');
    $isTemplate = (!$existingDoc && isset($_POST['is_template'])) ? 1 : 0;
    $requiresAcknowledgment = (!$existingDoc && isset($_POST['requires_acknowledgment'])) ? 1 : 0;

    $file = $_FILES['file'] ?? null;

    // En "skal" er et nyt dokument uden fil endnu — kun metadata (titel, nummer, kategori).
    // Filen vedhæftes senere, direkte på dokumentsiden (send_for_approval.php), hvor
    // godkenderen også først vælges på det tidspunkt.
    $isSkeletonCreate = !$existingDoc && isset($_POST['no_file_yet']);

    // "Opret dokument" (uden at sende til godkendelse) findes kun ved oprettelse af et helt nyt
    // dokument, aldrig ved upload af en ny version af et eksisterende. Kladder sendes til
    // godkendelse senere, fra dokumentsiden (send_for_approval.php). En skal er altid en kladde.
    $isDraftCreate = !$existingDoc && (($_POST['save_mode'] ?? 'send') === 'draft' || $isSkeletonCreate);

    // Bekræft at den valgte godkender rent faktisk er en aktiv godkender i samme organisation
    // — ikke nødvendigt når dokumentet blot gemmes som kladde.
    $selectedApprover = null;
    if (!$isDraftCreate) {
        $stmt = $db->prepare("SELECT id, name, email FROM users WHERE id = ? AND organization_id = ? AND role = 'approver' AND active = 1");
        $stmt->execute([$approverId, $user['organization_id']]);
        $selectedApprover = $stmt->fetch();
    }

    // Beregn dokument-ID (kun relevant for nye dokumenter — ID'et er låst for eksisterende)
    // Skabeloner får altid præfikset TMP, uanset kategoriens eget præfiks (eller mangel på samme)
    $categoryPrefix = !$existingDoc ? document_category_prefix($category) : null;
    $effectivePrefix = $isTemplate ? 'TMP' : $categoryPrefix;
    $usesStructuredId = !$existingDoc && !$isImported && $effectivePrefix;

    // Hvis der allerede findes en godkendt skabelon i den valgte kategori, skal
    // brugeren bekræfte at have brugt den, før dokumentet kan oprettes.
    $currentTemplateDoc = !$existingDoc ? get_latest_template_document($category) : null;
    $templateConfirmed = isset($_POST['template_confirmed']);

    // Når der findes en godkendt skabelon i kategorien, kan brugeren vælge at få en kopi af
    // skabelonen brugt som vedhæftet fil med det samme, i stedet for selv at skulle uploade en
    // fil nu. "own" er default for bagudkompatibilitet (fx når JS er slået fra).
    $useTemplateCopy = !$existingDoc && $currentTemplateDoc && (($_POST['file_source'] ?? 'own') === 'template');

    // $priorVersionNumber/$offerRevisionChoice/$needsManualVersionFallback/$minorPreview/
    // $majorPreview er nu beregnet uden for denne POST-blok (se ovenfor) - genbruges blot her.
    $versionNumberRequired = (!$existingDoc && $isImported) || $needsManualVersionFallback;

    $revisionType = $_POST['revision_type'] ?? null;
    if (!in_array($revisionType, ['major', 'minor'], true)) {
        $revisionType = null;
    }

    if ($existingDoc) {
        $docNumber = $existingDoc['doc_number'];
    } elseif ($usesStructuredId) {
        $docNumber = $effectivePrefix . '-' . $section . '-' . $operation;
    } else {
        $docNumber = $manualDocNumber;
    }

    $docNumberDuplicate = false;
    if (!$existingDoc && $docNumber !== '') {
        $stmt = $db->prepare('SELECT id FROM documents WHERE organization_id = ? AND doc_number = ?');
        $stmt->execute([$user['organization_id'], $docNumber]);
        $docNumberDuplicate = (bool) $stmt->fetch();
    }

    if ($isConfigItem && $baselineRef === '') {
        $error = t('upload.error.contract_reference_required');
    } elseif (!$existingDoc && $usesStructuredId && ($section === '' || $operation === '')) {
        $error = t('upload.error.section_operation_required');
    } elseif (!$existingDoc && !$usesStructuredId && $manualDocNumber === '') {
        $error = t('upload.error.doc_number_required');
    } elseif ($docNumberDuplicate) {
        $error = t('upload.error.doc_number_duplicate');
    } elseif (!$isDraftCreate && !$selectedApprover) {
        $error = t('upload.error.invalid_approver');
    } elseif ($versionNumberRequired && $versionNumber === '') {
        $error = t('upload.error.version_required');
    } elseif ($offerRevisionChoice && !$revisionType) {
        $error = t('upload.error.revision_type_required');
    } elseif ($existingDoc && $existingDoc['is_configuration_item'] && $comment === '') {
        $error = t('upload.error.change_description_required');
    } elseif (!$isSkeletonCreate && !$existingDoc && $currentTemplateDoc && !$useTemplateCopy && !$templateConfirmed) {
        $error = t('upload.error.template_confirmation_required');
    } elseif (!$isSkeletonCreate && !$useTemplateCopy && (!$file || $file['error'] !== UPLOAD_ERR_OK)) {
        $error = t('upload.error.choose_file');
    } elseif (!$isSkeletonCreate && !$useTemplateCopy && $file['size'] > MAX_FILE_SIZE) {
        $error = t('upload.error.too_large');
    } else {
        $fileReady = false;
        $storedName = null;
        $originalFilename = null;
        $sourceStoredName = null;
        $sourceOriginalFilename = null;
        // Sat til sandt når den uploadede fil er en Word-/Excel-fil, der afventer
        // asynkron PDF-konvertering (se includes/documents.php's
        // document_process_uploaded_file()/document_queue_conversion() og
        // cron_process_conversions.php) — konverteringen sker IKKE længere her i selve
        // sideforespørgslen (omlagt 2026-12-02, se memory).
        $needsConversion = false;

        if ($isSkeletonCreate) {
            // Ingen fil at behandle — det er hele pointen med en skal.
            $fileReady = true;
        } elseif ($useTemplateCopy) {
            $templatePath = UPLOAD_DIR . $currentTemplateDoc['stored_filename'];
            $templateExt = strtolower(pathinfo($currentTemplateDoc['original_filename'], PATHINFO_EXTENSION));
            $storedName = generate_stored_filename($user['organization_id'], $templateExt);
            $originalFilename = $currentTemplateDoc['original_filename'];
            if (!is_file($templatePath) || !copy($templatePath, UPLOAD_DIR . $storedName)) {
                $error = t('upload.error.template_file_missing');
            } else {
                $fileReady = true;
            }
        } else {
            // Word-/Excel-filer skal konverteres til PDF, men IKKE længere her i selve
            // sideforespørgslen — se document_process_uploaded_file() i
            // includes/documents.php, der blot gemmer kildefilen og sætter
            // 'needs_conversion' => true for disse. Selve konverteringen sker i stedet
            // asynkront via cron_process_conversions.php (document_queue_conversion()
            // kaldes nedenfor, efter versionen er indsat).
            $result = document_process_uploaded_file($file, $user['organization_id']);
            if (!$result['ok']) {
                $error = $result['error'];
            } else {
                $storedName = $result['stored_filename'];
                $originalFilename = $result['original_filename'];
                $sourceStoredName = $result['source_stored_filename'];
                $sourceOriginalFilename = $result['source_original_filename'];
                $needsConversion = $result['needs_conversion'];
                $fileReady = true;
            }
        }

        if ($fileReady) {
            $finalVersionNumber = $versionNumberRequired ? $versionNumber : '0.0';
            $finalRevisionType = $offerRevisionChoice ? $revisionType : null;

            $db->beginTransaction();
                try {
                    if ($existingDoc) {
                        $docId = $existingDoc['id'];
                    } else {
                        $stmt = $db->prepare('
                            INSERT INTO documents (organization_id, doc_number, title, category, is_template, requires_acknowledgment, iso_clause, owner_id, status, is_configuration_item, baseline_reference, section, operation, is_imported, original_issue_date)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                        ');
                        $stmt->execute([
                            $user['organization_id'], $docNumber, $title, $category, $isTemplate, $requiresAcknowledgment, $isoClause ?: null, $user['id'], $isDraftCreate ? 'Kladde' : 'Til godkendelse',
                            $isConfigItem, $isConfigItem ? ($baselineRef ?: null) : null,
                            $usesStructuredId ? $section : null, $usesStructuredId ? $operation : null,
                            $isImported, ($isImported && $originalIssueDate !== '') ? $originalIssueDate : null,
                        ]);
                        $docId = (int) $db->lastInsertId();
                    }

                    $stmt = $db->prepare('
                        INSERT INTO document_versions (document_id, version_number, stored_filename, original_filename, source_stored_filename, source_original_filename, uploaded_by, assigned_approver_id, comment, status, revision_type)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ');
                    $stmt->execute([
                        $docId, $finalVersionNumber, $storedName, $originalFilename, $sourceStoredName, $sourceOriginalFilename, $user['id'],
                        $isDraftCreate ? null : $selectedApprover['id'], $comment ?: null,
                        $isDraftCreate ? 'Kladde' : 'Til godkendelse',
                        $finalRevisionType,
                    ]);
                    $versionId = (int) $db->lastInsertId();

                    if ($needsConversion) {
                        document_queue_conversion($db, $versionId, $user['organization_id']);
                    }

                    if (!$isDraftCreate) {
                        $stmt = $db->prepare("UPDATE documents SET status = 'Til godkendelse' WHERE id = ?");
                        $stmt->execute([$docId]);
                    }

                    // En eventuel reservation er nu indfriet - den nye version er uploadet og
                    // sendt til godkendelse, så der er ikke længere noget at beskytte mod en
                    // konkurrerende opdatering. Frigiv den automatisk (uanset om det var
                    // reserveringen selv eller admin, der uploadede).
                    if ($existingDoc && $existingDoc['checked_out_by']) {
                        $stmt = $db->prepare('UPDATE documents SET checked_out_by = NULL, checked_out_at = NULL WHERE id = ?');
                        $stmt->execute([$docId]);
                    }

                    $db->commit();

                    // Et "rigtigt" versionsnummer (0.0 er en pladsholder) nævnes kun i log/e-mail
                    // når det faktisk er kendt allerede nu (import eller manuelt fallback).
                    $knownVersionNumber = $finalVersionNumber !== '0.0' ? $finalVersionNumber : '';

                    if ($isDraftCreate) {
                        log_action($docId, $versionId, 'Dokument oprettet', $knownVersionNumber !== '' ? ('Oprettet som kladde (version ' . $knownVersionNumber . ')') : 'Oprettet som kladde');
                        header('Location: index.php');
                        exit;
                    }

                    if ($needsConversion) {
                        // Filen konverteres først asynkront (se document_queue_conversion()
                        // ovenfor) — godkenderen er allerede valgt og gemt på versionen, men
                        // underrettes først af cron_process_conversions.php, NÅR filen rent
                        // faktisk er klar til at blive godkendt (der er ingen pointe i at bede
                        // godkenderen tjekke et dokument, der endnu ikke har en læsbar fil).
                        log_action($docId, $versionId, 'Ny version uploadet', $knownVersionNumber !== '' ? ('Version ' . $knownVersionNumber . ' sendt til PDF-konvertering, afventer godkendelse hos ' . $selectedApprover['name']) : ('Sendt til PDF-konvertering, afventer godkendelse hos ' . $selectedApprover['name']));

                        header('Location: document.php?id=' . $docId . '&msg=queued_for_conversion');
                        exit;
                    }

                    log_action($docId, $versionId, 'Ny version uploadet', $knownVersionNumber !== '' ? ('Version ' . $knownVersionNumber . ' sendt til godkendelse hos ' . $selectedApprover['name']) : ('Sendt til godkendelse hos ' . $selectedApprover['name']));

                    require_once __DIR__ . '/includes/notifications.php';
                    $docTitle = $existingDoc ? $existingDoc['title'] : $title;
                    $finalDocNumber = $existingDoc ? $existingDoc['doc_number'] : $docNumber;
                    notify_assigned_approver($selectedApprover, $docId, $docTitle, $finalDocNumber, $knownVersionNumber, $user['name']);

                    header('Location: document.php?id=' . $docId . '&msg=sent_for_approval');
                    exit;
                } catch (Exception $e) {
                    $db->rollBack();
                    $error = t('upload.error.generic');
                }
        }
    }
}

render_header($existingDoc ? t('upload.title_new_version') : t('upload.title_new'));
$categories = list_active_values('document_category');
?>
<div class="card login-card">
    <h1><?= $existingDoc ? h(t('upload.title_version_of')) . ' ' . h($existingDoc['title']) : h(t('upload.title_new')) ?></h1>
    <?php if ($error): ?><p class="alert alert-danger"><?= h($error) ?></p><?php endif; ?>

    <?php if (!$approvers): ?>
        <p class="alert alert-danger"><?= h(t('upload.no_approvers')) ?></p>
    <?php else: ?>
        <form method="post" enctype="multipart/form-data" data-preserve="uploadversion" data-convert-notice>
    <?= csrf_field() ?>
            <input type="hidden" name="document_id" value="<?= (int) $documentId ?>">

            <?php if (!$existingDoc): ?>
                <label><?= h(t('upload.field.title')) ?>
                    <input type="text" name="title" required>
                </label>
                <label><?= h(t('upload.field.category')) ?>
                    <select name="category" id="category-select" required onchange="if (this.value === 'Leverance-kvalitetsplan') { window.location = 'new_quality_plan.php'; } else { updateIdFields(); }">
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?= h($cat) ?>" <?= $prefillCategory === $cat ? 'selected' : '' ?>><?= h(category_label($cat)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>

                <div id="file-source-choice" style="display:none; margin-bottom:14px;"></div>

                <label style="display:flex; align-items:flex-start; gap:10px; border:1.5px solid #ccc; border-radius:8px; padding:12px 14px; margin-bottom:14px; flex-direction:row; font-weight:400;">
                    <input type="checkbox" name="no_file_yet" id="no_file_yet" value="1" style="width:auto; margin-top:2px;" onchange="updateSkeletonMode();">
                    <span style="font-size:13.5px;">
                        <strong><?= h(t('upload.field.no_file_yet')) ?></strong><br>
                        <span class="muted" style="font-size:12px;"><?= h(t('upload.field.no_file_yet_help')) ?></span>
                    </span>
                </label>

                <div id="skeleton-info-box" style="display:none; background:#fff8e8; border:1px solid #f0c75e; border-radius:8px; padding:14px 16px; margin-bottom:18px; font-size:13px; color:#6b4600; line-height:1.5;">
                    <?= h(t('upload.field.no_file_yet_notice')) ?>
                </div>

                <label style="display:flex; align-items:flex-start; gap:10px; background:#eef4ff; border:1px solid #c3d6fb; border-radius:8px; padding:12px 14px; margin-bottom:14px; flex-direction:row; font-weight:400;">
                    <input type="checkbox" name="is_template" id="is_template" value="1" style="width:auto; margin-top:2px;" onchange="updateIdFields();">
                    <span style="font-size:13.5px;">
                        <strong><?= h(t('upload.field.is_template')) ?></strong><br>
                        <span class="muted" style="font-size:12px;"><?= h(t('upload.field.is_template_help')) ?></span>
                    </span>
                </label>

                <label style="display:flex; align-items:flex-start; gap:10px; background:#eef4ff; border:1px solid #c3d6fb; border-radius:8px; padding:12px 14px; margin-bottom:14px; flex-direction:row; font-weight:400;">
                    <input type="checkbox" name="requires_acknowledgment" id="requires_acknowledgment" value="1" style="width:auto; margin-top:2px;">
                    <span style="font-size:13.5px;">
                        <strong><?= h(t('upload.field.requires_acknowledgment')) ?></strong><br>
                        <span class="muted" style="font-size:12px;"><?= h(t('upload.field.requires_acknowledgment_help')) ?></span>
                    </span>
                </label>

                <div id="imported-section">
                <label style="display:flex; align-items:center; gap:8px; flex-direction:row;">
                    <input type="checkbox" name="is_imported" id="is_imported" value="1" style="width:auto;" onchange="updateIdFields();">
                    <?= h(t('upload.field.is_imported')) ?>
                </label>

                <div id="imported-date-field" style="display:none;">
                    <label><?= h(t('upload.field.original_issue_date')) ?>
                        <input type="date" name="original_issue_date">
                    </label>
                    <label><?= h(t('upload.field.version')) ?>
                        <input type="text" name="version_number" id="version_input" placeholder="fx 1.0">
                    </label>
                </div>
                </div>

                <div id="structured-id-field" style="display:none;">
                    <label><?= h(t('upload.field.section')) ?> <?php help_tip('help.tip.doc_id_fields'); ?>
                        <input type="text" name="section" id="section_input" oninput="updatePreview();">
                    </label>
                    <label><?= h(t('upload.field.operation')) ?>
                        <input type="text" name="operation" id="operation_input" oninput="updatePreview();">
                    </label>
                    <p class="muted" style="margin:-8px 0 14px;"><?= h(t('upload.field.id_preview')) ?>: <strong id="id-preview">—</strong></p>
                </div>

                <div id="free-docnumber-field">
                    <label><?= h(t('upload.field.docnumber')) ?>
                        <input type="text" name="doc_number" id="doc_number_input">
                    </label>
                </div>

                <label><?= h(t('upload.field.iso_clause')) ?>
                    <input type="text" name="iso_clause" placeholder="fx 7.5.3">
                </label>
                <label style="display:flex; align-items:center; gap:8px; flex-direction:row;">
                    <input type="checkbox" name="is_configuration_item" id="is_configuration_item" value="1" style="width:auto;" onchange="document.getElementById('baseline-field').style.display = this.checked ? 'block' : 'none';">
                    <?= h(t('upload.field.config_item')) ?> <?php help_tip('help.tip.config_item'); ?>
                </label>
                <div id="baseline-field" style="display:none;">
                    <label><?= h(t('upload.field.baseline_ref')) ?>
                        <select name="baseline_reference">
                            <option value=""><?= h(t('upload.field.baseline_ref_choose')) ?></option>
                            <?php foreach (list_active_values('contract_reference') as $ref): ?>
                                <option value="<?= h($ref) ?>"><?= h($ref) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                </div>
            <?php endif; ?>

            <?php if ($needsManualVersionFallback): ?>
                <div class="field">
                    <label><?= h(t('upload.field.version')) ?></label>
                    <input type="text" name="version_number" placeholder="fx 1.0" required>
                    <p class="muted" style="margin:6px 0 14px; font-size:12px;"><?= h(t('upload.field.version_manual_fallback_hint', ['current' => $priorVersionNumber])) ?></p>
                </div>
            <?php elseif ($offerRevisionChoice): ?>
                <div class="field" style="margin-bottom:16px;">
                    <label style="margin-bottom:10px;"><?= h(t('upload.field.revision_type_label')) ?></label>
                    <label style="display:flex; align-items:flex-start; gap:10px; border:1px solid #d7dae0; border-radius:8px; padding:12px 14px; margin-bottom:8px; cursor:pointer; font-weight:400;">
                        <input type="radio" name="revision_type" value="minor" required style="width:auto; margin-top:2px;">
                        <span><?= h(t('upload.field.revision_type_minor', ['from' => $priorVersionNumber, 'to' => $minorPreview])) ?></span>
                    </label>
                    <label style="display:flex; align-items:flex-start; gap:10px; border:1px solid #d7dae0; border-radius:8px; padding:12px 14px; cursor:pointer; font-weight:400;">
                        <input type="radio" name="revision_type" value="major" required style="width:auto; margin-top:2px;">
                        <span><?= h(t('upload.field.revision_type_major', ['from' => $priorVersionNumber, 'to' => $majorPreview])) ?></span>
                    </label>
                </div>
            <?php endif; ?>

            <div id="approver-field">
            <label><?= h(t('upload.field.approver')) ?><?php if (!$existingDoc): ?> <span class="muted" style="font-weight:400;">(<?= h(t('upload.field.approver_optional_hint')) ?>)</span><?php endif; ?>
                <select name="approver_id" id="approver_select" <?= $existingDoc ? 'required' : '' ?>>
                    <option value=""><?= h(t('upload.field.approver_choose')) ?></option>
                    <?php foreach ($approvers as $approver): ?>
                        <option value="<?= (int) $approver['id'] ?>"><?= h($approver['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            </div>
            <?php $isConfigUpdate = $existingDoc && $existingDoc['is_configuration_item']; ?>
            <label><?= h($isConfigUpdate ? t('upload.field.comment_config') : t('upload.field.comment')) ?>
                <textarea name="comment" rows="3" <?= $isConfigUpdate ? 'required' : '' ?>></textarea>
            </label>
            <div id="file-field">
                <label><?= h(t('upload.field.file')) ?>
                    <input type="file" name="file" required>
                </label>
            </div>
            <div class="button-row">
                <?php if ($existingDoc): ?>
                    <button type="submit" name="save_mode" value="send"><?= h(t('upload.submit')) ?></button>
                <?php else: ?>
                    <button type="submit" name="save_mode" value="draft" class="button-secondary" id="draft-submit-btn" onclick="document.getElementById('approver_select').required = false;"><?= h(t('upload.submit_draft')) ?></button>
                    <button type="submit" name="save_mode" value="send" id="send-submit-btn" onclick="document.getElementById('approver_select').required = true;"><?= h(t('upload.submit_new_and_send')) ?></button>
                <?php endif; ?>
            </div>
        </form>
    <?php endif; ?>
</div>
<?php if (!$existingDoc): ?>
<script>
const categoryPrefixes = <?= json_encode(document_category_prefixes_map()) ?>;
const templateInfo = <?= json_encode(document_category_template_info_map()) ?>;
const draftSubmitLabel = <?= json_encode(t('upload.submit_draft')) ?>;
const skeletonSubmitLabel = <?= json_encode(t('upload.submit_skeleton')) ?>;

function updateSkeletonMode() {
    const skeleton = document.getElementById('no_file_yet').checked;
    if (skeleton) {
        document.getElementById('is_imported').checked = false;
    }
    document.getElementById('skeleton-info-box').style.display = skeleton ? 'block' : 'none';
    document.getElementById('imported-section').style.display = skeleton ? 'none' : '';
    document.getElementById('approver-field').style.display = skeleton ? 'none' : '';
    document.getElementById('send-submit-btn').style.display = skeleton ? 'none' : '';
    document.getElementById('draft-submit-btn').textContent = skeleton ? skeletonSubmitLabel : draftSubmitLabel;
    updateIdFields();
}

function updateIdFields() {
    const imported = document.getElementById('is_imported').checked;
    const isTemplate = document.getElementById('is_template').checked;
    const category = document.getElementById('category-select').value;
    const prefix = isTemplate ? 'TMP' : (categoryPrefixes[category] || null);
    const useStructured = !imported && !!prefix;

    document.getElementById('imported-date-field').style.display = imported ? 'block' : 'none';
    document.getElementById('structured-id-field').style.display = useStructured ? 'block' : 'none';
    document.getElementById('free-docnumber-field').style.display = useStructured ? 'none' : 'block';

    document.getElementById('doc_number_input').required = !useStructured;
    document.getElementById('section_input').required = useStructured;
    document.getElementById('operation_input').required = useStructured;
    document.getElementById('version_input').required = imported;

    if (useStructured) { updatePreview(); }

    updateTemplateNudge();
}

function updateTemplateNudge() {
    const category = document.getElementById('category-select').value;
    const box = document.getElementById('file-source-choice');
    const fileField = document.getElementById('file-field');

    if (document.getElementById('no_file_yet').checked) {
        box.style.display = 'none';
        box.innerHTML = '';
        fileField.style.display = 'none';
        fileField.querySelector('input[type="file"]').required = false;
        return;
    }

    const info = templateInfo[category];

    if (!info) {
        box.style.display = 'none';
        box.innerHTML = '';
        fileField.style.display = 'block';
        fileField.querySelector('input[type="file"]').required = true;
        return;
    }

    box.style.display = 'block';

    const version = info.version ? ' v' + info.version : '';
    const titleEsc = info.title.replace(/</g, '&lt;');

    box.innerHTML =
        '<div class="muted" style="font-size:12px; font-weight:600; margin-bottom:8px; text-transform:uppercase; letter-spacing:.02em;"><?= h(t('upload.field.file_source_label')) ?></div>' +
        '<label class="file-source-card" style="display:flex; gap:10px; align-items:flex-start; border:1.5px solid #ccc; border-radius:8px; padding:12px 14px; margin-bottom:8px; cursor:pointer; font-weight:400;">' +
        '<input type="radio" name="file_source" value="template" checked style="width:auto; margin-top:3px;" onchange="updateFileSourceMode()">' +
        '<span><strong><?= h(t('upload.field.file_source_template')) ?></strong><br>' +
        '<span class="muted" style="font-size:12.5px;">' + titleEsc + version + '</span></span>' +
        '</label>' +
        '<label class="file-source-card" style="display:flex; gap:10px; align-items:flex-start; border:1.5px solid #ccc; border-radius:8px; padding:12px 14px; margin-bottom:10px; cursor:pointer; font-weight:400;">' +
        '<input type="radio" name="file_source" value="own" style="width:auto; margin-top:3px;" onchange="updateFileSourceMode()">' +
        '<span><strong><?= h(t('upload.field.file_source_own')) ?></strong></span>' +
        '</label>' +
        '<div id="own-file-confirm-box" style="display:none;">' +
        '<div style="display:flex; align-items:center; justify-content:space-between; gap:10px; flex-wrap:wrap; background:#eef4ff; border:1px solid #c3d6fb; border-radius:8px; padding:10px 12px;">' +
        '<span style="font-size:13px;"><strong><?= h(t('upload.template_box.title')) ?></strong> ' + titleEsc + version + '</span>' +
        '<a href="download_template.php?version_id=' + info.versionId + '" class="button-secondary" style="padding:5px 10px; font-size:12px;" target="_blank"><?= h(t('upload.template_box.download')) ?></a>' +
        '</div>' +
        '<label style="display:flex; align-items:flex-start; gap:8px; margin-top:10px; font-weight:400; font-size:12.5px;">' +
        '<input type="checkbox" name="template_confirmed" value="1" style="width:auto; margin-top:2px;">' +
        '<span><?= h(t('upload.template_box.confirm_label')) ?></span></label>' +
        '</div>';

    updateFileSourceMode();
}

function updateFileSourceMode() {
    const radios = document.getElementsByName('file_source');
    let mode = 'template';
    for (const r of radios) { if (r.checked) { mode = r.value; } }

    document.querySelectorAll('.file-source-card').forEach(function (card) {
        const radio = card.querySelector('input[type="radio"]');
        card.style.borderColor = radio.checked ? '#2a5fd6' : '#ccc';
        card.style.background = radio.checked ? '#eef4ff' : 'transparent';
    });

    const fileField = document.getElementById('file-field');
    const fileInput = fileField.querySelector('input[type="file"]');
    const confirmBox = document.getElementById('own-file-confirm-box');
    const confirmCheckbox = confirmBox ? confirmBox.querySelector('input[name="template_confirmed"]') : null;

    if (mode === 'template') {
        fileField.style.display = 'none';
        fileInput.required = false;
        if (confirmBox) { confirmBox.style.display = 'none'; }
        if (confirmCheckbox) { confirmCheckbox.required = false; }
    } else {
        fileField.style.display = 'block';
        fileInput.required = true;
        if (confirmBox) { confirmBox.style.display = 'block'; }
        if (confirmCheckbox) { confirmCheckbox.required = true; }
    }
}

function updatePreview() {
    const isTemplate = document.getElementById('is_template').checked;
    const category = document.getElementById('category-select').value;
    const prefix = isTemplate ? 'TMP' : (categoryPrefixes[category] || '');
    const section = document.getElementById('section_input').value || '…';
    const operation = document.getElementById('operation_input').value || '…';
    document.getElementById('id-preview').textContent = prefix + '-' + section + '-' + operation;
}

updateIdFields();
</script>
<?php endif; ?>
<?php render_footer(); ?>
