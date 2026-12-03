<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/documents.php';

// Indlejret forhåndsvisning af en dokumentversion (besluttet 2026-12, "Excel-faner"-
// redesign af document.php) — en <iframe> på dokumentsiden peger herpå. Parallel til
// download.php (samme opslag, samme centrale synlighedsregel), men sender filen som
// "inline" i stedet for at tvinge en download, se stream_file_inline() i
// includes/documents.php. Logger BEVIDST ikke en audit_log-linje her (i modsætning til
// download.php) — en forhåndsvisning sker ved hvert sidevisning af dokumentet og ville
// drukne resten af aktivitetsloggen; selve downloadet er stadig logget som i dag.
$user = require_permission_allow_gqar('documents');
$db = get_db();

$versionId = (int) ($_GET['version_id'] ?? 0);
$version = document_version_find($db, $versionId, $user['organization_id']);

if (!$version) {
    http_response_code(404);
    exit('Filen blev ikke fundet.');
}

// Samme centrale synlighedsregel som download.php (document_is_visible() i
// includes/functions.php) — en direkte version_id-URL må ikke kunne omgå den.
$docForVisibility = [
    'status' => $version['document_status'],
    'is_configuration_item' => $version['is_configuration_item'],
    'baseline_reference' => $version['baseline_reference'],
];
if (!document_is_visible($user, $docForVisibility)) {
    http_response_code(403);
    exit(t('error.forbidden'));
}

$path = UPLOAD_DIR . $version['stored_filename'];
if (!is_file($path)) {
    http_response_code(404);
    exit('Filen mangler på serveren.');
}

$mimeType = previewable_mime_type($version['stored_filename']);
if (!$mimeType) {
    http_response_code(415);
    exit(t('doc.preview.unsupported_type'));
}

stream_file_inline($path, $mimeType);
