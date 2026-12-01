<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/documents.php';

// Kildefilen (den oprindelige Word-/Excel-fil, før automatisk PDF-konvertering) er
// bevidst strengere afgrænset end selve download.php: den er KUN til redigeringsbrug,
// og vises derfor kun til dem der må redigere dokumenter (can_edit_documents()-reglen,
// samme gate som "Upload ny version"-knappen på document.php) — ALDRIG til GQAR
// (require_permission(), ikke require_permission_allow_gqar()), og heller ikke til
// almindelige brugere, uanset dokumentets status.
$user = require_permission('documents', 'edit');
$db = get_db();

$versionId = (int) ($_GET['version_id'] ?? 0);
$version = document_version_find($db, $versionId, $user['organization_id']);

if (!$version || !$version['source_stored_filename']) {
    http_response_code(404);
    exit(t('doc.not_found'));
}

$path = UPLOAD_DIR . $version['source_stored_filename'];
if (!is_file($path)) {
    http_response_code(404);
    exit('Filen mangler på serveren.');
}

log_action($version['document_id'], $version['id'], 'Kildefil downloadet');

stream_file_download($path, $version['source_original_filename']);
