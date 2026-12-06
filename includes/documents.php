<?php

/**
 * Dokument-repository: ét sted for de forespørgsler mod `documents`, der ellers var
 * genskrevet i flere scriptfiler (index.php, document.php, new_audit.php, new_case.php).
 * Dette er det første skridt i at flytte forretnings-/dataadgangslogik ud af
 * scriptfilerne og ind i et rigtigt data-/servicelag, modul for modul — "dokumenter" er
 * det første modul. Ren SQL-indkapsling her; en side (fx document.php) beslutter selv
 * hvad den vil gøre med resultatet (404 vs. 403, rendering osv.).
 *
 * home.php's dashboard-statistik er bevidst urørt (se CLAUDE.md/document_stats()
 * nedenfor) — den beregner et andet sæt tal på en anden måde pr. rolle.
 *
 * document_version_find() og stream_file_download() nedenfor er version-centrerede
 * (document_versions, ikke documents) og blev tilføjet senere, da download.php og
 * download_template.php viste sig at have ordret identisk opslags- og
 * fil-stream-kode. De bærer bevidst ikke selv nogen autorisationslogik —
 * document_is_visible()-tjekket og "forældet version"-advarslen i download.php er
 * IKKE flyttet herind, fordi download_template.php ikke bruger den regel og en delt
 * funktion derfor ikke skal vide noget om den.
 */

require_once __DIR__ . '/functions.php';

/**
 * Henter ét dokument ved id, inden for brugerens organisation. Returnerer null hvis
 * dokumentet ikke findes (eller hører til en anden organisation). Tjekker IKKE
 * document_is_visible() selv — kaldestedet skal selv kalde den efterfølgende, fordi
 * et "findes ikke" (404) og et "må ikke ses" (403) er to forskellige svar til brugeren.
 */
