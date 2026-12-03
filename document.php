<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/documents.php';

$user = require_permission_allow_gqar('documents');
$db = get_db();

$id = (int) ($_GET['id'] ?? 0);
$doc = document_find($db, $id, $user['organization_id']);

if (!$doc) {
    http_response_code(404);
    render_header(t('doc.not_found'));
    echo '<div class="card">' . h(t('doc.not_found')) . '</div>';
    render_footer();
    exit;
}

// Central synlighedsregel (GQAR-kontraktbegrænsning / kun-godkendt for almindelige
// brugere / fuld adgang for admin/editor/approver) — se document_is_visible() i
// includes/functions.php, det ene sted reglen er defineret.
if (!document_is_visible($user, $doc)) {
    http_response_code(403);
    render_header(t('error.forbidden'));
    echo '<div class="card">' . h(t('error.forbidden')) . '</div>';
    render_footer();
    exit;
}

$renameError = '';
if ($user['role'] === 'admin' && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'rename') {
    $newTitle = trim($_POST['title'] ?? '');
    $newIsTemplate = isset($_POST['is_template']) ? 1 : 0;
    $newRequiresAck = isset($_POST['requires_acknowledgment']) ? 1 : 0;
    if ($newTitle === '') {
        $renameError = t('doc.error.title_required');
    } else {
        $stmt = $db->prepare('UPDATE documents SET title = ?, is_template = ?, requires_acknowledgment = ? WHERE id = ? AND organization_id = ?');
        $stmt->execute([$newTitle, $newIsTemplate, $newRequiresAck, $id, $user['organization_id']]);
        if ($newTitle !== $doc['title']) {
            log_action($id, null, t('doc.log.renamed'), $doc['title'] . ' → ' . $newTitle);
        }
        if ($newIsTemplate !== (int) $doc['is_template']) {
            log_action($id, null, $newIsTemplate ? t('doc.log.marked_template') : t('doc.log.unmarked_template'));
        }
        if ($newRequiresAck !== (int) $doc['requires_acknowledgment']) {
            log_action($id, null, $newRequiresAck ? t('doc.log.ack_required_on') : t('doc.log.ack_required_off'));
        }
        $doc['title'] = $newTitle;
        $doc['is_template'] = $newIsTemplate;
        $doc['requires_acknowledgment'] = $newRequiresAck;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'acknowledge' && $doc['requires_acknowledgment'] && $doc['current_version_id']) {
    $stmt = $db->prepare('
        INSERT IGNORE INTO document_acknowledgments (organization_id, document_id, version_id, user_id, acknowledged_by, method)
        VALUES (?, ?, ?, ?, ?, \'self\')
    ');
    $stmt->execute([$user['organization_id'], $id, $doc['current_version_id'], $user['id'], $user['id']]);
    log_action($id, (int) $doc['current_version_id'], t('doc.log.acknowledged'));
    header('Location: document.php?id=' . $id);
    exit;
}

$rejectError = ($_GET['error'] ?? '') === 'reason_required';
$configApprovalError = ($_GET['error'] ?? '') === 'config_approval_restricted';
$conversionPendingError = ($_GET['error'] ?? '') === 'conversion_pending';

$canApprove = can_approve_documents($user) && (!$doc['is_configuration_item'] || $user['role'] === 'admin');
$canEdit = can_edit_documents($user);
$isQualityPlan = $doc['category'] === 'Leverance-kvalitetsplan';

// Hvilken fane er aktiv — samme mønster som meetings.php/organisation.php's
// ?view=-baserede faner (.tabs/.tab-link/.tab-link-active), bare navngivet "tab" og
// med "dokument" som standard/ugyldig-værdi-fallback. "Rediger"-fanen (besluttet
// 2026-12: redaktør-/admin-handlinger samlet væk fra det rene dokumenthoved) kræver
// $canEdit — forsøger en bruger uden redigerings-ret alligevel at ramme ?tab=rediger
// direkte via URL'en, falder den bare stille tilbage til "dokument" i stedet for en
// fejlmeddelelse, så fanens eksistens ikke afsløres.
$requestedTab = $_GET['tab'] ?? '';
if (in_array($requestedTab, ['versioner', 'log'], true)) {
    $tab = $requestedTab;
} elseif ($requestedTab === 'rediger' && $canEdit) {
    $tab = 'rediger';
} else {
    $tab = 'dokument';
}

$stmt = $db->prepare('
    SELECT v.*, up.name AS uploaded_by_name, ap.name AS approved_by_name, aa.name AS assigned_approver_name
    FROM document_versions v
    JOIN users up ON up.id = v.uploaded_by
    LEFT JOIN users ap ON ap.id = v.approved_by
    LEFT JOIN users aa ON aa.id = v.assigned_approver_id
    WHERE v.document_id = ?
    ORDER BY v.uploaded_at DESC
');
$stmt->execute([$id]);
$versions = $stmt->fetchAll();

// "Nuværende version" skal følge den rent faktisk godkendte version (current_version_id),
// ikke bare den seneste upload — ellers ville en ny version der afventer eller er blevet
// afvist fejlagtigt få det til at se ud som om dokumentet har mistet sin godkendte version.
$currentVersionNumber = null;
if ($doc['current_version_id']) {
    foreach ($versions as $v) {
        if ((int) $v['id'] === (int) $doc['current_version_id']) {
            $currentVersionNumber = $v['version_number'];
            break;
        }
    }
}

// Hvilken version der vises i den indlejrede forhåndsvisning (besluttet 2026-12,
// "Excel-faner"-redesign): den rent faktisk GODKENDTE version (current_version_id) når
// den findes og har en fil, ellers den seneste version med en fil (fx mens dokumentet
// endnu kun er en kladde/afventer sin første godkendelse — så kan opretteren/godkenderen
// stadig se hvad der rent faktisk er uploadet). Viser IKKE en vilkårlig ældre version —
// det åbne spørgsmål om en "Vis"-handling PR. version i historikken er stadig uafklaret
// (se noten på mock-up-canvaset), kun selve downloadet findes allerede pr. version.
$previewVersion = null;
if ($doc['current_version_id']) {
    foreach ($versions as $v) {
        if ((int) $v['id'] === (int) $doc['current_version_id'] && $v['stored_filename']) {
            $previewVersion = $v;
            break;
        }
    }
}
if (!$previewVersion && $versions && $versions[0]['stored_filename']) {
    $previewVersion = $versions[0];
}
$previewMime = $previewVersion ? previewable_mime_type($previewVersion['stored_filename']) : null;

$stmt = $db->prepare('
    SELECT a.*, u.name AS user_name
    FROM audit_log a
    JOIN users u ON u.id = a.user_id
    WHERE a.document_id = ?
    ORDER BY a.created_at DESC
');
$stmt->execute([$id]);
$logEntries = $stmt->fetchAll();

// En "skal" (oprettet uden fil endnu, se upload_version.php's "Jeg har ikke filen klar
// endnu") har HVERKEN en endelig fil ELLER en kildefil at konvertere — adskilt her fra en
// version der AFVENTER asynkron PDF-konvertering (har en kildefil, men endnu ikke en
// stored_filename, se cron_process_conversions.php), som ikke skal vises/behandles som en
// skal (den har jo rent faktisk en fil, den er bare ikke færdigkonverteret endnu).
$isSkeleton = $versions && $versions[0]['status'] === 'Kladde' && !$versions[0]['stored_filename'] && !$versions[0]['source_stored_filename'];

$latestConversion = null;
$isConverting = false;
$conversionFailed = false;
if ($versions && !$versions[0]['stored_filename'] && $versions[0]['source_stored_filename']) {
    $latestConversion = document_version_conversion_status($db, (int) $versions[0]['id']);
    $isConverting = !$latestConversion || in_array($latestConversion['status'], ['Venter', 'I gang'], true);
    $conversionFailed = $latestConversion && $latestConversion['status'] === 'Fejlet';
}

// Dokument-reservation (se includes/functions.php): forhindrer at to personer uafhængigt
// af hinanden begynder at opdatere samme dokument. $checkoutBlocksMe afgør om "Upload ny
// version"-knappen skal skjules for DENNE bruger (reserveret af en ANDEN, og ikke admin).
$isCheckedOut = document_is_checked_out($doc);
$checkedOutByMe = $isCheckedOut && (int) $doc['checked_out_by'] === (int) $user['id'];
$checkoutBlocksMe = document_checkout_blocks_user($doc, $user);
$isDraftReadyToSend = $doc['status'] === 'Kladde' && $versions && $versions[0]['status'] === 'Kladde' && $versions[0]['stored_filename'];

$myAcknowledgment = null;
$ackOverview = null;
if ($doc['requires_acknowledgment'] && $doc['current_version_id']) {
    $stmt = $db->prepare('SELECT * FROM document_acknowledgments WHERE version_id = ? AND user_id = ?');
    $stmt->execute([(int) $doc['current_version_id'], $user['id']]);
    $myAcknowledgment = $stmt->fetch();

    if ($canEdit) {
        $stmt = $db->prepare("
            SELECT u.name, da.created_at
            FROM users u
            LEFT JOIN document_acknowledgments da ON da.version_id = ? AND da.user_id = u.id
            WHERE u.organization_id = ? AND u.active = 1
            ORDER BY (da.id IS NULL) DESC, u.name
        ");
        $stmt->execute([(int) $doc['current_version_id'], $user['organization_id']]);
        $userAckRows = $stmt->fetchAll();

        $stmt = $db->prepare("
            SELECT e.name, m.name AS manager_name, da.created_at, da.context_note
            FROM employees e
            LEFT JOIN users m ON m.id = e.manager_user_id
            LEFT JOIN document_acknowledgments da ON da.version_id = ? AND da.employee_id = e.id
            WHERE e.organization_id = ? AND e.active = 1 AND e.manager_user_id IS NOT NULL
            ORDER BY (da.id IS NULL) DESC, e.name
        ");
        $stmt->execute([(int) $doc['current_version_id'], $user['organization_id']]);
        $employeeAckRows = $stmt->fetchAll();

        $ackOverview = ['users' => $userAckRows, 'employees' => $employeeAckRows];
    }
}

// Én version-række, genbrugt for både de forvalgt synlige versioner og dem der ligger
// bag "Vis X ældre versioner" (se fanen "Versionshistorik" nedenfor) — ordret samme
// felter/handlinger som før "Excel-faner"-redesignet, bare samlet ét sted i stedet for
// at stå direkte i markup'en. Selve detalje-teksten (kommentar/godkendt-af/afvist-af/
// konverteringsstatus/afventer-godkender osv.) bygges via output-buffering, så den
// nøjagtig samme if/elseif-kæde som før kan genbruges uændret, og kun vises bag et
// <details>-udfold, når der rent faktisk ER noget at vise.
$renderVersionRow = function (array $v) use ($db, $doc, $isQualityPlan, $canEdit, $canApprove): void {
    $vMime = $v['stored_filename'] ? previewable_mime_type($v['stored_filename']) : null;
    ?>
    <div class="version-row-compact">
        <div class="version-row-main">
            <span class="<?= status_badge_class($v['status']) ?>"><?= h(status_label($v['status'])) ?></span>
            <strong><?= h(t('doc.version')) ?> <?= h($v['version_number']) ?></strong>
            <span class="muted"><?= h(t('doc.uploaded_by')) ?> <?= h($v['uploaded_by_name']) ?> &middot; <?= h($v['uploaded_at']) ?></span>
        </div>
        <div class="timeline-actions">
            <?php if ($isQualityPlan): ?>
                <a href="quality_plan_detail.php?version_id=<?= (int) $v['id'] ?>"><?= h(t('doc.open_quality_plan')) ?></a>
            <?php endif; ?>
            <?php if ($v['stored_filename'] && !$vMime): ?>
                <!-- Kun et rigtigt Download-link her for filtyper der IKKE kan
                     forhåndsvises (fx en ældre, ikke-konverteret importeret fil) — for
                     forhåndsviselige filer vises i stedet et "Vis"-udfold nedenfor. -->
                <a href="download.php?version_id=<?= (int) $v['id'] ?>"><?= h(t('doc.download')) ?></a>
            <?php endif; ?>
            <?php if ($canEdit && !empty($v['source_stored_filename'])): ?>
                <a href="download_source.php?version_id=<?= (int) $v['id'] ?>"><?= h(t('doc.download_source')) ?></a>
            <?php endif; ?>
            <?php if ($canApprove && $v['status'] === 'Til godkendelse' && $v['stored_filename']): ?>
                <form method="post" action="approve.php" class="inline-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="version_id" value="<?= (int) $v['id'] ?>">
                    <input type="hidden" name="document_id" value="<?= (int) $doc['id'] ?>">
                    <input type="hidden" name="reason" value="">
                    <button type="submit" name="decision" value="approve" class="button-small"><?= h(t('doc.approve')) ?></button>
                    <button type="button" class="button-small button-danger" onclick="rejectVersion(this.form)"><?= h(t('doc.reject')) ?></button>
                </form>
            <?php endif; ?>
        </div>
    </div>
    <?php if ($vMime): ?>
        <!-- Besluttet 2026-12 (efter tilbagemelding: et "Vis"-link der åbnede filen i en
             ny fane fik medarbejdere til at fare vild og i sidste ende lukke hele
             browseren) — "Vis" folder i stedet den samme indlejrede viewer ud HER på
             siden, ligesom Dokument-fanens forhåndsvisning, så brugeren aldrig forlader
             systemet. loading="lazy" (sammen med at <details> er lukket som udgangspunkt)
             er et forsøg på at udskyde selve fil-hentningen til udfoldningen rent faktisk
             klikkes op, så en liste med flere versioner ikke henter alle filerne på én
             gang — understøttelsen heraf varierer dog en smule mellem browsere. -->
        <details class="detail-toggle detail-toggle-block">
            <summary><?= h(t('doc.view')) ?></summary>
            <div class="detail-toggle-content" style="background:transparent; padding:0;">
                <iframe class="doc-preview-frame" style="height:420px;" loading="lazy" src="view_document.php?version_id=<?= (int) $v['id'] ?>" title="<?= h(t('doc.preview.title')) ?> — <?= h(t('doc.version')) ?> <?= h($v['version_number']) ?>"></iframe>
            </div>
        </details>
    <?php endif; ?>
    <?php
    ob_start();
    if ($v['comment']) { ?><p class="muted">"<?= h($v['comment']) ?>"</p><?php }
    if ($v['status'] === 'Afvist' && $v['approved_by_name']) {
        ?><p class="muted"><?= h(t('doc.rejected_by')) ?> <?= h($v['approved_by_name']) ?>, <?= h($v['approved_at']) ?></p>
        <?php if ($v['review_comment']): ?><p class="reject-reason"><?= h(t('doc.reason')) ?>: <?= h($v['review_comment']) ?></p><?php endif;
    } elseif ($v['approved_by_name']) {
        ?><p class="muted"><?= h(t('doc.approved_by')) ?> <?= h($v['approved_by_name']) ?>, <?= h($v['approved_at']) ?></p>
        <?php if ($v['review_comment']): ?><p class="muted"><?= h(t('doc.note')) ?>: <?= h($v['review_comment']) ?></p><?php endif;
    } elseif ($v['original_approver'] || $v['original_approval_date']) {
        ?><p class="muted"><?= h(t('doc.original_approval')) ?><?= $v['original_approver'] ? ' ' . h($v['original_approver']) : '' ?><?= $v['original_approval_date'] ? ', ' . format_date($v['original_approval_date']) : '' ?></p>
        <?php if ($v['import_source_reference']): ?><p class="muted"><?= h(t('doc.import_source')) ?> <?= h($v['import_source_reference']) ?></p><?php endif;
    } elseif (!$v['stored_filename'] && $v['source_stored_filename']) {
        $vConversion = document_version_conversion_status($db, (int) $v['id']);
        if ($vConversion && $vConversion['status'] === 'Fejlet') { ?><p class="muted"><?= h(t('doc.conversion_failed.version_note')) ?></p><?php }
        else { ?><p class="muted"><?= h(t('doc.converting.version_note')) ?></p><?php }
    } elseif ($v['assigned_approver_name']) {
        ?><p class="muted"><?= h(t('doc.awaiting_approval')) ?> <?= h($v['assigned_approver_name']) ?></p><?php
    } elseif ($v['status'] === 'Kladde' && !$v['stored_filename']) {
        ?><p class="muted"><?= h(t('doc.skeleton.version_note')) ?></p><?php
    }
    $versionDetailHtml = ob_get_clean();
    if (trim($versionDetailHtml) !== ''):
        ?>
        <details class="detail-toggle">
            <summary><?= h(t('doc.show_details')) ?></summary>
            <div class="detail-toggle-content"><?= $versionDetailHtml ?></div>
        </details>
    <?php endif;
};

// Samme idé som ovenfor, for aktivitetsloggens rækker — "detaljer" dækker her kun den
// fritekst (`details`), der kan være ret lang, og som i dag altid blev vist i klartekst
// lige efter selve handlingen.
$renderLogRow = function (array $entry): void {
    ?>
    <div class="log-row-compact">
        <p><strong><?= h($entry['user_name']) ?></strong> — <?= h($entry['action']) ?></p>
        <p class="muted"><?= h($entry['created_at']) ?></p>
    </div>
    <?php if ($entry['details']): ?>
        <details class="detail-toggle">
            <summary><?= h(t('doc.show_details')) ?></summary>
            <div class="detail-toggle-content"><p class="muted"><?= h($entry['details']) ?></p></div>
        </details>
    <?php endif;
};

render_header($doc['title']);
?>
<p class="breadcrumb"><a href="index.php"><?= h(t('nav.documents')) ?></a> &raquo; <?= h(category_label($doc['category'])) ?> &raquo; <?= h($doc['doc_number']) ?></p>

<?php if ($rejectError): ?>
    <p class="alert alert-danger"><?= h(t('doc.reject_error_banner')) ?></p>
<?php endif; ?>
<?php if ($configApprovalError): ?>
    <p class="alert alert-danger"><?= h(t('doc.config_approval_restricted')) ?></p>
<?php endif; ?>
<?php if ($renameError): ?>
    <p class="alert alert-danger"><?= h($renameError) ?></p>
<?php endif; ?>
<?php if (($_GET['msg'] ?? '') === 'sent_for_approval'): ?>
    <p class="alert alert-success"><?= h(t('sendforapproval.msg.sent')) ?></p>
<?php endif; ?>
<?php if (($_GET['msg'] ?? '') === 'queued_for_conversion'): ?>
    <p class="alert alert-success"><?= h(t('doc.msg.queued_for_conversion')) ?></p>
<?php endif; ?>
<?php if ($conversionPendingError): ?>
    <p class="alert alert-danger"><?= h(t('doc.error.conversion_pending')) ?></p>
<?php endif; ?>

<?php if ($isSkeleton): ?>
    <div class="alert alert-warning" style="display:flex; gap:12px; align-items:flex-start;">
        <span>⚠</span>
        <div>
            <strong><?= h(t('doc.skeleton.title')) ?></strong>
            <p style="margin:4px 0 0;"><?= h(t('doc.skeleton.intro')) ?></p>
        </div>
    </div>
<?php endif; ?>
<?php if ($isConverting): ?>
    <div class="alert alert-warning" style="display:flex; gap:12px; align-items:flex-start;">
        <span>⏳</span>
        <div>
            <strong><?= h(t('doc.converting.title')) ?></strong>
            <p style="margin:4px 0 0;"><?= h(t('doc.converting.intro')) ?></p>
        </div>
    </div>
<?php endif; ?>
<?php if ($conversionFailed): ?>
    <div class="alert alert-danger" style="display:flex; gap:12px; align-items:flex-start;">
        <span>⚠</span>
        <div>
            <strong><?= h(t('doc.conversion_failed.title')) ?></strong>
            <p style="margin:4px 0 0;"><?= h(t('doc.conversion_failed.intro')) ?></p>
        </div>
    </div>
<?php endif; ?>

<?php if ($isCheckedOut): ?>
    <div class="alert <?= $checkedOutByMe ? 'alert-success' : 'alert-warning' ?>" style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap;">
        <span>
            <?= $checkedOutByMe
                ? h(t('doc.checkout.badge_you', ['date' => format_date($doc['checked_out_at'])]))
                : h(t('doc.checkout.badge_other', ['name' => $doc['checked_out_by_name'], 'date' => format_date($doc['checked_out_at'])])) ?>
        </span>
        <?php if ($checkedOutByMe): ?>
            <form method="post" action="cancel_checkout.php" class="inline-form">
    <?= csrf_field() ?>
                <input type="hidden" name="document_id" value="<?= (int)$doc['id'] ?>">
                <button type="submit" class="button-small button-secondary"><?= h(t('doc.checkout.cancel')) ?></button>
            </form>
        <?php elseif ($user['role'] === 'admin'): ?>
            <form method="post" action="force_release_checkout.php" class="inline-form" onsubmit="return confirm('<?= h(t('doc.checkout.force_release_confirm')) ?>
');">
    <?= csrf_field() ?>
                <input type="hidden" name="document_id" value="<?= (int)$doc['id'] ?>">
                <button type="submit" class="button-small button-danger"><?= h(t('doc.checkout.force_release')) ?></button>
            </form>
        <?php endif; ?>
    </div>
<?php endif; ?>

<div class="card">
    <div class="tabs" style="margin: -20px -24px 10px; padding: 0 24px;">
        <a href="document.php?id=<?= (int) $doc['id'] ?>&tab=dokument" class="tab-link <?= $tab === 'dokument' ? 'tab-link-active' : '' ?>"><?= h(t('doc.tab.document')) ?></a>
        <a href="document.php?id=<?= (int) $doc['id'] ?>&tab=versioner" class="tab-link <?= $tab === 'versioner' ? 'tab-link-active' : '' ?>"><?= h(t('doc.tab.versions')) ?></a>
        <a href="document.php?id=<?= (int) $doc['id'] ?>&tab=log" class="tab-link <?= $tab === 'log' ? 'tab-link-active' : '' ?>"><?= h(t('doc.tab.log')) ?></a>
        <?php if ($canEdit): ?>
            <a href="document.php?id=<?= (int) $doc['id'] ?>&tab=rediger" class="tab-link <?= $tab === 'rediger' ? 'tab-link-active' : '' ?>"><?= h(t('doc.tab.edit')) ?></a>
        <?php endif; ?>
    </div>

    <?php if ($tab === 'dokument'): ?>
        <div class="doc-header" style="margin-bottom:8px;">
            <div>
                <h1><?= h($doc['title']) ?><?php if ($doc['is_template']): ?> <span class="template-badge"><?= h(t('doc.template_badge')) ?></span><?php endif; ?></h1>
                <p class="muted"><?= h($doc['doc_number']) ?> &middot; <?= h(category_label($doc['category'])) ?><?= $doc['iso_clause'] ? ' &middot; ' . h($doc['iso_clause']) : '' ?></p>
            </div>
            <span style="display:flex; align-items:center; gap:6px;">
                <span class="<?= status_badge_class($doc['status']) ?>"><?= h(status_label($doc['status'])) ?></span>
                <?php if ($isSkeleton): ?><span class="badge badge-neutral"><?= h(t('doc.skeleton.badge')) ?></span><?php endif; ?>
                <?php if ($isConverting): ?><span class="badge badge-neutral"><?= h(t('doc.converting.badge')) ?></span><?php endif; ?>
                <?php if ($conversionFailed): ?><span class="badge badge-danger"><?= h(t('doc.conversion_failed.badge')) ?></span><?php endif; ?>
            </span>
        </div>

        <!-- Meta-grid'en (ejer/næste revision/version m.fl.) viste før altid alle felter
             fuldt udfoldet. Bag "Vis flere detaljer" nu (godkendt mock-up, 2026-12) — selve
             felterne/den betingede logik er UÆNDRET. -->
        <details class="detail-toggle detail-toggle-block">
            <summary><?= h(t('doc.show_more_details')) ?></summary>
            <div class="detail-toggle-content">
                <div class="meta-grid" style="border-top:none; padding-top:0;">
                    <div><p class="meta-label"><?= h(t('doc.owner')) ?></p><p><?= h($doc['owner_name']) ?></p></div>
                    <div><p class="meta-label"><?= h(t('doc.next_review')) ?></p><p><?= format_date($doc['next_review_date']) ?></p></div>
                    <div><p class="meta-label"><?= h(t('doc.current_version')) ?></p><p><?= h($currentVersionNumber ?? '0.0') ?></p></div>
                    <?php if ($doc['is_configuration_item']): ?>
                        <div><p class="meta-label"><?= h(t('doc.config_item')) ?></p><p><?= h(t('common.yes')) ?><?= $doc['baseline_reference'] ? ' — ' . h($doc['baseline_reference']) : '' ?></p></div>
                    <?php endif; ?>
                    <?php if ($doc['section'] || $doc['operation']): ?>
                        <div><p class="meta-label"><?= h(t('doc.section_operation')) ?></p><p><?= h($doc['section'] ?: '—') ?> / <?= h($doc['operation'] ?: '—') ?></p></div>
                    <?php endif; ?>
                    <?php if ($doc['is_imported']): ?>
                        <div><p class="meta-label"><?= h(t('doc.imported')) ?></p><p><?= h(t('common.yes')) ?><?= $doc['original_issue_date'] ? ' — ' . format_date($doc['original_issue_date']) : '' ?></p></div>
                    <?php endif; ?>
                </div>
            </div>
        </details>

        <?php if ($isQualityPlan && $versions): ?>
            <!-- "Åbn kvalitetsplan" er bevidst IKKE flyttet til Rediger-fanen (besluttet
                 2026-12, sammen med Lennart) — det er reelt en VISNINGS-handling (alle der
                 kan se dokumentet må klikke den i dag), ikke en redaktør-handling, selvom
                 den tidligere stod i samme knaprække som de rigtige redaktør-handlinger. -->
            <div class="button-row" style="margin-top:8px;">
                <a class="button" href="quality_plan_detail.php?version_id=<?= (int)$versions[0]['id'] ?>"><?= h(t('doc.open_quality_plan')) ?></a>
            </div>
        <?php endif; ?>

        <div class="doc-preview-wrap">
            <h2 style="font-size:13px; margin:0 0 6px;"><?= h(t('doc.preview.title')) ?></h2>
            <?php if ($previewVersion && $previewMime): ?>
                <iframe class="doc-preview-frame" loading="lazy" src="view_document.php?version_id=<?= (int) $previewVersion['id'] ?>" title="<?= h(t('doc.preview.title')) ?>"></iframe>
                <p class="muted" style="margin-top:8px; font-size:12.5px;"><?= h(t('doc.preview.showing_version', ['version' => $previewVersion['version_number']])) ?></p>
            <?php elseif ($previewVersion): ?>
                <!-- Eneste sted "Download seneste version"-knappen reelt stadig er nødvendig
                     (besluttet 2026-12): en fil der ikke kan forhåndsvises (fx en ældre,
                     ikke-konverteret importeret docx/xlsx) har ingen anden vej til filen,
                     nu hvor den generelle Download-knap er fjernet. -->
                <p class="muted">
                    <?= h(t('doc.preview.unsupported_type')) ?>
                    <a href="download.php?version_id=<?= (int) $previewVersion['id'] ?>"><?= h(t('doc.download')) ?></a>
                </p>
            <?php else: ?>
                <p class="muted"><?= h(t('doc.preview.none')) ?></p>
            <?php endif; ?>
        </div>

    <?php elseif ($tab === 'versioner'): ?>
        <?php if (!$versions): ?>
            <p class="muted"><?= h(t('doc.no_versions')) ?></p>
        <?php else: ?>
            <?php
            $visibleVersions = array_slice($versions, 0, 2);
            $hiddenVersions = array_slice($versions, 2);
            ?>
            <?php foreach ($visibleVersions as $v): ?>
                <div class="version-list-row"><?php $renderVersionRow($v); ?></div>
            <?php endforeach; ?>
            <?php if ($hiddenVersions): ?>
                <details class="detail-toggle detail-toggle-block">
                    <summary><?= h(t('doc.show_older_versions', [
                        'count' => count($hiddenVersions),
                        'word' => count($hiddenVersions) === 1 ? t('doc.version_word_singular') : t('doc.version_word_plural'),
                    ])) ?></summary>
                    <div class="detail-toggle-content" style="background:transparent; padding:0;">
                        <?php foreach ($hiddenVersions as $v): ?>
                            <div class="version-list-row"><?php $renderVersionRow($v); ?></div>
                        <?php endforeach; ?>
                    </div>
                </details>
            <?php endif; ?>
        <?php endif; ?>

    <?php elseif ($tab === 'log'): ?>
        <?php if (!$logEntries): ?>
            <p class="muted"><?= h(t('doc.no_log')) ?></p>
        <?php else: ?>
            <?php
            $visibleLog = array_slice($logEntries, 0, 3);
            $hiddenLog = array_slice($logEntries, 3);
            ?>
            <?php foreach ($visibleLog as $entry): ?>
                <div class="version-list-row"><?php $renderLogRow($entry); ?></div>
            <?php endforeach; ?>
            <?php if ($hiddenLog): ?>
                <details class="detail-toggle detail-toggle-block">
                    <summary><?= h(t('doc.show_older_log', [
                        'count' => count($hiddenLog),
                        'word' => count($hiddenLog) === 1 ? t('doc.log_word_singular') : t('doc.log_word_plural'),
                    ])) ?></summary>
                    <div class="detail-toggle-content" style="background:transparent; padding:0;">
                        <?php foreach ($hiddenLog as $entry): ?>
                            <div class="version-list-row"><?php $renderLogRow($entry); ?></div>
                        <?php endforeach; ?>
                    </div>
                </details>
            <?php endif; ?>
        <?php endif; ?>

    <?php elseif ($tab === 'rediger' && $canEdit): ?>
        <!-- Besluttet 2026-12 (sammen med Lennart, efter at Dokument-fanen blev oplevet
             som rodet): alt redaktør-/admin-handling samlet her, væk fra det rene
             dokumenthoved. Helt skjult for brugere uden redigerings-ret — både selve
             fanebjælke-linket OG denne gren er gatet på $canEdit (se $tab-beregningen
             foroven, der falder stille tilbage til "dokument" for en direkte URL uden
             retten). -->
        <?php if ($user['role'] === 'admin'): ?>
            <div class="form-section">
                <p class="form-section-label"><?= h(t('doc.edit.properties_heading')) ?></p>
                <form method="post" class="inline-grid-form" style="max-width:620px;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="rename">
                    <label style="margin-bottom:0;">
                        <?= h(t('doc.field.title_label')) ?>
                        <input type="text" name="title" value="<?= h($doc['title']) ?>" style="font-size:14px; padding:9px 11px;">
                    </label>
                    <label style="display:flex; align-items:center; gap:6px; font-size:12.5px; font-weight:400; margin:0;">
                        <input type="checkbox" name="is_template" value="1" style="width:auto;" <?= $doc['is_template'] ? 'checked' : '' ?>>
                        <?= h(t('doc.field.is_template')) ?>
                    </label>
                    <label style="display:flex; align-items:center; gap:6px; font-size:12.5px; font-weight:400; margin:0;">
                        <input type="checkbox" name="requires_acknowledgment" value="1" style="width:auto;" <?= $doc['requires_acknowledgment'] ? 'checked' : '' ?>>
                        <?= h(t('doc.field.requires_acknowledgment')) ?>
                    </label>
                    <button type="submit" class="button-small button-secondary" style="align-self:center;"><?= h(t('doc.rename_save')) ?></button>
                </form>
            </div>
        <?php endif; ?>

        <?php if ($isSkeleton): ?>
            <div class="form-section">
                <div style="border:1.5px dashed #d7a93e; border-radius:8px; padding:18px; display:flex; flex-direction:column; align-items:center; gap:8px; text-align:center; background:#fffaf0;">
                    <p style="margin:0; font-size:13.5px; color:#8a6a1e;"><?= h(t('doc.skeleton.no_file')) ?></p>
                    <a class="button" href="send_for_approval.php?id=<?= (int)$doc['id'] ?>"><?= h(t('doc.skeleton.attach_file')) ?></a>
                </div>
            </div>
        <?php endif; ?>

        <div class="form-section">
            <p class="form-section-label"><?= h(t('doc.edit.actions_heading')) ?></p>
            <div class="button-row">
                <?php if ($isDraftReadyToSend && !$isSkeleton): ?>
                    <a class="button" href="send_for_approval.php?id=<?= (int)$doc['id'] ?>"><?= h(t('sendforapproval.action')) ?></a>
                <?php endif; ?>
                <?php if (!$checkoutBlocksMe): ?>
                    <a class="button button-secondary" href="<?= $isQualityPlan ? 'new_quality_plan.php' : 'upload_version.php' ?>?document_id=<?= (int)$doc['id'] ?>"><?= h(t('doc.upload_new_version')) ?></a>
                <?php endif; ?>
                <?php if (!$isCheckedOut): ?>
                    <form method="post" action="checkout_document.php" class="inline-form">
            <?= csrf_field() ?>
                        <input type="hidden" name="document_id" value="<?= (int)$doc['id'] ?>">
                        <button type="submit" class="button button-secondary"><?= h(t('doc.checkout.reserve')) ?></button>
                    </form>
                <?php endif; ?>
                <?php if ($user['role'] === 'admin'): ?>
                    <form method="post" action="delete_document.php" class="inline-form"
                          onsubmit="return confirm('<?= h(t('doc.delete_confirm')) ?>
');">
            <?= csrf_field() ?>
                        <input type="hidden" name="document_id" value="<?= (int)$doc['id'] ?>">
                        <button type="submit" class="button-secondary button-danger"><?= h(t('doc.delete')) ?></button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php if ($doc['requires_acknowledgment'] && $doc['current_version_id']): ?>
<h2><?= h(t('doc.acknowledge.title')) ?></h2>
<div class="card">
    <?php if ($myAcknowledgment): ?>
        <p><span class="badge badge-success"><?= h(t('doc.acknowledge.confirmed')) ?></span>
            <span class="muted"> — <?= h($myAcknowledgment['created_at']) ?></span></p>
    <?php else: ?>
        <p class="muted"><?= h(t('doc.acknowledge.intro')) ?></p>
        <form method="post" class="inline-form">
    <?= csrf_field() ?>
            <input type="hidden" name="action" value="acknowledge">
            <button type="submit"><?= h(t('doc.acknowledge.button')) ?></button>
        </form>
    <?php endif; ?>

    <?php if ($ackOverview): ?>
        <h3 style="margin-top:18px; font-size:14px;"><?= h(t('doc.acknowledge.overview_title')) ?></h3>
        <table class="doc-table">
            <thead><tr>
                <th><?= h(t('doc.acknowledge.col.name')) ?></th>
                <th><?= h(t('doc.acknowledge.col.status')) ?></th>
                <th><?= h(t('doc.acknowledge.col.note')) ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($ackOverview['users'] as $row): ?>
                <tr>
                    <td><?= h($row['name']) ?></td>
                    <td>
                        <?php if ($row['created_at']): ?>
                            <span class="badge badge-success"><?= h(t('doc.acknowledge.confirmed')) ?></span> <span class="muted"><?= h(format_date($row['created_at'])) ?></span>
                        <?php else: ?>
                            <span class="badge badge-neutral"><?= h(t('doc.acknowledge.pending')) ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="muted">—</td>
                </tr>
            <?php endforeach; ?>
            <?php foreach ($ackOverview['employees'] as $row): ?>
                <tr>
                    <td><?= h($row['name']) ?> <span class="muted" style="font-size:12px;">(<?= h(t('doc.acknowledge.via_manager')) ?> <?= h($row['manager_name']) ?>)</span></td>
                    <td>
                        <?php if ($row['created_at']): ?>
                            <span class="badge badge-success"><?= h(t('doc.acknowledge.confirmed')) ?></span> <span class="muted"><?= h(format_date($row['created_at'])) ?></span>
                        <?php else: ?>
                            <span class="badge badge-neutral"><?= h(t('doc.acknowledge.pending')) ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="muted"><?= $row['context_note'] ? h($row['context_note']) : '—' ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$ackOverview['users'] && !$ackOverview['employees']): ?>
                <tr><td colspan="3" class="muted"><?= h(t('doc.acknowledge.overview_empty')) ?></td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
<?php endif; ?>

<script>
function rejectVersion(form) {
    var reason = prompt('<?= addslashes(t('doc.reject_prompt')) ?>');
    if (reason === null) {
        return;
    }
    if (reason.trim() === '') {
        alert('<?= addslashes(t('doc.reject_required')) ?>');
        return;
    }
    form.reason.value = reason.trim();
    var decisionField = document.createElement('input');
    decisionField.type = 'hidden';
    decisionField.name = 'decision';
    decisionField.value = 'reject';
    form.appendChild(decisionField);
    form.submit();
}
</script>
<?php render_footer(); ?>
