<?php

// Dette er en SKABELON. Kopiér filen til "config.php" (som ikke committes til Git,
// se .gitignore) og udfyld dine egne værdier dernede. Se CLAUDE.md for baggrunden —
// den rigtige config.php må aldrig committes, da den indeholder databasens adgangskode.

// Fejl i produktion må aldrig vises til brugeren (kan lække filstier, SQL og lignende).
// De logges i stedet til webhotellets normale PHP-fejllog.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

// Tving HTTPS: hvis forespørgslen ikke allerede er krypteret, send videre til https-udgaven
// af samme adresse. Tjekker både den almindelige indikator og X-Forwarded-Proto, som nogle
// webhoteller/proxyer bruger, når krypteringen "afsluttes" før den når PHP.
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
if (!$isHttps && php_sapi_name() !== 'cli') {
    $redirectUrl = 'https://' . ($_SERVER['HTTP_HOST'] ?? '') . ($_SERVER['REQUEST_URI'] ?? '');
    header('Location: ' . $redirectUrl, true, 301);
    exit;
}

// Udfyld disse med oplysningerne fra dit webhotels kontrolpanel (cPanel -> MySQL databases).
define('DB_HOST', 'localhost');
define('DB_NAME', 'sæt-dit-eget-databasenavn-her');
define('DB_USER', 'sæt-dit-eget-databasebrugernavn-her');
define('DB_PASS', 'sæt-dit-eget-password-her');

// Mappe hvor uploadede dokumenter gemmes (skal have skriverettigheder, fx chmod 755/775).
define('UPLOAD_DIR', __DIR__ . '/uploads/');

// Tilladte filtyper for upload.
define('ALLOWED_EXTENSIONS', ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'jpg', 'jpeg', 'png']);

// Maks. filstørrelse i bytes (10 MB).
define('MAX_FILE_SIZE', 10 * 1024 * 1024);

// Sti til en LibreOffice (headless)-installation på serveren, brugt til automatisk at
// konvertere uploadede Word-/Excel-dokumenter til PDF (se convert_office_file_to_pdf()
// i includes/documents.php). Sæt til null/udkommentér for at slå automatisk
// konvertering fra — brugeren skal da selv gemme filen som PDF og uploade den i stedet.
define('LIBREOFFICE_BIN', '/sti/til/soffice');

// SITE_URL bruges i e-mail-notifikationer (includes/notifications.php) til at bygge
// klikbare links tilbage til systemet. Kører systemet på sit eget underdomæne (anbefalet,
// se .htaccess i denne mappe og CLAUDE.md/memory om "branded subdomæne"), skal den IKKE
// have en /qms-sti efter domænet — underdomænets dokumentrod ER selve denne mappe.
// Eksempel: 'https://app.dit-domæne.dk'. Kører systemet stadig i en undermappe af
// hoveddomænet, medtag stien: 'https://dit-domæne.dk/qms'.
define('MAIL_FROM', 'noreply@dit-domæne.dk'); define('SITE_URL', 'https://app.dit-domæne.dk');
date_default_timezone_set('Europe/Copenhagen');

// Antal dage før udløb en kvalifikation/kompetence regnes som "udløber snart" (samme
// tærskel som udstyrs-kalibrering, leverandørevaluering og optegnelsers revisionsdato).
define('COMPETENCE_DUE_SOON_DAYS', 60);

// Antal dage før en planlagt effektivitetstjek-dato for en korrigerende handling
// regnes som "forfalder snart" (samme tærskel som resten af systemets due-soon-vinduer).
define('EFFECTIVENESS_DUE_SOON_DAYS', 60);

// Hærdet session-cookie: kun HTTPS, ikke tilgængelig for JavaScript, og ikke sendt med ved
// tredjeparts-navigation (reducerer både session-hijacking og CSRF-angrebsfladen).
ini_set('session.use_strict_mode', '1');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => true,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();
