<?php
/**
 * find_orphaned_uploads.php — RENT DIAGNOSTICVÆRKTØJ, sletter IKKE noget.
 *
 * Lister filer i uploads/, der ikke længere er refereret fra NOGEN af de steder i
 * systemet, der gemmer filer dér. uploads/ er en FÆLLES pulje, brugt af langt flere
 * features end dokumenter — dokumentversioner (inkl. kildefiler), leverandørevalueringer,
 * optegnelsesversioner (møde-/ledelsesreferater), sagsbilag, udstyrskalibreringer,
 * medarbejderkvalifikationsbeviser, bruger-/medarbejderbilag, FAI-rapporter og
 * underaktions-bevis. Et "orphan"-tjek skal derfor slå op i ALLE disse tabeller, ikke
 * kun document_versions — ellers vil scriptet fejlagtigt markere filer, der sagtens
 * stadig er i brug andre steder i systemet, som forældreløse.
 *
 * Kør KUN via SSH (php find_orphaned_uploads.php), aldrig via browseren.
 * Placér filen i qms/-mappen (samme niveau som config.php), så kræver den intet andet.
 *
 * Output: et resumé i terminalen, og (hvis der findes forældreløse filer) en CSV-fil
 * med den fulde liste, så du selv kan gennemgå den, før noget rent faktisk slettes.
 * Dette script sletter ALDRIG noget selv.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Dette script må kun køres via SSH (kommandolinjen), ikke via browseren.\n");
}

require_once __DIR__ . '/includes/db.php';

$db = get_db();

// Alle kolonner i systemet, der gemmer et filnavn, som rent faktisk ligger i uploads/.
// Hold denne liste opdateret, hvis et nyt upload-felt tilføjes et sted i systemet.
$sources = [
    'document_versions.stored_filename',
    'document_versions.source_stored_filename',
    'supplier_evaluations.stored_filename',
    'record_versions.stored_filename',
    'case_attachments.stored_filename',
    'equipment_calibrations.stored_filename',
    'employee_qualifications.stored_filename',
    'user_attachments.stored_filename',
    'employee_attachments.stored_filename',
    'fai_records.stored_filename',
    'action_item_evidence.stored_filename',
];

$inUse = [];
foreach ($sources as $source) {
    [$table, $column] = explode('.', $source);
    $stmt = $db->query("SELECT `{$column}` AS filename FROM `{$table}` WHERE `{$column}` IS NOT NULL AND `{$column}` != ''");
    $count = 0;
    foreach ($stmt as $row) {
        $inUse[$row['filename']] = true;
        $count++;
    }
    echo str_pad($source, 48) . ': ' . $count . " reference(r)\n";
}

echo "\nI alt " . count($inUse) . " unikke filnavne i brug på tværs af systemet.\n";
echo str_repeat('-', 60) . "\n";

// Organisation-pr.-mappe filopbevaring (besluttet 2026-12-06, se CLAUDE.md/memory):
// nye filer lander i en undermappe navngivet efter organisations-id'et (fx "5/ab12....pdf"),
// mens filer uploadet FØR denne ændring stadig ligger fladt direkte i uploads/ — begge dele
// gennemgås her, så scriptet fortsat finder forældreløse filer begge steder. En undermappe
// der IKKE er et rent tal er ikke en organisations-mappe og springes stadig over (ukendt
// oprindelse — rør den ikke, før du selv har kigget nærmere på den).
$diskFiles = [];
$unknownSubdirs = [];
foreach (scandir(UPLOAD_DIR) as $entry) {
    if ($entry === '.' || $entry === '..') {
        continue;
    }
    $fullPath = UPLOAD_DIR . $entry;
    if (is_dir($fullPath)) {
        if (!ctype_digit($entry)) {
            $unknownSubdirs[] = $entry;
            continue;
        }
        foreach (scandir($fullPath) as $subEntry) {
            if ($subEntry === '.' || $subEntry === '..') {
                continue;
            }
            $subFullPath = $fullPath . '/' . $subEntry;
            if (is_dir($subFullPath)) {
                // Uventet — ingen kode opretter en mappe INDE i en organisations-mappe. Spring over.
                continue;
            }
            $diskFiles[$entry . '/' . $subEntry] = filesize($subFullPath);
        }
        continue;
    }
    // Gammel, flad fil fra før organisation-pr.-mappe-opdelingen — stadig gyldig og i brug.
    $diskFiles[$entry] = filesize($fullPath);
}

if ($unknownSubdirs) {
    echo "Bemærk: " . count($unknownSubdirs) . " undermappe(r) i uploads/ er sprunget over (ikke tjekket/rørt), "
        . "fordi navnet ikke er et organisations-id (et rent tal): " . implode(', ', $unknownSubdirs) . "\n";
    echo "(Hvis du ikke selv ved, hvad disse er, så lad dem ligge, indtil du har kigget nærmere på dem.)\n\n";
}

$totalBytes = array_sum($diskFiles);
echo "Filer fundet i uploads/: " . count($diskFiles) . ' (' . format_bytes($totalBytes) . ")\n";

$orphans = [];
foreach ($diskFiles as $filename => $size) {
    if (!isset($inUse[$filename])) {
        $orphans[$filename] = $size;
    }
}

$orphanBytes = array_sum($orphans);
echo "Heraf forældreløse (ikke refereret nogen steder): " . count($orphans) . ' (' . format_bytes($orphanBytes) . ")\n";
echo str_repeat('-', 60) . "\n";

if ($orphans) {
    $csvPath = __DIR__ . '/orphaned_uploads_' . date('Y-m-d_His') . '.csv';
    $fh = fopen($csvPath, 'w');
    fputcsv($fh, ['filnavn', 'bytes']);
    foreach ($orphans as $filename => $size) {
        fputcsv($fh, [$filename, $size]);
    }
    fclose($fh);
    echo "Fuld liste skrevet til: " . $csvPath . "\n";
    echo "Dette script har IKKE slettet noget. Gennemgå listen, og sig til hvis du vil have\n"
        . "et opfølgende script, der rent faktisk sletter de bekræftede forældreløse filer.\n";
} else {
    echo "Ingen forældreløse filer fundet.\n";
}

function format_bytes(int $bytes): string {
    if ($bytes >= 1024 * 1024) {
        return round($bytes / (1024 * 1024), 1) . ' MB';
    }
    if ($bytes >= 1024) {
        return round($bytes / 1024, 1) . ' KB';
    }
    return $bytes . ' byte';
}