function document_find(PDO $db, int $id, int $organizationId): ?array {
    $stmt = $db->prepare('
        SELECT d.*, u.name AS owner_name, co.name AS checked_out_by_name
        FROM documents d
        JOIN users u ON u.id = d.owner_id
        LEFT JOIN users co ON co.id = d.checked_out_by
        WHERE d.id = ? AND d.organization_id = ?
    ');
    $stmt->execute([$id, $organizationId]);
    $doc = $stmt->fetch();
    return $doc ?: null;
}

/**
 * Dokumentlisten til dokumentoversigten (index.php): søgning, kategori-/status-filtre,
 * skabelon-til/fra, og den centrale synlighedsregel (document_visibility_sql()).
 *
 * $filters-nøgler (alle valgfrie):
 *   search        (string)  fritekst mod titel/dok-nr.
 *   categories    (string[]) kategori-værdier, OR'et sammen
 *   statuses      (string[]) status-værdier, OR'et sammen
 *   showTemplates (bool)    vis skabeloner med (ellers udelukket)
 *   sortColumn    (string)  en allerede valideret SQL-kolonne (fx 'd.title') —
 *                           kaldestedet er ansvarlig for whitelisting mod brugerinput,
 *                           denne funktion sætter den rå streng direkte ind i SQL'en
 *   sortDirection (string)  'ASC' eller 'DESC'
 */
function document_list(PDO $db, array $user, array $filters = []): array {
    $sql = "SELECT d.*, u.name AS owner_name, co.name AS checked_out_by_name,
        NOT EXISTS (SELECT 1 FROM document_versions v WHERE v.document_id = d.id AND v.stored_filename IS NOT NULL) AS no_file
        FROM documents d
        JOIN users u ON u.id = d.owner_id
        LEFT JOIN users co ON co.id = d.checked_out_by
        WHERE d.organization_id = ?";
    $params = [$user['organization_id']];

    $search = trim($filters['search'] ?? '');
    if ($search !== '') {
        $sql .= ' AND (d.title LIKE ? OR d.doc_number LIKE ?)';
        $params[] = "%{$search}%";
        $params[] = "%{$search}%";
    }

    $categories = array_values(array_filter($filters['categories'] ?? []));
    if ($categories) {
        $sql .= ' AND d.category IN (' . implode(',', array_fill(0, count($categories), '?')) . ')';
        $params = array_merge($params, $categories);
    }

    $statuses = array_values(array_filter($filters['statuses'] ?? []));
    if ($statuses) {
        $sql .= ' AND d.status IN (' . implode(',', array_fill(0, count($statuses), '?')) . ')';
        $params = array_merge($params, $statuses);
    }

    [$visibilityClause, $visibilityParams] = document_visibility_sql($user);
    $sql .= $visibilityClause;
    $params = array_merge($params, $visibilityParams);

    if (empty($filters['showTemplates'])) {
        $sql .= ' AND d.is_template = 0';
    }

    $sortColumn = $filters['sortColumn'] ?? 'd.doc_number';
    $sortDirection = (($filters['sortDirection'] ?? 'ASC') === 'DESC') ? 'DESC' : 'ASC';
    $sql .= " ORDER BY {$sortColumn} {$sortDirection}";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/**
 * Stat-grid-tallene på dokumentoversigten (index.php): antal godkendte, afventende og
 * snart udløbende dokumenter for hele organisationen, uanset rolle. Hvilke af disse tal
 * der rent faktisk VISES til hvilken rolle er en UI-beslutning, truffet af kaldestedet
 * (se $canSeeWorkflowStats i index.php) — ikke noget denne funktion afgør.
 */
function document_stats(PDO $db, int $organizationId): array {
    $stmt = $db->prepare("
        SELECT
            SUM(status = 'Godkendt') AS active,
            SUM(status = 'Til godkendelse') AS pending,
            SUM(next_review_date IS NOT NULL AND next_review_date <= CURDATE() + INTERVAL 60 DAY) AS expiring
        FROM documents
        WHERE organization_id = ?
    ");
    $stmt->execute([$organizationId]);
    return $stmt->fetch();
}

/**
 * Dokumenter der kan linkes til fra et andet modul (en ny audit eller sag) — begrænset
 * til dem brugeren overhovedet må se, via samme centrale synlighedsregel som listen og
 * dokumentsiden.
 */
function document_list_for_linking(PDO $db, array $user): array {
    [$visibilityClause, $visibilityParams] = document_visibility_sql($user, 'documents');
    $sql = 'SELECT id, title, doc_number FROM documents WHERE organization_id = ?' . $visibilityClause . ' ORDER BY title';
    $params = array_merge([$user['organization_id']], $visibilityParams);
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/**
 * Validerer at $documentId findes, hører til brugerens organisation, OG er synligt for
 * brugeren (samme regel som document_list_for_linking()) — brugt når et link til et
 * dokument gemmes fra en formular (ny audit/sag). Returnerer id'et hvis gyldigt, ellers
 * null — kaldestedet skal behandle null som "intet link gemt", ikke som en fejl der
 * stopper hele submittet (et ugyldigt/usynligt dokument-id må ikke kunne vælges, men
 * skal heller ikke vælte resten af formularen).
 */
function document_validate_link(PDO $db, array $user, int $documentId): ?int {
    if (!$documentId) {
        return null;
    }
    [$visibilityClause, $visibilityParams] = document_visibility_sql($user, 'documents');
    $sql = 'SELECT id FROM documents WHERE id = ? AND organization_id = ?' . $visibilityClause;
    $params = array_merge([$documentId, $user['organization_id']], $visibilityParams);
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetch() ? $documentId : null;
}

/**
 * Henter én dokumentversion ved id, inden for brugerens organisation (scopet via
 * det overordnede dokument, da document_versions ikke selv har organization_id).
 * Bringer også de dokument-felter med, som download.php bruger til synlighedstjek
 * (document_status, is_configuration_item, baseline_reference) og til visning
 * (document_title, current_version_id) — harmløse ekstra kolonner for de kaldesteder,
 * der ikke selv bruger dem (download_template.php).
 *
 * $filters-nøgler (alle valgfrie):
 *   templateOnly (bool) kun skabelon-versioner (d.is_template = 1) — brugt af
 *                       download_template.php, som har sin egen, simplere
 *                       tilladelsesmodel og derfor ikke selv tjekker
 *                       document_is_visible().
 *
 * Returnerer null hvis ikke fundet. Tjekker IKKE document_is_visible() selv —
 * kaldestedet (download.php) gør det bagefter, ligesom document_find().
 */
function document_version_find(PDO $db, int $versionId, int $organizationId, array $filters = []): ?array {
    $sql = '
        SELECT v.*, d.current_version_id, d.title AS document_title, d.status AS document_status,
               d.is_configuration_item, d.baseline_reference
        FROM document_versions v
        JOIN documents d ON d.id = v.document_id
        WHERE v.id = ? AND d.organization_id = ?
    ';
    $params = [$versionId, $organizationId];

    if (!empty($filters['templateOnly'])) {
        $sql .= ' AND d.is_template = 1';
    }

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $version = $stmt->fetch();
    return $version ?: null;
}

/**
 * Sender en fil til browseren som download (de fire standard-headers + readfile()),
 * og afslutter requesten. Var tidligere kopieret ordret ind i både download.php og
 * download_template.php.
 */
function stream_file_download(string $path, string $originalFilename): void {
    header('Content-Description: File Transfer');
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . basename($originalFilename) . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

/**
 * Indlejret forhåndsvisning (besluttet 2026-12, "Excel-faner"-redesign af
 * document.php): afgør om en lagret fil overhovedet kan vises direkte i browseren
 * (en <iframe> på dokumentsiden), og med hvilken MIME-type — i modsætning til
 * stream_file_download(), som altid tvinger en download ("Content-Disposition:
 * attachment"), uanset filtype. Kun de filtyper systemet selv kan producere som
 * FÆRDIG fil understøttes (pdf fra konvertering/direkte upload, jpg/png som
 * allerede-færdig-form, se document_process_uploaded_file()) — en ældre importeret
 * docx/xlsx, der aldrig er blevet konverteret, kan (endnu) ikke forhåndsvises, kun
 * downloades. Returnerer null for enhver anden/ukendt filtype.
 */
function previewable_mime_type(string $storedFilename): ?string {
    $extension = strtolower(pathinfo($storedFilename, PATHINFO_EXTENSION));
    $map = [
        'pdf' => 'application/pdf',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
    ];
    return $map[$extension] ?? null;
}

/**
 * Sender en fil til browseren til INDLEJRET visning (en <iframe>/<img>), ikke som
 * download — "Content-Disposition: inline" i stedet for "attachment", og den rigtige
 * MIME-type i stedet for "application/octet-stream" (ellers insisterer browseren på
 * at downloade filen i stedet for at vise den). Se view_document.php.
 */
function stream_file_inline(string $path, string $mimeType): void {
    header('Content-Type: ' . $mimeType);
    header('Content-Disposition: inline');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

/**
 * "PDF-ved-godkendelse" (besluttet 2026-12-01, efter at hostingudbyderen fik installeret
 * en headless LibreOffice): behandler en allerede uploadet, midlertidig fil
 * ($_FILES['...']-arrayet, allerede valideret af kaldestedet for UPLOAD_ERR_OK og
 * MAX_FILE_SIZE) klar til at blive gemt på en document_versions-række.
 *
 * - Er filen allerede i sin endelige form (pdf/jpg/jpeg/png), gemmes den som den er.
 *   Der er intet separat "kildedokument" i det tilfælde, og 'needs_conversion' er false.
 * - Er filen en Office-fil (doc/docx/xls/xlsx), gemmes den KUN som "kildefil"
 *   (source_stored_filename/source_original_filename) her — selve PDF-omdannelsen sker
 *   IKKE i denne funktion længere (se "Asynkron PDF-konvertering", 2026-12-02, ved
 *   convert_office_file_to_pdf() nedenfor). 'needs_conversion' er true, og
 *   'stored_filename'/'original_filename' er bevidst null — kaldestedet (efter at have
 *   indsat/opdateret document_versions-rækken) skal selv kalde
 *   document_queue_conversion() for at lægge en ventende omdannelse i køen.
 *
 * Returnerer et array med nøglerne 'ok', 'error', 'needs_conversion', 'stored_filename',
 * 'original_filename', 'source_stored_filename', 'source_original_filename'. Ved fejl
 * ('ok' => false) er alle midlertidigt gemte filer allerede ryddet op af denne funktion —
 * kaldestedet skal blot vise $result['error'] til brugeren.
 */
function document_process_uploaded_file(array $file, int $organizationId): array {
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $originalFilename = $file['name'];

    if (!in_array($ext, ALLOWED_EXTENSIONS, true)) {
        return ['ok' => false, 'error' => t('upload.error.bad_type') . ' ' . implode(', ', ALLOWED_EXTENSIONS)];
    }

    $storedName = generate_stored_filename($organizationId, $ext);
    if (!move_uploaded_file($file['tmp_name'], UPLOAD_DIR . $storedName)) {
        return ['ok' => false, 'error' => t('upload.error.save_failed')];
    }

    $requiresConversion = in_array($ext, ['doc', 'docx', 'xls', 'xlsx'], true);
    if (!$requiresConversion) {
        return [
            'ok' => true, 'error' => null, 'needs_conversion' => false,
            'stored_filename' => $storedName, 'original_filename' => $originalFilename,
            'source_stored_filename' => null, 'source_original_filename' => null,
        ];
    }

    return [
        'ok' => true, 'error' => null, 'needs_conversion' => true,
        'stored_filename' => null, 'original_filename' => null,
        'source_stored_filename' => $storedName, 'source_original_filename' => $originalFilename,
    ];
}

/**
 * Lægger en ventende PDF-omdannelse i køen for en netop oprettet/opdateret
 * document_versions-række, hvor uploadet var en Office-fil (document_process_uploaded_file()
 * returnerede 'needs_conversion' => true). Selve omdannelsen sker IKKE her —
 * cron_process_conversions.php plukker ventende rækker op og udfører dem, helt uafhængigt
 * af denne sideforespørgsel (se "Asynkron PDF-konvertering" ved convert_office_file_to_pdf()).
 */
function document_queue_conversion(PDO $db, int $versionId, int $organizationId): void {
    $stmt = $db->prepare("INSERT INTO conversion_queue (document_version_id, organization_id, status) VALUES (?, ?, 'Venter')");
    $stmt->execute([$versionId, $organizationId]);
}

/**
 * Den seneste kø-række for en given version, eller null hvis der ingen er (fx en version
 * der aldrig har krævet konvertering, eller endnu ikke er forsøgt). Bruges af document.php
 * til at vise "Konverterer…"/"Fejlet"-tilstanden, mens stored_filename stadig er null.
 */
function document_version_conversion_status(PDO $db, int $versionId): ?array {
    $stmt = $db->prepare('SELECT * FROM conversion_queue WHERE document_version_id = ? ORDER BY id DESC LIMIT 1');
    $stmt->execute([$versionId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Kalder en server-side LibreOffice (headless) for at konvertere en Office-fil til PDF
 * — kræver LIBREOFFICE_BIN sat i config.php (sti til soffice-programmet). Er den ikke
 * sat (eller tom), fejler funktionen med en klar besked i stedet for en kryptisk
 * PHP-fejl, så en server uden LibreOffice stadig kan bruges (brugeren må da selv
 * konvertere og uploade en PDF/billedfil).
 *
 * Alle kald genbruger den SAMME faste profil-mappe (-env:UserInstallation), fremfor en
 * ny, tom profil pr. kald — en frisk profil tvinger LibreOffice til at geninitialisere
 * sig selv fuldstændig forfra (bl.a. opbygge skrifttypecache), hvilket i praksis viste
 * sig langsomt nok til selv at ramme en 30-sekunders timeout på almindelig delt hosting
 * (fundet 2026-12-01, se memory) — en genbrugt profil er markant hurtigere efter første
 * kørsel. Til gengæld må to konverteringer ikke køre SAMTIDIG mod samme profil (det kan
 * få LibreOffice-processerne til at låse hinanden); det forhindres i stedet med en
 * fil-lås (flock), der lader et andet samtidigt kald vente i kø fremfor at fejle.
 * Afbrydes desuden med en timeout (se $timeoutSeconds nedenfor), så en enkelt
 * fastlåst/uventet langsom konvertering (korrupt fil, usædvanlige skrifttyper, makroer)
 * ikke kan blokere processen på ubestemt tid.
 *
 * **Kaldes nu fra et cron-job, ikke fra selve sideforespørgslen (omlagt 2026-12-02, se
 * memory):** direkte fejlsøgning på serveren (via SSH, `time` og `strace`) viste at
 * konverteringen af den SAMME fil, med den SAMME kommando, nogle gange tager 2-19
 * sekunder og andre gange ca. 180 sekunder — uden nogen målbar CPU-belastning i de
 * langsomme tilfælde (`user`/`sys`-tiden var stadig under 1 sekund). Det udelukker både
 * filens kompleksitet og serverens regnekraft som årsag; det er et periodisk, kortvarigt
 * "hik" et sted i server-/netværksmiljøet (DNS-opslag af serverens eget hostname blev
 * testet og udelukket specifikt). Hik'et kunne ikke genskabes pålideligt nok til at finde
 * den præcise kilde (5 gentagne forsøg under `strace` ramte det slet ikke). To
 * successive forsøg på selve timeout/gensøg-finjustering (automatisk gensøg, derefter en
 * samlet deadline for begge forsøg) løste ikke det grundlæggende problem: begge var
 * stadig underlagt webhotellets egen PHP-tidsgrænse (max_execution_time, 60 sek.) for
 * HELE sideforespørgslen, og en konvertering, der reelt tager 180 sekunder, kan ALDRIG
 * nås inden for den grænse, uanset hvor den tid fordeles mellem forsøg. Den egentlige
 * rettelse er arkitektonisk: selve konverteringen er flyttet væk fra web-forespørgslen
 * og ind i et separat cron-job (cron_process_conversions.php, se dette og
 * includes/documents.php's document_queue_conversion()), der ikke er underlagt nogen
 * ekstern tidsgrænse. Denne funktion kører derfor nu med rigelig tid (se $timeoutSeconds
 * nedenfor, sat højt — 240 sek. — som et sikkerhedsnet mod en reelt fastlåst proces, ikke
 * som en reel forventet grænse) og i ét enkelt forsøg; retry-/deadline-logikken fra de to
 * tidligere forsøg er fjernet, da den ikke længere løser noget reelt problem.
 *
 * Returnerer ['ok' => bool, 'error' => ?string, 'pdf_path' => ?string].
 */
function convert_office_file_to_pdf(string $sourcePath, string $outputDir): array {
    if (!defined('LIBREOFFICE_BIN') || !LIBREOFFICE_BIN) {
        return ['ok' => false, 'error' => t('upload.error.conversion_unavailable'), 'pdf_path' => null];
    }
    if (!is_file($sourcePath)) {
        return ['ok' => false, 'error' => t('upload.error.conversion_failed'), 'pdf_path' => null];
    }

    $profileDir = sys_get_temp_dir() . '/qms_soffice_profile';
    if (!is_dir($profileDir) && !mkdir($profileDir, 0700, true) && !is_dir($profileDir)) {
        return ['ok' => false, 'error' => t('upload.error.conversion_failed'), 'pdf_path' => null];
    }

    // Egen låsefil ved siden af selve profilen (ikke LibreOffices egen interne
    // profil-lås) — holder to samtidige konverteringer fra at ramme den delte profil
    // på samme tid.
    $lockHandle = fopen(sys_get_temp_dir() . '/qms_soffice.lock', 'c');
    if ($lockHandle === false || !flock($lockHandle, LOCK_EX)) {
        if (is_resource($lockHandle)) {
            fclose($lockHandle);
        }
        return ['ok' => false, 'error' => t('upload.error.conversion_failed'), 'pdf_path' => null];
    }

    // Ét enkelt forsøg (se funktionens docblok ovenfor — ingen retry-/deadline-logik
    // længere, da kaldet nu sker fra cron_process_conversions.php, uden nogen ekstern
    // tidsgrænse at tage hensyn til). Fil-låsen ($lockHandle) holdes fast gennem hele
    // forsøget.
    $timedOut = false;

    // Selvhelbredende oprydning: hvis en TIDLIGERE konvertering blev dræbt udefra (fx
    // af webhotellets egen request-timeout) FØR den selv nåede at rydde op, kan
    // LibreOffice-processen (soffice.bin) være blevet efterladt som en levende
    // spøgelsesproces, der stadig holder fast i LibreOffices EGEN interne profil-lås
    // (en ".lock"-fil INDE i profilmappen — adskilt fra vores egen flock-fil ovenfor).
    // Testet direkte 2026-12-01 (se memory): PHP's egen max_execution_time rammer
    // IKKE en ventende/blokerende løkke som den nedenfor (kun ren CPU-beregning), så en
    // ekstern afbrydelse af webhotellet springer vores eget "shutdown"-sikkerhedsnet
    // over — vores egen flock bliver altid frigivet korrekt af selve operativsystemet
    // ved en sådan afbrydelse, men den efterladte soffice-proces gør det IKKE
    // automatisk. Da vi netop har taget vores egen flock herover, kan der ikke være en
    // ANDEN, stadig levende/velopdragen konvertering i gang samtidig — finder vi
    // alligevel en soffice-proces, der bruger denne profil, MÅ den derfor være en
    // spøgelsesproces fra en død forælder. Ryd den proaktivt væk her, i stedet for at
    // være afhængig af manuel oprydning via SSH hver gang.
    if (is_file($profileDir . '/.lock')) {
        exec('pgrep -f ' . escapeshellarg($profileDir) . ' 2>/dev/null', $strayPids);
        foreach ($strayPids as $strayPid) {
            $strayPid = (int) $strayPid;
            if ($strayPid > 0) {
                @exec('kill -9 ' . $strayPid . ' 2>/dev/null');
            }
        }
        @unlink($profileDir . '/.lock');
    }

    // --nologo/--nofirststartwizard/--nocrashreport slår ting fra, der er irrelevante
    // i en server-kontekst, og sparer en smule opstartstid (mindre, risikofri
    // optimering, 2026-12-01).
    //
    // "exec " FØRST er vigtigt, ikke kosmetisk: proc_open() kører kommandoen via en
    // shell (/bin/sh -c "..."), så uden "exec" er den proces, vi får et PID på, selve
    // shell'en — soffice starter som dens BARN. Ved en timeout dræber proc_terminate()
    // så kun shell'en, og den egentlige soffice-proces kan blive hængende som en
    // forældreløs "spøgelsesproces", der stadig holder fast i den delte profil-mappe og
    // dermed blokerer ALLE efterfølgende konverteringer (fundet 2026-12-01, se memory).
    // "exec" får bash til at ERSTATTE sig selv med soffice i samme PID, så
    // proc_terminate() rammer den rigtige proces.
    $cmd = 'exec ' . escapeshellarg(LIBREOFFICE_BIN)
        . ' --headless --norestore --nologo --nofirststartwizard --nocrashreport'
        . ' -env:UserInstallation=' . escapeshellarg('file://' . $profileDir)
        . ' --convert-to pdf --outdir ' . escapeshellarg(rtrim($outputDir, '/'))
        . ' ' . escapeshellarg($sourcePath)
        . ' 2>&1';

    $process = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
        return ['ok' => false, 'error' => t('upload.error.conversion_failed'), 'pdf_path' => null];
    }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    // Ekstra, billigt sikkerhedsnet (dækker IKKE hovedscenariet - se den selvhelbredende
    // oprydning herover, som er den egentlige løsning): hvis PHP's EGEN interne
    // max_execution_time skulle nå at afbryde scriptet, mens det rent faktisk udfører
    // PHP-kode (ikke mens det venter blokerende, som vores egen løkke nedenfor gør -
    // testet direkte 2026-12-01, se memory: en blokerende ventetid bliver IKKE afbrudt
    // af max_execution_time, kun ren CPU-beregning er), kører PHP stadig registrerede
    // "shutdown"-funktioner ved den slags intern timeout. Fanger derfor den smalle
    // resterende sprække, uden at koste noget i det normale tilfælde.
    $pid = proc_get_status($process)['pid'] ?? null;
    register_shutdown_function(static function () use ($pid, $lockHandle, $profileDir) {
        if ($pid) {
            @exec('kill -9 ' . (int) $pid . ' 2>/dev/null');
            @unlink($profileDir . '/.lock');
        }
        if (is_resource($lockHandle)) {
            @flock($lockHandle, LOCK_UN);
            @fclose($lockHandle);
        }
    });

    // Sat højt (240 sek.) som et rent sikkerhedsnet mod en reelt fastlåst/hængende
    // proces (korrupt fil, usædvanlige skrifttyper, makroer) — ikke som en reel
    // forventet grænse: almindelige, vellykkede konverteringer tager 2-19 sek., og
    // selv de observerede langsomme tilfælde (~180 sek., se funktionens docblok
    // ovenfor) har rigelig plads under denne grænse, da der (i cron-konteksten,
    // modsat tidligere) ikke er noget eksternt PHP max_execution_time at tage hensyn
    // til.
    $timeoutSeconds = 240;
    $startedAt = time();

    $status = proc_get_status($process);
    while ($status['running']) {
        // Dræn pipes løbende, så en LibreOffice-proces, der skriver meget til
        // stdout/stderr, ikke kan blokere sig selv fast, fordi vi aldrig læser det ud
        // (output'et bruges ikke til andet end at undgå denne lås).
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);

        if ((time() - $startedAt) >= $timeoutSeconds) {
            proc_terminate($process, 9);
            $timedOut = true;
            break;
        }
        usleep(200000);
        $status = proc_get_status($process);
    }

    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    if ($timedOut) {
        // En tvangsdræbt proces kan efterlade LibreOffices egen interne profil-lås,
        // som ellers ville få NÆSTE (helt separate) konvertering til at tro profilen
        // stadig er i brug og hænge/fejle unødigt — ryddet proaktivt op her,
        // best-effort.
        @unlink($profileDir . '/.lock');
    }

    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);

    if ($timedOut) {
        return ['ok' => false, 'error' => t('upload.error.conversion_timeout'), 'pdf_path' => null];
    }

    // LibreOffice navngiver selv output-filen efter kildefilens eget basename (uden
    // filtypen), lagt i $outputDir — samme mappe som $storedName (det tilfældige
    // hex-navn) allerede ligger i, så dette er forudsigeligt.
    $expectedPdfPath = rtrim($outputDir, '/') . '/' . pathinfo($sourcePath, PATHINFO_FILENAME) . '.pdf';
    if (!is_file($expectedPdfPath)) {
        return ['ok' => false, 'error' => t('upload.error.conversion_failed'), 'pdf_path' => null];
    }

    return ['ok' => true, 'error' => null, 'pdf_path' => $expectedPdfPath];
}
