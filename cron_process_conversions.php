<?php

/**
 * Cron-job der behandler den asynkrone PDF-konverteringskø (conversion_queue, se
 * migrations/023_konverteringskoe.sql) — selve konverteringen af en uploadet Word-/
 * Excel-fil er flyttet HERHEN fra den synkrone upload-forespørgsel (besluttet
 * 2026-12-02, se CLAUDE.md/memory), fordi en LibreOffice-konvertering kan tage alt fra
 * 2 til ca. 180 sekunder — uforudsigeligt, og langt forbi webhotellets egen PHP-tidsgrænse
 * (max_execution_time) for en almindelig sideforespørgsel. Dette script køres i stedet
 * uafhængigt af enhver web-forespørgsel, via en cPanel-cronjob (se note nederst i denne
 * fil), og er derfor ikke underlagt den samme tidsgrænse.
 *
 * KUN til CLI-brug — afviser eksplicit at blive kaldt som en almindelig webside, da det
 * ellers (ligesom den oprindelige synkrone kode) ville kunne rammes af den samme
 * tidsgrænse, vi netop prøver at undgå.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("Dette script må kun køres fra kommandolinjen (cron), ikke som en webside.\n");
}

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/documents.php';

// Ikke-blokerende selv-lås: forhindrer at to cron-tick (fx hvis en kørsel tager længere
// end cron-intervallet på 1 minut) kører SAMTIDIG og behandler de samme køer parallelt.
// Non-blocking (LOCK_NB) — rammer vi en kørsel der allerede er i gang, afslutter denne
// kørsel med det samme i stedet for at vente i kø (næste cron-tick, typisk om under et
// minut, forsøger igen).
$lockHandle = fopen(sys_get_temp_dir() . '/qms_conversion_cron.lock', 'c');
if ($lockHandle === false || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
    echo "En anden kørsel er allerede i gang - afslutter.\n";
    exit(0);
}

// Maks. antal forsøg pr. konvertering, før den opgives permanent (i stedet for at blive
// ved med at forsøge en fil, der reelt er korrupt/ukonverterbar, ved hvert cron-tick i
// det uendelige).
const MAX_CONVERSION_ATTEMPTS = 3;

// Selvhelbredende oprydning: en række der har stået i 'I gang' i mere end 10 minutter må
// stamme fra en kørsel, der blev afbrudt midtvejs (fx webhotellet, der dræbte selve
// cron-processen) — sat tilbage til 'Venter', så den bliver forsøgt igen, i stedet for at
// blive hængende i 'I gang' for evigt.
$db = get_db();
$stmt = $db->prepare("UPDATE conversion_queue SET status = 'Venter' WHERE status = 'I gang' AND started_at < DATE_SUB(NOW(), INTERVAL 10 MINUTE)");
$stmt->execute();

$stmt = $db->prepare("SELECT * FROM conversion_queue WHERE status = 'Venter' ORDER BY id ASC");
$stmt->execute();
$pending = $stmt->fetchAll();

foreach ($pending as $queueItem) {
    $queueId = (int) $queueItem['id'];
    $versionId = (int) $queueItem['document_version_id'];
    $organizationId = (int) $queueItem['organization_id'];

    $stmt = $db->prepare('UPDATE conversion_queue SET status = ?, attempts = attempts + 1, started_at = NOW() WHERE id = ?');
    $stmt->execute(['I gang', $queueId]);

    $stmt = $db->prepare('
        SELECT v.*, d.title AS doc_title, d.doc_number, d.organization_id AS doc_organization_id, u.name AS uploaded_by_name
        FROM document_versions v
        JOIN documents d ON d.id = v.document_id
        JOIN users u ON u.id = v.uploaded_by
        WHERE v.id = ?
    ');
    $stmt->execute([$versionId]);
    $version = $stmt->fetch();

    if (!$version || !$version['source_stored_filename']) {
        // Versionen (eller dens kildefil) findes ikke længere — fx slettet imens den stod
        // i køen. Intet at konvertere; marker som fejlet i stedet for at blive ved med at
        // forsøge.
        $stmt = $db->prepare("UPDATE conversion_queue SET status = 'Fejlet', error_message = ?, finished_at = NOW() WHERE id = ?");
        $stmt->execute(['Dokumentversionen eller dens kildefil findes ikke længere.', $queueId]);
        continue;
    }

    $sourcePath = UPLOAD_DIR . $version['source_stored_filename'];
    $conversion = convert_office_file_to_pdf($sourcePath, UPLOAD_DIR);

    if (!$conversion['ok']) {
        $attemptsSoFar = (int) $queueItem['attempts'] + 1;
        $permanentlyFailed = $attemptsSoFar >= MAX_CONVERSION_ATTEMPTS;

        $stmt = $db->prepare("UPDATE conversion_queue SET status = ?, error_message = ?, finished_at = ? WHERE id = ?");
        $stmt->execute([
            $permanentlyFailed ? 'Fejlet' : 'Venter',
            substr($conversion['error'] ?? '', 0, 255),
            $permanentlyFailed ? date('Y-m-d H:i:s') : null,
            $queueId,
        ]);

        if ($permanentlyFailed) {
            $logStmt = $db->prepare('INSERT INTO audit_log (organization_id, document_id, version_id, user_id, action, details, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())');
            $logStmt->execute([
                $organizationId, (int) $version['document_id'], $versionId, (int) $version['uploaded_by'],
                'PDF-konvertering fejlede',
                'Automatisk PDF-konvertering af "' . $version['source_original_filename'] . '" fejlede efter ' . $attemptsSoFar . ' forsøg: ' . ($conversion['error'] ?? ''),
            ]);
        }
        continue;
    }

    // Samme navngivningsmønster som den tidligere synkrone konvertering (se
    // includes/documents.php's document_process_uploaded_file()): et nyt, tilfældigt
    // filnavn for selve PDF'en, og et pænt visningsnavn afledt af kildefilens eget navn.
    $pdfStoredName = generate_stored_filename($organizationId, 'pdf');
    if (!rename($conversion['pdf_path'], UPLOAD_DIR . $pdfStoredName)) {
        $stmt = $db->prepare("UPDATE conversion_queue SET status = 'Fejlet', error_message = ?, finished_at = NOW() WHERE id = ?");
        $stmt->execute(['Kunne ikke omdøbe den konverterede PDF-fil.', $queueId]);
        continue;
    }
    $pdfOriginalFilename = pathinfo($version['source_original_filename'], PATHINFO_FILENAME) . '.pdf';

    $stmt = $db->prepare('UPDATE document_versions SET stored_filename = ?, original_filename = ? WHERE id = ?');
    $stmt->execute([$pdfStoredName, $pdfOriginalFilename, $versionId]);

    $stmt = $db->prepare("UPDATE conversion_queue SET status = 'Færdig', finished_at = NOW() WHERE id = ?");
    $stmt->execute([$queueId]);

    $logStmt = $db->prepare('INSERT INTO audit_log (organization_id, document_id, version_id, user_id, action, details, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())');
    $logStmt->execute([
        $organizationId, (int) $version['document_id'], $versionId, (int) $version['uploaded_by'],
        'PDF konverteret',
        'Automatisk PDF-konvertering af "' . $version['source_original_filename'] . '" fuldført.',
    ]);

    // Godkenderen underrettes først NU, når filen rent faktisk er klar til at blive
    // godkendt (se upload_version.php/send_for_approval.php, der bevidst UDSKØD denne
    // underretning til her, hvis en konvertering stod i kø) — kun relevant hvis versionen
    // rent faktisk afventer godkendelse hos en allerede tildelt godkender (ikke en kladde).
    if ($version['status'] === 'Til godkendelse' && $version['assigned_approver_id']) {
        $stmt = $db->prepare("SELECT id, name, email FROM users WHERE id = ? AND active = 1");
        $stmt->execute([(int) $version['assigned_approver_id']]);
        $approver = $stmt->fetch();

        if ($approver) {
            require_once __DIR__ . '/includes/notifications.php';
            $knownVersionNumber = $version['version_number'] !== '0.0' ? $version['version_number'] : '';
            notify_assigned_approver(
                $approver,
                (int) $version['document_id'],
                $version['doc_title'],
                $version['doc_number'],
                $knownVersionNumber,
                $version['uploaded_by_name']
            );
        }
    }
}

flock($lockHandle, LOCK_UN);
fclose($lockHandle);

echo "Færdig - behandlede " . count($pending) . " ventende konvertering(er).\n";

// Opsætning af selve cron-jobet (cPanel -> Cron Jobs), gøres manuelt af Lennart:
// Kør hvert minut, kommando (tilpas sti til den rigtige PHP-CLI-binary og filsti på
// webhotellet):
//   */1 * * * * /usr/local/bin/php /home/<cpanel-bruger>/public_html/qms/cron_process_conversions.php >> /home/<cpanel-bruger>/qms_conversion_cron.log 2>&1
