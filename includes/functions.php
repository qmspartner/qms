<?php

require_once __DIR__ . '/i18n.php';
load_language();

function h(?string $value): string {
    return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
}

// CSRF-beskyttelse: ét token pr. session, kontrolleret på hvert POST-kald.
function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string {
    return '<input type="hidden" name="csrf_token" value="' . h(csrf_token()) . '">';
}

function verify_csrf(): void {
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || $token === '' || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
        http_response_code(403);
        echo function_exists('t') ? t('error.csrf') : 'Siden er forældet, eller sessionen er udløbet. Genindlæs siden og forsøg igen.';
        exit;
    }
}

// Organisation-pr.-mappe filopbevaring (besluttet 2026-12-06, se CLAUDE.md/memory):
// indtil nu lå ALLE organisationers uploadede filer side om side i samme flade
// uploads/-mappe, adskilt udelukkende af applikationens egne organizations_id-tjek
// (og et ugætteligt, tilfældigt filnavn) - intet i selve filsystemet forhindrede at
// de blandedes. Fremover bages organisations-id'et ind i den STI der gemmes i
// *_filename-kolonnerne (fx "42/ab12....pdf" i stedet for bare "ab12....pdf") - det
// betyder at ALLE eksisterende læse-/slette-steder (mønstret "UPLOAD_DIR . $x['stored_filename']",
// over 40 steder i kodebasen) fortsætter med at virke helt uændret, både for nye filer
// OG for filer der allerede lå i den gamle, flade struktur (deres stored_filename har
// intet "/" i sig, og UPLOAD_DIR . 'gammelt-navn.pdf' peger stadig på nøjagtig samme
// sted som før) - kun de knap 20 steder der GENERERER et nyt filnavn ved upload er
// ændret til at kalde denne funktion i stedet for at bygge navnet selv.
function generate_stored_filename(int $organizationId, string $extension): string {
    $dir = UPLOAD_DIR . $organizationId;
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    return $organizationId . '/' . bin2hex(random_bytes(16)) . ($extension !== '' ? '.' . $extension : '');
}

const DATE_FORMAT_OPTIONS = ['d-m-Y', 'Y-m-d'];

function get_organization_date_format(): string {
    static $cache = [];
    $user = current_user();
    $orgId = $user['organization_id'] ?? 0;
    if (!isset($cache[$orgId])) {
        $fmt = 'd-m-Y';
        if ($orgId) {
            $db = get_db();
            $stmt = $db->prepare('SELECT date_format FROM organizations WHERE id = ?');
            $stmt->execute([$orgId]);
            $stored = $stmt->fetchColumn();
            if (in_array($stored, DATE_FORMAT_OPTIONS, true)) {
                $fmt = $stored;
            }
        }
        $cache[$orgId] = $fmt;
    }
    return $cache[$orgId];
}

function organization_delivers_software(): bool {
    static $cache = [];
    $user = current_user();
    $orgId = $user['organization_id'] ?? 0;
    if (!isset($cache[$orgId])) {
        $enabled = false;
        if ($orgId) {
            $db = get_db();
            $stmt = $db->prepare('SELECT aqap2210_enabled FROM organizations WHERE id = ?');
            $stmt->execute([$orgId]);
            $enabled = (bool) $stmt->fetchColumn();
        }
        $cache[$orgId] = $enabled;
    }
    return $cache[$orgId];
}

// Skabelonbiblioteket: et dokument er en skabelon, hvis documents.is_template = 1
// - uanset hvilken almindelig dokumentkategori (fx "Procedure") det ligger i.
// FAI_CATEGORY er den rigtige dokumentkategori, FAI-skabelonen (og alle andre
// FAI-dokumenter) ligger i.
const FAI_CATEGORY = 'FAI';

// Den nyeste godkendte skabelon (is_template = 1) i en given dokumentkategori,
// eller null hvis der ikke findes en. Bruges både til "opret nyt dokument"-nudgen
// og til FAI-skabelonboksen i kontraktoverblikket.
function get_latest_template_document(string $category): ?array {
    $user = current_user();
    $orgId = $user['organization_id'] ?? 0;
    if (!$orgId) {
        return null;
    }
    $db = get_db();
    $stmt = $db->prepare("
        SELECT d.*, v.version_number, v.approved_at, v.original_approval_date, v.stored_filename, v.original_filename
        FROM documents d
        LEFT JOIN document_versions v ON v.id = d.current_version_id
        WHERE d.organization_id = ? AND d.category = ? AND d.is_template = 1 AND d.status = 'Godkendt'
        ORDER BY d.id DESC
        LIMIT 1
    ");
    $stmt->execute([$orgId, $category]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function language_flag_svg(string $code): string {
    if ($code === 'da') {
        return '<svg width="18" height="13" viewBox="0 0 18 13" aria-hidden="true"><rect width="18" height="13" fill="#c8102e"/><rect x="6" y="0" width="3" height="13" fill="#fff"/><rect x="0" y="5" width="18" height="3" fill="#fff"/></svg>';
    }
    if ($code === 'en') {
        return '<svg width="18" height="13" viewBox="0 0 18 13" aria-hidden="true"><rect width="18" height="13" fill="#00247d"/><path d="M0 0L18 13M18 0L0 13" stroke="#fff" stroke-width="2.4"/><path d="M0 0L18 13M18 0L0 13" stroke="#cf142b" stroke-width="1.2"/><rect x="7.2" y="0" width="3.6" height="13" fill="#fff"/><rect x="0" y="4.6" width="18" height="3.8" fill="#fff"/><rect x="7.8" y="0" width="2.4" height="13" fill="#cf142b"/><rect x="0" y="5.2" width="18" height="2.6" fill="#cf142b"/></svg>';
    }
    return '';
}

function organization_has_fai(): bool {
    static $cache = [];
    $user = current_user();
    $orgId = $user['organization_id'] ?? 0;
    if (!isset($cache[$orgId])) {
        $enabled = false;
        if ($orgId) {
            $db = get_db();
            $stmt = $db->prepare('SELECT fai_enabled FROM organizations WHERE id = ?');
            $stmt->execute([$orgId]);
            $enabled = (bool) $stmt->fetchColumn();
        }
        $cache[$orgId] = $enabled;
    }
    return $cache[$orgId];
}

// Dokument-reservation (konklusion fra ACMP-2100-diskussionens punkt 2, change control):
// forhindrer at to personer uafhængigt af hinanden begynder at opdatere samme dokument.
// Et selvstændigt felt-par (checked_out_by/checked_out_at), adskilt fra documents.status -
// se migrations/019_dokument_reservation.sql. Gælder ALLE dokumenter, ikke kun
// konfigurationsstyrede.
function document_is_checked_out(array $doc): bool {
    return !empty($doc['checked_out_by']);
}

// Sand hvis reservationen rent faktisk blokerer DENNE bruger fra at uploade en ny version -
// dvs. dokumentet er reserveret af en ANDEN end brugeren selv, og brugeren ikke er admin.
// Admin kan altid tvangsfrigive (og dermed uploade), se force_release_checkout.php.
function document_checkout_blocks_user(array $doc, array $user): bool {
    return document_is_checked_out($doc)
        && (int) $doc['checked_out_by'] !== (int) $user['id']
        && $user['role'] !== 'admin';
}

function organization_has_delivery_tracking(): bool {
    static $cache = [];
    $user = current_user();
    $orgId = $user['organization_id'] ?? 0;
    if (!isset($cache[$orgId])) {
        $enabled = false;
        if ($orgId) {
            $db = get_db();
            $stmt = $db->prepare('SELECT delivery_tracking_enabled FROM organizations WHERE id = ?');
            $stmt->execute([$orgId]);
            $enabled = (bool) $stmt->fetchColumn();
        }
        $cache[$orgId] = $enabled;
    }
    return $cache[$orgId];
}

function date_format_example(?string $fmt = null): string {
    return date($fmt ?? get_organization_date_format(), strtotime('2026-03-07'));
}

function format_date(?string $date): string {
    if (!$date) {
        return '—';
    }
    $timestamp = strtotime($date);
    if (!$timestamp) {
        return '—';
    }
    return date(get_organization_date_format(), $timestamp);
}

// Parser en fritekst-dato ud fra organisationens valgte datoformat (til fx CSV-import).
// Returnerer en ISO-dato (ÅÅÅÅ-MM-DD) til databasen, eller null hvis værdien ikke matcher formatet.
function parse_date_by_org_format(string $value): ?string {
    $fmt = get_organization_date_format();
    $d = DateTime::createFromFormat($fmt, $value);
    if (!$d || $d->format($fmt) !== $value) {
        return null;
    }
    return $d->format('Y-m-d');
}

function greeting_for_time(): string {
    $hour = (int) date('G');
    return match (true) {
        $hour < 10 => t('home.greeting_morning'),
        $hour < 18 => t('home.greeting_day'),
        default => t('home.greeting_evening'),
    };
}

function format_long_date(): string {
    $weekdaysDa = ['søndag', 'mandag', 'tirsdag', 'onsdag', 'torsdag', 'fredag', 'lørdag'];
    $monthsDa = ['', 'januar', 'februar', 'marts', 'april', 'maj', 'juni', 'juli', 'august', 'september', 'oktober', 'november', 'december'];
    $weekdaysEn = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
    $monthsEn = ['', 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

    $w = (int) date('w');
    $d = (int) date('j');
    $m = (int) date('n');

    if (current_language() === 'en') {
        return $weekdaysEn[$w] . ', ' . $monthsEn[$m] . ' ' . $d;
    }
    return $weekdaysDa[$w] . ' den ' . $d . '. ' . $monthsDa[$m];
}

function status_badge_class(string $status): string {
    return match ($status) {
        'Godkendt' => 'badge badge-success',
        'Til godkendelse' => 'badge badge-warning',
        'Afvist', 'Udgået' => 'badge badge-danger',
        default => 'badge badge-neutral',
    };
}

function status_label(string $status): string {
    return t('status.' . $status);
}

function case_status_label(string $status): string {
    return t('case_status.' . $status);
}

function severity_label(?string $severity): string {
    return $severity ? t('severity.' . $severity) : '—';
}

function type_label(string $type): string {
    return t('type.' . $type);
}

function category_label(string $category): string {
    return list_value_label('document_category', $category);
}

function role_label(string $role): string {
    return t('role.' . $role);
}

function query_merge(array $overrides): string {
    $params = $_GET;
    foreach ($overrides as $k => $v) {
        if ($v === null) {
            unset($params[$k]);
        } else {
            $params[$k] = $v;
        }
    }
    return http_build_query($params);
}

function sort_header_link(string $column, string $currentSort, string $currentDir): array {
    $active = $currentSort === $column;
    $nextDir = ($active && $currentDir === 'asc') ? 'desc' : 'asc';
    $icon = $active ? ($currentDir === 'asc' ? 'ti-arrow-up' : 'ti-arrow-down') : 'ti-arrows-sort';
    $href = basename($_SERVER['PHP_SELF']) . '?' . query_merge(['sort' => $column, 'dir' => $nextDir]);
    return ['href' => $href, 'icon' => $icon, 'active' => $active];
}

function remove_array_filter_href(string $param, array $current, string $value): string {
    $remaining = array_values(array_diff($current, [$value]));
    return basename($_SERVER['PHP_SELF']) . '?' . query_merge([$param => $remaining ?: null]);
}

function clear_filter_href(string $param): string {
    return basename($_SERVER['PHP_SELF']) . '?' . query_merge([$param => null]);
}

function clear_all_filters_href(array $params): string {
    $overrides = [];
    foreach ($params as $p) {
        $overrides[$p] = null;
    }
    return basename($_SERVER['PHP_SELF']) . '?' . query_merge($overrides);
}

function render_active_filters(array $chips, string $clearAllHref): void {
    if (!$chips) {
        return;
    }
    ?>
    <div class="active-filters">
        <?php foreach ($chips as $chip): ?>
            <a class="filter-chip" href="<?= h($chip['href']) ?>"><?= h($chip['label']) ?> <i class="ti ti-x" aria-hidden="true"></i></a>
        <?php endforeach; ?>
        <a class="filter-clear-all" href="<?= h($clearAllHref) ?>"><?= h(t('filter.clear_all')) ?></a>
    </div>
    <?php
}

/**
 * Fælles markup for CSV-eksport-knappen/dropdown'en over en tabeloversigt (se
 * CLAUDE.md "Vaner og stil" for den stående konvention: enhver ny liste-/
 * oversigtsside skal have denne). Genbruges af alle moduler i stedet for at
 * duplikere disclosure-markup'en i hver side-fil (indført ved documents.php,
 * derefter rullet ud til de øvrige lister).
 *
 * $allHref/$filteredHref skal være allerede færdigbyggede URL'er mod modulets
 * export_<modul>_csv.php?scope=all / ?scope=filtered. Et modul uden egentlige
 * filtre (fx kunder, der kun kan sorteres) har intet "filtreret liste"-valg,
 * fordi det altid ville være identisk med "hele listen" — sæt $filteredHref
 * til null i så fald, og der vises ét enkelt eksport-link uden dropdown.
 */
function render_csv_export_dropdown(string $allHref, int $allCount, ?string $filteredHref = null, int $filteredCount = 0): void {
    if ($filteredHref === null) {
        ?>
        <a class="export-csv-trigger" href="<?= h($allHref) ?>">
            <?= nav_icon('export_csv') ?>
            <span><?= h(t('export.csv.button')) ?></span>
        </a>
        <?php
        return;
    }
    ?>
    <details class="nav-dropdown">
        <summary class="export-csv-trigger">
            <?= nav_icon('export_csv') ?>
            <span><?= h(t('export.csv.button')) ?></span>
            <i class="ti ti-chevron-down" aria-hidden="true"></i>
        </summary>
        <div class="nav-dropdown-menu nav-dropdown-menu-end">
            <a class="export-csv-option" href="<?= h($allHref) ?>">
                <span><?= h(t('export.csv.all')) ?></span>
                <span class="muted"><?= h(t('export.csv.count', ['count' => $allCount])) ?></span>
            </a>
            <a class="export-csv-option" href="<?= h($filteredHref) ?>">
                <span><?= h(t('export.csv.filtered')) ?></span>
                <span class="muted"><?= h(t('export.csv.count', ['count' => $filteredCount])) ?></span>
            </a>
        </div>
    </details>
    <?php
}

function hidden_inputs_for_query(array $exclude = []): void {
    foreach ($_GET as $key => $value) {
        if (in_array($key, $exclude, true)) {
            continue;
        }
        if (is_array($value)) {
            foreach ($value as $v) {
                echo '<input type="hidden" name="' . h($key) . '[]" value="' . h($v) . '">';
            }
        } else {
            echo '<input type="hidden" name="' . h($key) . '" value="' . h($value) . '">';
        }
    }
}

function render_th_controls(
    string $label,
    string $column,
    string $currentSort,
    string $currentDir,
    ?string $filterParam = null,
    array $filterOptions = [],
    array $filterSelected = [],
    ?callable $filterLabelFn = null,
    string $filterTitle = ''
): void {
    $s = sort_header_link($column, $currentSort, $currentDir);
    $hasFilter = $filterParam !== null;
    $filterActive = $hasFilter && $filterSelected;
    ?>
    <div class="th-inner">
        <a href="<?= h($s['href']) ?>" class="th-label <?= $s['active'] ? 'th-active' : '' ?>" title="<?= h($label) ?>"><?= h($label) ?></a>
        <span class="th-icons">
            <a href="<?= h($s['href']) ?>" class="<?= $s['active'] ? 'th-active' : '' ?>"><i class="ti <?= h($s['icon']) ?>" aria-hidden="true"></i></a>
            <?php if ($hasFilter): ?>
                <span class="th-divider"></span>
                <details class="col-filter">
                    <summary><i class="ti <?= $filterActive ? 'ti-filter-filled filter-active' : 'ti-filter' ?>" aria-hidden="true"></i></summary>
                    <div class="filter-dropdown">
                        <div class="filter-dropdown-title"><?= h($filterTitle) ?></div>
                        <form method="get">
                            <?php hidden_inputs_for_query([$filterParam]); ?>
                            <div class="filter-dropdown-options">
                                <?php foreach ($filterOptions as $opt): ?>
                                    <label><input type="checkbox" name="<?= h($filterParam) ?>[]" value="<?= h($opt) ?>" <?= in_array($opt, $filterSelected, true) ? 'checked' : '' ?>> <?= h($filterLabelFn($opt)) ?></label>
                                <?php endforeach; ?>
                            </div>
                            <div class="filter-dropdown-actions">
                                <?php if ($filterActive): ?>
                                    <a href="<?= h(clear_filter_href($filterParam)) ?>" class="filter-clear-link"><?= h(t('filter.clear')) ?></a>
                                <?php endif; ?>
                                <button type="submit"><?= h(t('filter.apply')) ?></button>
                            </div>
                        </form>
                    </div>
                </details>
            <?php endif; ?>
        </span>
    </div>
    <?php
}

function get_list_items_cached(string $listType, int $organizationId): array {
    static $cache = [];
    $key = $listType . ':' . $organizationId;
    if (!isset($cache[$key])) {
        $db = get_db();
        $stmt = $db->prepare('SELECT * FROM list_items WHERE list_type = ? AND organization_id = ? ORDER BY sort_order, id');
        $stmt->execute([$listType, $organizationId]);
        $cache[$key] = $stmt->fetchAll();
    }
    return $cache[$key];
}

function list_active_values(string $listType): array {
    $user = current_user();
    $orgId = $user['organization_id'] ?? 0;
    $items = get_list_items_cached($listType, $orgId);
    return array_values(array_column(array_filter($items, fn($i) => (int) $i['active'] === 1), 'label_da'));
}

function list_value_label(string $listType, string $valueDa): string {
    $user = current_user();
    $orgId = $user['organization_id'] ?? 0;
    $items = get_list_items_cached($listType, $orgId);
    foreach ($items as $item) {
        if ($item['label_da'] === $valueDa) {
            return (current_language() === 'en' && $item['label_en']) ? $item['label_en'] : $item['label_da'];
        }
    }
    return $valueDa;
}

function help_tip(string $textKey, array $vars = []): void {
    echo '<details class="help-tip"><summary aria-label="' . h(t('help.tip_aria')) . '">?</summary><div class="help-tip-content">' . h(t($textKey, $vars)) . '</div></details>';
}

function document_category_prefix(string $category): ?string {
    $user = current_user();
    $orgId = $user['organization_id'] ?? 0;
    $items = get_list_items_cached('document_category', $orgId);
    foreach ($items as $item) {
        if ($item['label_da'] === $category) {
            return $item['prefix'] ?: null;
        }
    }
    return null;
}

function document_category_prefixes_map(): array {
    $user = current_user();
    $orgId = $user['organization_id'] ?? 0;
    $items = get_list_items_cached('document_category', $orgId);
    $map = [];
    foreach ($items as $item) {
        if ($item['active'] && $item['prefix']) {
            $map[$item['label_da']] = $item['prefix'];
        }
    }
    return $map;
}

function list_type_label(string $listType): string {
    return t('lists.type.' . $listType);
}

// Til brug ved oprettelse af nye dokumenter: for hver dokumentkategori med
// mindst én godkendt skabelon (is_template = 1), dens titel/version/download-id
// - bruges til at vise og foreslå den rette skabelon, når man opretter et nyt
// dokument i samme kategori.
function document_category_template_info_map(): array {
    $user = current_user();
    $orgId = $user['organization_id'] ?? 0;
    if (!$orgId) {
        return [];
    }
    $db = get_db();
    $stmt = $db->prepare("
        SELECT d.category, d.title, v.version_number, d.current_version_id
        FROM documents d
        LEFT JOIN document_versions v ON v.id = d.current_version_id
        WHERE d.organization_id = ? AND d.is_template = 1 AND d.status = 'Godkendt'
        ORDER BY d.category, d.id DESC
    ");
    $stmt->execute([$orgId]);
    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        if (!isset($map[$row['category']])) {
            $map[$row['category']] = [
                'title' => $row['title'],
                'version' => $row['version_number'],
                'versionId' => (int) $row['current_version_id'],
            ];
        }
    }
    return $map;
}

function permission_modules(): array {
    return ['documents', 'cases', 'audits', 'records', 'equipment', 'risks', 'suppliers', 'customers', 'users', 'lists', 'templates', 'quality_objectives'];
}

function permission_module_label(string $module): string {
    return t('nav.' . $module);
}

function permission_roles(): array {
    // Administrator holdes udenfor (altid fuld adgang), GQAR styres separat af kontraktafgrænsningen.
    // "Ledelse" er med her ligesom de andre, så den indgår i Indstillinger → Adgangsstyring og kan
    // finjusteres af en administrator (se seed_default_permissions() for standardopsætningen, hvor
    // kun Ledelse som udgangspunkt får adgang til quality_objectives).
    return ['editor', 'approver', 'user', 'ledelse'];
}

function has_permission(array $user, string $module, string $action = 'view'): bool {
    if ($user['role'] === 'admin') {
        return true;
    }
    if (!in_array($user['role'], permission_roles(), true)) {
        // GQAR (og evt. fremtidige specialroller) styres af deres egen, separate logik.
        return false;
    }
    static $cache = [];
    $key = $user['organization_id'] . ':' . $user['role'];
    if (!isset($cache[$key])) {
        $db = get_db();
        $stmt = $db->prepare('SELECT * FROM role_permissions WHERE organization_id = ? AND role = ?');
        $stmt->execute([$user['organization_id'], $user['role']]);
        $rows = [];
        foreach ($stmt->fetchAll() as $row) {
            $rows[$row['module']] = $row;
        }
        $cache[$key] = $rows;
    }
    $row = $cache[$key][$module] ?? null;
    if (!$row) {
        return false;
    }
    $col = 'can_' . $action;
    return (bool) ($row[$col] ?? false);
}

function seed_default_permissions(int $organizationId): void {
    $db = get_db();
    $adminOnlyModules = ['users', 'lists'];
    // quality_objectives er bevidst IKKE i $adminOnlyModules (som ville give alle ikke-admin-roller
    // nul adgang) — den skal give FULD adgang til netop Ledelse som udgangspunkt, nul til de andre,
    // håndteret i sin egen gren nedenfor.
    $stmt = $db->prepare('
        INSERT INTO role_permissions (organization_id, role, module, can_view, can_create, can_edit, can_delete)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ');
    foreach (permission_roles() as $role) {
        foreach (permission_modules() as $module) {
            if ($module === 'quality_objectives') {
                $isLedelse = ($role === 'ledelse');
                $view = $create = $edit = $isLedelse ? 1 : 0;
                $delete = 0;
            } elseif (in_array($module, $adminOnlyModules, true)) {
                $view = $create = $edit = $delete = 0;
            } else {
                $view = 1;
                $edit = ($role === 'editor') ? 1 : 0;
                // Sager kan registreres af alle roller, ikke kun Redaktør — opret-reglen er bredere end rediger-reglen for netop dette modul.
                $create = ($module === 'cases') ? 1 : $edit;
                $delete = 0;
            }
            $stmt->execute([$organizationId, $role, $module, $view, $create, $edit, $delete]);
        }
    }
}

function seed_default_lists(int $organizationId): void {
    $db = get_db();
    $defaults = [
        'document_category' => [
            ['Procedure', 'Procedure'],
            ['Arbejdsinstruktion', 'Work instruction'],
            ['Formular', 'Form'],
            ['Politik', 'Policy'],
            ['Leverance-kvalitetsplan', 'Deliverable quality plan'],
        ],
        // record_type er bevidst tom: alle de typer, der tidligere blev seedet her
        // (Kompetencematrix, Kalibreringsbevis, Mødereferat, Træningsbevis, Ledelsens
        // evaluering), har nu deres eget funktionelle hjem (Møder, Medarbejdere, Udstyr).
        // Optegnelser er nedlagt fra navigationen (Fase 5), så en ny organisation skal
        // ikke bootstrappes ind i den gamle, nu modstridende opsætning. Hvis en fremtidig
        // optegnelsestype dukker op uden et naturligt modul, tilføjes den her igen —
        // men kun hvis den reelt ikke kan gives et funktionelt hjem (jf. beslutningen om
        // ikke at genindføre en "Andet"-skuffe).
        'risk_category' => [
            ['Strategisk', 'Strategic'],
            ['Operationel', 'Operational'],
            ['Leverandør', 'Supplier'],
            ['IT', 'IT'],
            ['Andet', 'Other'],
        ],
        'opportunity_category' => [
            ['Nyt marked', 'New market'],
            ['Procesforbedring', 'Process improvement'],
            ['Partnerskab', 'Partnership'],
            ['Produktudvikling', 'Product development'],
            ['Andet', 'Other'],
        ],
        'supplier_category' => [
            ['Vare', 'Goods'],
            ['Service', 'Service'],
            ['Underleverandør af produktion', 'Production subcontractor'],
            ['Rådgivning', 'Consulting'],
            ['Andet', 'Other'],
        ],
    ];

    $stmt = $db->prepare('INSERT INTO list_items (organization_id, list_type, label_da, label_en, sort_order) VALUES (?, ?, ?, ?, ?)');
    foreach ($defaults as $listType => $items) {
        foreach ($items as $i => $pair) {
            $stmt->execute([$organizationId, $listType, $pair[0], $pair[1], $i + 1]);
        }
    }
}

function can_edit_documents(array $user): bool {
    return has_permission($user, 'documents', 'edit');
}

function can_approve_documents(array $user): bool {
    return in_array($user['role'], ['admin', 'approver'], true);
}

// Almindelige brugere ("user") skal kun se dokumenter i deres gyldige, godkendte form —
// kladder, dokumenter til godkendelse og udgåede dokumenter er "arbejdsgangen", som kun
// redaktør, godkender og admin skal forholde sig til. GQAR styres af sin egen, separate
// kontraktbegrænsning og indgår ikke her.
function can_view_all_document_statuses(array $user): bool {
    return in_array($user['role'], ['admin', 'editor', 'approver'], true);
}

/**
 * Hvilke dokumenter må $user se, udtrykt som et SQL-fragment der kan lægges til en
 * forespørgsels WHERE-klausul (starter med " AND ..." eller er en tom streng for fuld
 * adgang), plus de ekstra bind-parametre fragmentet kræver (GQAR's kontraktliste).
 * Dette er det ENE sted, der afgør dokumentsynlighed i lister/dropdowns — alle
 * forespørgsler, der henter flere dokumenter på én gang, skal bruge denne i stedet
 * for selv at genskrive reglen.
 */
function document_visibility_sql(array $user, string $alias = 'd'): array {
    if (is_gqar($user)) {
        [$clause, $params] = contract_in_clause("{$alias}.baseline_reference", $user['gqar_contract_references']);
        return [" AND {$alias}.is_configuration_item = 1 AND {$alias}.status = 'Godkendt' AND {$clause}", $params];
    }
    if (can_view_all_document_statuses($user)) {
        return ['', []];
    }
    return [" AND {$alias}.status = 'Godkendt'", []];
}

/**
 * Samme regel som document_visibility_sql(), men for ét allerede hentet dokument —
 * brugt når man tjekker adgang til en enkelt side (dokumentside, download) i stedet
 * for at filtrere en liste. $doc skal mindst indeholde status, is_configuration_item
 * og baseline_reference (for dokumentets egen status — se kaldestedets kommentar i
 * download.php, hvor felterne er omdøbt pga. en navnekollision med versionens status).
 */
function document_is_visible(array $user, array $doc): bool {
    if (is_gqar($user)) {
        return (bool) ($doc['is_configuration_item'] ?? false)
            && ($doc['status'] ?? null) === 'Godkendt'
            && user_has_contract($user, $doc['baseline_reference'] ?? null);
    }
    if (can_view_all_document_statuses($user)) {
        return true;
    }
    return ($doc['status'] ?? null) === 'Godkendt';
}

function can_manage_cases(array $user): bool {
    return has_permission($user, 'cases', 'edit');
}

function can_create_cases(array $user): bool {
    return has_permission($user, 'cases', 'create');
}

function can_manage_records(array $user): bool {
    return has_permission($user, 'records', 'edit');
}

function can_manage_audits(array $user): bool {
    return has_permission($user, 'audits', 'edit');
}

function can_manage_equipment(array $user): bool {
    return has_permission($user, 'equipment', 'edit');
}

function mismatch_class(?int $systemCount, ?int $manualCount): string {
    if ($manualCount === null) {
        return 'badge badge-neutral';
    }
    return $systemCount === $manualCount ? 'badge badge-success' : 'badge badge-danger';
}

function mismatch_label(?int $systemCount, ?int $manualCount): string {
    if ($manualCount === null) {
        return '—';
    }
    return $systemCount === $manualCount ? t('mgmtreview.match') : t('mgmtreview.mismatch');
}

function can_manage_risks(array $user): bool {
    return has_permission($user, 'risks', 'edit');
}

function get_entity_contracts(string $table, string $fkColumn, int $entityId): array {
    $db = get_db();
    $stmt = $db->prepare("SELECT contract_reference FROM {$table} WHERE {$fkColumn} = ? ORDER BY contract_reference");
    $stmt->execute([$entityId]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

function save_entity_contracts(string $table, string $fkColumn, int $entityId, array $contractRefs): void {
    $db = get_db();
    $stmt = $db->prepare("DELETE FROM {$table} WHERE {$fkColumn} = ?");
    $stmt->execute([$entityId]);
    $contractRefs = array_values(array_unique(array_filter($contractRefs, fn($c) => $c !== '')));
    if ($contractRefs) {
        $stmt = $db->prepare("INSERT INTO {$table} ({$fkColumn}, contract_reference) VALUES (?, ?)");
        foreach ($contractRefs as $ref) {
            $stmt->execute([$entityId, $ref]);
        }
    }
}

function user_has_contract(array $user, ?string $contractRef): bool {
    if ($contractRef === null || $contractRef === '') {
        return false;
    }
    return in_array($contractRef, $user['gqar_contract_references'] ?? [], true);
}

// Bygger "AND col IN (?, ?, ...)" ud fra brugerens kontraktliste, eller en umulig
// betingelse hvis listen er tom (så en GQAR uden kontrakter ikke ser noget som helst).
function contract_in_clause(string $column, array $contractRefs): array {
    if (!$contractRefs) {
        return ["1 = 0", []];
    }
    $placeholders = implode(',', array_fill(0, count($contractRefs), '?'));
    return ["{$column} IN ({$placeholders})", $contractRefs];
}

function count_open_counterfeit_cases(int $supplierId): int {
    $db = get_db();
    $stmt = $db->prepare("SELECT COUNT(*) FROM cases WHERE supplier_id = ? AND type = 'Mistænkt forfalsket del' AND status != 'Lukket'");
    $stmt->execute([$supplierId]);
    return (int) $stmt->fetchColumn();
}

function count_open_supplier_complaint_cases(int $supplierId): int {
    $db = get_db();
    $stmt = $db->prepare("SELECT COUNT(*) FROM cases WHERE supplier_id = ? AND type = 'Leverandør reklamation' AND status != 'Lukket'");
    $stmt->execute([$supplierId]);
    return (int) $stmt->fetchColumn();
}

function is_gqar(array $user): bool {
    return $user['role'] === 'gqar';
}

function deny_gqar(array $user): void {
    if (is_gqar($user)) {
        http_response_code(403);
        echo t('error.forbidden');
        exit;
    }
}

function can_manage_customers(array $user): bool {
    return has_permission($user, 'customers', 'edit');
}

function can_manage_suppliers(array $user): bool {
    return has_permission($user, 'suppliers', 'edit');
}

function supplier_category_options(): array {
    return list_active_values('supplier_category');
}

function supplier_category_label(string $category): string {
    return list_value_label('supplier_category', $category);
}

function supplier_status_label(string $status): string {
    return t('supplier_status.' . $status);
}

function supplier_status_class(string $status): string {
    return match ($status) {
        'Godkendt' => 'badge badge-success',
        'Under vurdering' => 'badge badge-warning',
        'Afvist', 'Udfaset' => 'badge badge-danger',
        default => 'badge badge-neutral',
    };
}

function risk_score(int $probability, int $consequence): int {
    return $probability * $consequence;
}

function risk_band(int $score): string {
    return match (true) {
        $score >= 15 => 'Kritisk',
        $score >= 10 => 'Høj',
        $score >= 5 => 'Mellem',
        default => 'Lav',
    };
}

function risk_band_label(string $band): string {
    return t('risk_band.' . $band);
}

function risk_band_class(string $band): string {
    return match ($band) {
        'Kritisk' => 'badge badge-danger',
        'Høj' => 'badge badge-risk-high',
        'Mellem' => 'badge badge-warning',
        default => 'badge badge-success',
    };
}

function risk_category_label(string $category): string {
    return list_value_label('risk_category', $category);
}

function opportunity_score(int $probability, int $gain): int {
    return $probability * $gain;
}

// Muligheder får bevidst kun tre, enkle niveauer - ingen sandsynlighed/konsekvens-matrix som
// for risici (besluttet: "simpelt høj, mellem, lav"). Samme grænseværdier som risk_band(),
// men Kritisk/Høj slås sammen til ét "Høj"-niveau - en attraktiv mulighed har ikke brug for
// en ekstra, alarmerende "kritisk"-gradering.
function opportunity_band(int $score): string {
    return match (true) {
        $score >= 10 => 'Høj',
        $score >= 5 => 'Mellem',
        default => 'Lav',
    };
}

function opportunity_band_label(string $band): string {
    // Genbruger risk_band.*-teksterne (Lav/Mellem/Høj) - samme ord, samme betydning.
    return t('risk_band.' . $band);
}

function opportunity_band_class(string $band): string {
    // Modsat farvelogik af risk_band_class(): en høj-prioriteret mulighed er attraktiv
    // (grøn), ikke alarmerende (rød) som en høj risiko.
    return match ($band) {
        'Høj' => 'badge badge-success',
        'Mellem' => 'badge badge-warning',
        default => 'badge badge-neutral',
    };
}

function opportunity_category_label(string $category): string {
    return list_value_label('opportunity_category', $category);
}

function risk_status_label(string $status): string {
    return t('risk_status.' . $status);
}

function risk_status_class(string $status): string {
    return match ($status) {
        'Lukket' => 'badge badge-success',
        'Under behandling' => 'badge badge-warning',
        default => 'badge badge-neutral',
    };
}

function equipment_criticality_label(string $value): string {
    return t('equipment_criticality.' . $value);
}

function equipment_criticality_class(string $value): string {
    return $value === 'Kritisk' ? 'badge badge-danger' : 'badge badge-neutral';
}

function equipment_status_label(string $value): string {
    return t('equipment_status.' . $value);
}

function equipment_status_class(string $value): string {
    return $value === 'Aktiv' ? 'badge badge-success' : 'badge badge-neutral';
}

function quality_objective_status_label(string $status): string {
    return t('quality_objective_status.' . $status);
}

function quality_objective_status_class(string $status): string {
    return match ($status) {
        'Opnået', 'På kurs' => 'badge badge-success',
        'Ikke på kurs' => 'badge badge-danger',
        default => 'badge badge-neutral', // 'Ny', 'Opgivet'
    };
}

/**
 * Admin har altid adgang; Ledelse har adgang via det almindelige tilladelses-modul
 * 'quality_objectives' (samme 'view'-tjek som selve oversigten i quality_objectives.php,
 * så en rolle der kan se listen ikke kan blive mødt af en 403 på detaljesiden); OG
 * målets egen ejer har adgang til netop dette ene mål (til at indberette målinger og
 * sætte sin egen påmindelsesfrist), uden at få generel adgang til oversigten over alle
 * kvalitetsmål — samme mønster som can_manage_employee(). Hvorvidt adgangen også giver
 * ret til at REDIGERE afgøres separat, med has_permission(..., 'edit') på kaldestedet.
 */
function can_manage_quality_objective(array $user, array $objective): bool {
    return has_permission($user, 'quality_objectives', 'view')
        || (int) $user['id'] === (int) ($objective['owner_user_id'] ?? 0);
}

function quality_objective_target_label(array $objective): string {
    $direction = ($objective['target_direction'] ?? '<=') === '>=' ? '≥' : '≤';
    $value = number_format((float) ($objective['target_value'] ?? 0), 2, ',', '.');
    $unit = !empty($objective['unit']) ? ' ' . $objective['unit'] : '';
    return $direction . ' ' . $value . $unit;
}

function audit_type_label(string $value): string {
    return t('audit_type.' . $value);
}

function equipment_outcome_label(string $value): string {
    return t('equipment_outcome.' . $value);
}

function equipment_outcome_class(string $value): string {
    return match ($value) {
        'Ikke godkendt' => 'badge badge-danger',
        'Justeret' => 'badge badge-warning',
        default => 'badge badge-success',
    };
}

function audit_status_label(string $status): string {
    return t('audit_status.' . $status);
}

// Kompetence- og uddannelsesmodul: status udregnes altid ud fra datoerne i
// employee_qualifications i stedet for at blive gemt, så den aldrig kan gå i utakt.
function qualification_status(array $row): string {
    if (empty($row['obtained_date'])) {
        return 'planned';
    }
    if (empty($row['expiry_date'])) {
        return 'valid';
    }
    $today = new DateTimeImmutable('today');
    $expiry = new DateTimeImmutable($row['expiry_date']);
    if ($expiry < $today) {
        return 'expired';
    }
    if ($expiry <= $today->modify('+' . COMPETENCE_DUE_SOON_DAYS . ' days')) {
        return 'expiring';
    }
    return 'valid';
}

function qualification_status_label(string $status): string {
    return t('competence.status.' . $status);
}

function qualification_status_class(string $status): string {
    return match ($status) {
        'valid' => 'badge badge-success',
        'expiring' => 'badge badge-warning',
        'expired' => 'badge badge-danger',
        default => 'badge badge-neutral',
    };
}

// Kompakt farvemarkør til kompetencematricen, som en fuld badge ikke skalerer godt i
// (for lidt plads når der kommer mange kvalifikationer som kolonner).
function qualification_status_dot_class(string $status): string {
    return match ($status) {
        'valid' => 'matrix-dot matrix-dot-success',
        'expiring' => 'matrix-dot matrix-dot-warning',
        'expired' => 'matrix-dot matrix-dot-danger',
        default => 'matrix-dot matrix-dot-neutral',
    };
}

function can_manage_competence(array $user): bool {
    return $user['role'] === 'admin';
}

/**
 * Admin har altid adgang; medarbejderens egen nærmeste leder har adgang til netop
 * denne ene medarbejder, uden at få generel adgang til employees.php. Generel regel,
 * ikke kun til offboarding (tidligere navn var can_manage_employee_offboarding) —
 * bruges også til at afgøre om en leder kan se/redigere sin medarbejders
 * kvalifikationsstatus (employee_qualification.php) og hente dens dokumentation
 * (download_qualification_evidence.php).
 */
function can_manage_employee(array $user, array $employee): bool {
    return $user['role'] === 'admin' || (int) $user['id'] === (int) ($employee['manager_user_id'] ?? 0);
}

// =====================================================================
// Fratrædelse / offboarding — medarbejdere uden login og systembrugere
// =====================================================================

/**
 * Åbne punkter for en medarbejder uden login: kvalifikationer der er udløbet
 * eller udløber snart, og dokumenter medarbejderen skal kvittere for læsning
 * af, men ikke har. Et punkt forsvinder herfra, så snart det er logget som
 * lukket i offboarding_log - de underliggende rækker ændres ikke.
 */
function get_employee_open_items(PDO $db, array $employee): array {
    $orgId = $employee['organization_id'];
    $employeeId = $employee['id'];
    $items = [];

    $stmt = $db->prepare('
        SELECT eq.qualification_id, eq.obtained_date, eq.expiry_date, q.name AS qualification_name
        FROM employee_qualifications eq
        JOIN qualifications q ON q.id = eq.qualification_id
        WHERE eq.organization_id = ? AND eq.employee_id = ?
            AND NOT EXISTS (
                SELECT 1 FROM offboarding_log ol
                WHERE ol.subject_type = \'employee\' AND ol.subject_id = ? AND ol.item_type = \'qualification\'
                    AND ol.item_id = eq.qualification_id AND ol.action = \'closed_not_relevant\'
            )
    ');
    $stmt->execute([$orgId, $employeeId, $employeeId]);
    foreach ($stmt->fetchAll() as $eq) {
        $status = qualification_status($eq);
        if ($status !== 'expiring' && $status !== 'expired') {
            continue;
        }
        $items[] = [
            'item_type' => 'qualification',
            'item_id' => (int) $eq['qualification_id'],
            'type_label' => t('offboard.type.qualification'),
            'label' => $eq['qualification_name'] . ' — ' . ($status === 'expired'
                ? t('offboard.item.quali_expired', ['date' => format_date($eq['expiry_date'])])
                : t('offboard.item.quali_expiring', ['date' => format_date($eq['expiry_date'])])),
            'urgent' => $status === 'expired',
        ];
    }

    $stmt = $db->prepare("
        SELECT d.id, d.doc_number, d.title
        FROM documents d
        WHERE d.organization_id = ? AND d.requires_acknowledgment = 1 AND d.status = 'Godkendt' AND d.current_version_id IS NOT NULL
            AND NOT EXISTS (SELECT 1 FROM document_acknowledgments da WHERE da.version_id = d.current_version_id AND da.employee_id = ?)
            AND NOT EXISTS (
                SELECT 1 FROM offboarding_log ol
                WHERE ol.subject_type = 'employee' AND ol.subject_id = ? AND ol.item_type = 'document_acknowledgment'
                    AND ol.item_id = d.id AND ol.action = 'closed_not_relevant'
            )
    ");
    $stmt->execute([$orgId, $employeeId, $employeeId]);
    foreach ($stmt->fetchAll() as $doc) {
        $items[] = [
            'item_type' => 'document_acknowledgment',
            'item_id' => (int) $doc['id'],
            'type_label' => t('offboard.type.document_acknowledgment'),
            'label' => $doc['doc_number'] . ' — ' . $doc['title'],
            'urgent' => false,
        ];
    }

    return $items;
}

/**
 * Åbne punkter for en systembruger: alt ejerskab og alle tildelinger, der
 * reelt peger på denne bruger lige nu. Et punkt forsvinder herfra i det
 * øjeblik den underliggende ejer/tildeling ændres - ingen offboarding_log-
 * filtrering nødvendig her, i modsætning til medarbejder-siden.
 */
function get_user_open_items(PDO $db, array $targetUser): array {
    $orgId = $targetUser['organization_id'];
    $uid = $targetUser['id'];
    $items = [];

    $stmt = $db->prepare('SELECT id, doc_number, title FROM documents WHERE organization_id = ? AND owner_id = ?');
    $stmt->execute([$orgId, $uid]);
    foreach ($stmt->fetchAll() as $row) {
        $items[] = ['item_type' => 'document_owner', 'item_id' => (int) $row['id'], 'type_label' => t('offboard.type.document_owner'), 'label' => $row['doc_number'] . ' — ' . $row['title']];
    }

    $stmt = $db->prepare("
        SELECT v.id, d.doc_number, d.title
        FROM document_versions v JOIN documents d ON d.id = v.document_id
        WHERE d.organization_id = ? AND v.assigned_approver_id = ? AND v.status = 'Til godkendelse'
    ");
    $stmt->execute([$orgId, $uid]);
    foreach ($stmt->fetchAll() as $row) {
        $items[] = ['item_type' => 'document_approval', 'item_id' => (int) $row['id'], 'type_label' => t('offboard.type.document_approval'), 'label' => $row['doc_number'] . ' — ' . $row['title']];
    }

    $stmt = $db->prepare('SELECT id, name FROM suppliers WHERE organization_id = ? AND owner_id = ?');
    $stmt->execute([$orgId, $uid]);
    foreach ($stmt->fetchAll() as $row) {
        $items[] = ['item_type' => 'supplier_owner', 'item_id' => (int) $row['id'], 'type_label' => t('offboard.type.supplier_owner'), 'label' => $row['name']];
    }

    $stmt = $db->prepare('SELECT id, title FROM risks WHERE organization_id = ? AND owner_id = ?');
    $stmt->execute([$orgId, $uid]);
    foreach ($stmt->fetchAll() as $row) {
        $items[] = ['item_type' => 'risk_owner', 'item_id' => (int) $row['id'], 'type_label' => t('offboard.type.risk_owner'), 'label' => $row['title']];
    }

    $stmt = $db->prepare('SELECT id, name FROM equipment WHERE organization_id = ? AND responsible_id = ?');
    $stmt->execute([$orgId, $uid]);
    foreach ($stmt->fetchAll() as $row) {
        $items[] = ['item_type' => 'equipment_responsible', 'item_id' => (int) $row['id'], 'type_label' => t('offboard.type.equipment_responsible'), 'label' => $row['name']];
    }

    $stmt = $db->prepare('SELECT id, title FROM records WHERE organization_id = ? AND owner_id = ?');
    $stmt->execute([$orgId, $uid]);
    foreach ($stmt->fetchAll() as $row) {
        $items[] = ['item_type' => 'record_owner', 'item_id' => (int) $row['id'], 'type_label' => t('offboard.type.record_owner'), 'label' => $row['title']];
    }

    $stmt = $db->prepare("SELECT id, title FROM cases WHERE organization_id = ? AND assigned_to = ? AND status != 'Lukket'");
    $stmt->execute([$orgId, $uid]);
    foreach ($stmt->fetchAll() as $row) {
        $items[] = ['item_type' => 'case_assigned', 'item_id' => (int) $row['id'], 'type_label' => t('offboard.type.case_assigned'), 'label' => $row['title']];
    }

    return $items;
}

function log_offboarding_action(string $subjectType, int $subjectId, string $itemType, int $itemId, string $itemLabel, string $action, ?int $newOwnerId, ?string $note, array $performedBy): void {
    $db = get_db();
    $stmt = $db->prepare('
        INSERT INTO offboarding_log (organization_id, subject_type, subject_id, item_type, item_id, item_label, action, new_owner_id, note, performed_by)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ');
    $stmt->execute([
        $performedBy['organization_id'], $subjectType, $subjectId, $itemType, $itemId, $itemLabel, $action, $newOwnerId, $note, $performedBy['id'],
    ]);
}

/**
 * Udfører selve omfordelingen/overtagelsen af ét åbent punkt for en
 * systembruger: opdaterer ejer/tildeling i den rigtige tabel og logger det.
 */
function reassign_user_open_item(PDO $db, int $subjectUserId, array $item, int $newOwnerId, array $performedBy): void {
    $column = match ($item['item_type']) {
        'document_owner' => ['documents', 'owner_id'],
        'document_approval' => ['document_versions', 'assigned_approver_id'],
        'supplier_owner' => ['suppliers', 'owner_id'],
        'risk_owner' => ['risks', 'owner_id'],
        'equipment_responsible' => ['equipment', 'responsible_id'],
        'record_owner' => ['records', 'owner_id'],
        'case_assigned' => ['cases', 'assigned_to'],
        default => null,
    };
    if ($column === null) {
        return;
    }
    [$table, $col] = $column;
    $stmt = $db->prepare("UPDATE {$table} SET {$col} = ? WHERE id = ?");
    $stmt->execute([$newOwnerId, $item['item_id']]);

    $action = $newOwnerId === (int) $performedBy['id'] ? 'taken_over' : 'reassigned';
    log_offboarding_action('user', $subjectUserId, $item['item_type'], $item['item_id'], $item['label'], $action, $newOwnerId, null, $performedBy);
}

/**
 * Samlet aktivitetslog for én systembruger: egne hændelser (user_log - oprettelse,
 * navn/e-mail/rolle-ændringer, adgangskode) plus fratrædelseshændelser
 * (offboarding_log), sammenflettet i ét kronologisk forløb, nyeste først.
 */
function get_user_log_entries(PDO $db, array $targetUser): array {
    $uid = $targetUser['id'];
    $entries = [];

    $stmt = $db->prepare('
        SELECT ul.created_at, ul.action, ul.details, u.name AS actor_name
        FROM user_log ul
        JOIN users u ON u.id = ul.performed_by
        WHERE ul.target_user_id = ?
    ');
    $stmt->execute([$uid]);
    foreach ($stmt->fetchAll() as $row) {
        $isCreated = $row['action'] === 'Bruger oprettet';
        $isAttachment = str_starts_with($row['action'], 'Fil ');
        $entries[] = [
            'created_at' => $row['created_at'],
            'actor' => $row['actor_name'],
            'title' => $row['action'],
            'detail' => $row['details'] ?: null,
            'category' => $isCreated ? 'account' : ($isAttachment ? 'attachment' : 'access'),
            'tone' => $isCreated ? 'neutral' : ($isAttachment ? 'attachment' : 'info'),
        ];
    }

    $stmt = $db->prepare('
        SELECT ol.*, u.name AS performed_by_name, nu.name AS new_owner_name
        FROM offboarding_log ol
        JOIN users u ON u.id = ol.performed_by
        LEFT JOIN users nu ON nu.id = ol.new_owner_id
        WHERE ol.subject_type = \'user\' AND ol.subject_id = ?
    ');
    $stmt->execute([$uid]);
    foreach ($stmt->fetchAll() as $row) {
        $entries[] = offboarding_log_entry_to_timeline_row($row);
    }

    usort($entries, fn($a, $b) => strcmp($b['created_at'], $a['created_at']));

    return $entries;
}

/**
 * Samme princip som get_user_log_entries(), men for en medarbejder: egne
 * hændelser (employee_log - oprettelse, kvalifikationer, generelle opdateringer)
 * plus fratrædelseshændelser (offboarding_log).
 */
function get_employee_log_entries(PDO $db, array $employee): array {
    $employeeId = $employee['id'];
    $entries = [];

    $stmt = $db->prepare('
        SELECT el.created_at, el.action, el.details, u.name AS actor_name
        FROM employee_log el
        JOIN users u ON u.id = el.user_id
        WHERE el.employee_id = ?
    ');
    $stmt->execute([$employeeId]);
    foreach ($stmt->fetchAll() as $row) {
        $isQualification = $row['action'] === 'Kvalifikation tildelt';
        $isAttachment = str_starts_with($row['action'], 'Fil ');
        $category = $isQualification ? 'qualification' : ($isAttachment ? 'attachment' : 'account');
        $entries[] = [
            'created_at' => $row['created_at'],
            'actor' => $row['actor_name'],
            'title' => $row['action'],
            'detail' => $row['details'] ?: null,
            'category' => $category,
            'tone' => $isQualification ? 'qualification' : ($isAttachment ? 'attachment' : 'neutral'),
        ];
    }

    $stmt = $db->prepare('
        SELECT ol.*, u.name AS performed_by_name, nu.name AS new_owner_name
        FROM offboarding_log ol
        JOIN users u ON u.id = ol.performed_by
        LEFT JOIN users nu ON nu.id = ol.new_owner_id
        WHERE ol.subject_type = \'employee\' AND ol.subject_id = ?
    ');
    $stmt->execute([$employeeId]);
    foreach ($stmt->fetchAll() as $row) {
        $entries[] = offboarding_log_entry_to_timeline_row($row);
    }

    usort($entries, fn($a, $b) => strcmp($b['created_at'], $a['created_at']));

    return $entries;
}

/**
 * Normaliserer én offboarding_log-række til samme form som user_log/employee_log,
 * så de to kan vises i ét samlet, sammenflettet forløb.
 */
function offboarding_log_entry_to_timeline_row(array $row): array {
    $subjectLevelTypes = ['request', 'deactivation', 'employee', 'user'];
    $detail = null;
    if (!in_array($row['item_type'], $subjectLevelTypes, true)) {
        $detail = $row['item_label'];
        if ($row['new_owner_name']) {
            $detail .= ' → ' . $row['new_owner_name'];
        }
    }
    if ($row['note']) {
        $detail = ($detail ? $detail . ' — ' : '') . '"' . $row['note'] . '"';
    }

    $category = $row['action'] === 'reactivated' ? 'reactivated' : 'offboarding';
    $tone = match ($row['action']) {
        'deactivated' => 'danger',
        'reactivated' => 'success',
        default => 'warn',
    };

    return [
        'created_at' => $row['created_at'],
        'actor' => $row['performed_by_name'],
        'title' => t('offboard.log.action.' . $row['action']),
        'detail' => $detail,
        'category' => $category,
        'tone' => $tone,
    ];
}

function audit_status_class(string $status): string {
    return match ($status) {
        'Gennemført' => 'badge badge-success',
        'Aflyst' => 'badge badge-danger',
        default => 'badge badge-neutral',
    };
}

function record_type_label(string $type): string {
    return list_value_label('record_type', $type);
}

function record_type_defaults(string $type): array {
    return match ($type) {
        'Kompetencematrix' => ['retention' => 3, 'months' => 3],
        'Kalibreringsbevis' => ['retention' => 5, 'months' => 12],
        'Mødereferat' => ['retention' => 5, 'months' => 0],
        'Træningsbevis' => ['retention' => 5, 'months' => 12],
        default => ['retention' => 5, 'months' => 0],
    };
}

function case_status_class(string $status): string {
    return match ($status) {
        'Lukket' => 'badge badge-success',
        'Handling igangsat' => 'badge badge-warning',
        default => 'badge badge-neutral',
    };
}

// Effektivitetstjek af korrigerende handlinger (ISO 9001 pkt. 10.2): status udregnes
// altid ud fra sagens felter i stedet for at blive gemt separat, så den aldrig kan
// gå i utakt (samme princip som qualification_status() for kompetencematricen).
// 'none'         - sagen er ikke lukket, eller der er ingen korrigerende handling at tjekke
// 'pending_date' - lukket med korrigerende handling, men sagsbehandler har ikke sat en tjek-dato endnu
// 'planned'      - tjek-dato sat, ligger længere ude end due-soon-vinduet
// 'due_soon'     - tjek-dato nærmer sig
// 'overdue'      - tjek-dato er overskredet uden registreret resultat
// 'effective'    - tjekket er udført og handlingen var effektiv
function effectiveness_status(array $case): string {
    if ($case['status'] !== 'Lukket' || empty($case['corrective_action'])) {
        return 'none';
    }
    if (($case['effectiveness_result'] ?? null) === 'Effektiv') {
        return 'effective';
    }
    if (empty($case['effectiveness_review_due'])) {
        return 'pending_date';
    }
    $today = new DateTimeImmutable('today');
    $due = new DateTimeImmutable($case['effectiveness_review_due']);
    if ($due < $today) {
        return 'overdue';
    }
    if ($due <= $today->modify('+' . EFFECTIVENESS_DUE_SOON_DAYS . ' days')) {
        return 'due_soon';
    }
    return 'planned';
}

function effectiveness_status_label(string $status): string {
    return t('effectiveness.status.' . $status);
}

function effectiveness_status_class(string $status): string {
    return match ($status) {
        'effective' => 'badge badge-success',
        'due_soon' => 'badge badge-warning',
        'overdue' => 'badge badge-danger',
        default => 'badge badge-neutral',
    };
}

function severity_class(?string $severity): string {
    return match ($severity) {
        'Høj' => 'badge badge-danger',
        'Mellem' => 'badge badge-warning',
        'Lav' => 'badge badge-success',
        default => 'badge badge-neutral',
    };
}

// Simple, faste streg-ikoner til sidebar-navigationen. Rene SVG-strenge (ikke
// brugerdata), så de outputtes direkte uden h().
function nav_icon(string $key): string {
    $icons = [
        'documents' => '<path d="M14 2H7a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="M9 13h6M9 17h6"/>',
        'cases' => '<path d="M10.3 3.9 1.9 18a2 2 0 0 0 1.7 3h16.8a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
        'records' => '<rect x="2.5" y="4" width="19" height="5" rx="1"/><path d="M4 9v9a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9"/><path d="M10 13h4"/>',
        'meetings' => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
        'audits' => '<rect x="6" y="3" width="12" height="18" rx="2"/><path d="M9 3v2a1 1 0 0 0 1 1h4a1 1 0 0 0 1-1V3"/><path d="m9 13 2 2 4-4"/>',
        'equipment' => '<path d="M14.7 6.3a4 4 0 0 1-5.4 5.4L4 17l3 3 5.3-5.3a4 4 0 0 1 5.4-5.4l-2.7 2.7-2-2Z"/>',
        'risks' => '<path d="M12 2 3 6v6c0 5 4 8.5 9 10 5-1.5 9-5 9-10V6l-9-4Z"/><path d="M12 8v4"/><path d="M12 16h.01"/>',
        'suppliers' => '<rect x="1" y="9" width="13" height="8" rx="1"/><path d="M14 11h4l4 3v3h-2"/><circle cx="6" cy="19" r="1.6"/><circle cx="17" cy="19" r="1.6"/>',
        'quality_objectives' => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1.2" fill="currentColor"/>',
        'reports' => '<path d="M4 20V10M12 20V4M20 20v-7"/>',
        'contract' => '<path d="M14 2H7a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="m8.5 15 2 2 4-4.5"/>',
        'customers' => '<path d="M3 21V9l9-5 9 5v12"/><path d="M9 21v-6h6v6"/>',
        'templates' => '<rect x="4" y="3" width="13" height="13" rx="1.5"/><path d="M20 8v11a2 2 0 0 1-2 2H7"/>',
        'users' => '<circle cx="12" cy="8" r="3.5"/><path d="M5 20c0-3.5 3-6 7-6s7 2.5 7 6"/>',
        'competence' => '<path d="M12 3 2 8l10 5 10-5-10-5Z"/><path d="M6 10.5V15c0 1.5 3 3 6 3s6-1.5 6-3v-4.5"/>',
        'organization' => '<circle cx="12" cy="5" r="2.5"/><circle cx="5" cy="19" r="2.5"/><circle cx="19" cy="19" r="2.5"/><path d="M12 7.5v4M5 16.5v-3h14v3M12 11.5H5m7 0h7"/>',
        'lists' => '<path d="M8 6h13M8 12h13M8 18h13"/><circle cx="3.5" cy="6" r="1.3"/><circle cx="3.5" cy="12" r="1.3"/><circle cx="3.5" cy="18" r="1.3"/>',
        'permissions' => '<path d="M12 2 4 5v6c0 5 3.5 8.5 8 10 4.5-1.5 8-5 8-10V5l-8-3Z"/><circle cx="12" cy="11" r="2"/><path d="M12 13v3"/>',
        'system_settings' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09a1.65 1.65 0 0 0-1-1.51 1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09a1.65 1.65 0 0 0 1.51-1 1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1Z"/>',
        'help' => '<circle cx="12" cy="12" r="9.5"/><path d="M9.5 9.2a2.5 2.5 0 1 1 3.9 2.4c-.8.5-1.4.9-1.4 2"/><path d="M12 17h.01"/>',
        'logout' => '<path d="M9 21H6a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h3"/><path d="M15 16.5 20 12l-5-4.5"/><path d="M20 12H9"/>',
        'export_csv' => '<path d="M12 3v12M7 10l5 5 5-5"/><path d="M4 19h16"/>',
    ];
    $path = $icons[$key] ?? '';
    return '<svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $path . '</svg>';
}

function render_header(string $title, bool $noindex = false): void {
    $user = current_user();
    $currentScript = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $isCurrent = fn (string $script): string => $currentScript === $script ? ' sidebar-link-active' : '';
    ?>
    <!DOCTYPE html>
    <html lang="<?= h(current_language()) ?>">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <?php if ($noindex): ?>
            <meta name="robots" content="noindex, nofollow">
        <?php endif; ?>
        <title><?= h($title) ?> - <?= h(t('brand.name')) ?></title>
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@tabler/icons-webfont@latest/dist/tabler-icons.min.css">
        <?php
        // Cache-busting: et hostingens cache-lag (LiteSpeed/CDN foran qmspartner.dk) cacher
        // css/style.css pr. eksakt URL, uafhængigt af filens egen Last-Modified-dato - et
        // manuelt, håndskrevet versionstal (?v=72) blev tidligere glemt opdateret ved en
        // levering, så ændringer i style.css ikke slog igennem for besøgende, selvom filen
        // på serveren var korrekt rettet. filemtime() gør tallet automatisk og altid korrekt.
        $cssPath = dirname(__DIR__) . '/css/style.css';
        $cssVersion = is_file($cssPath) ? filemtime($cssPath) : 1;
        ?>
        <link rel="stylesheet" href="css/style.css?v=<?= (int) $cssVersion ?>">
    </head>
    <body>
    <?php if (is_impersonating()): ?>
        <div class="impersonation-banner">
            <?= h(t('impersonation.banner', ['name' => $user['name'], 'role' => role_label($user['role'])])) ?>
            <a href="stop_impersonation.php"><?= h(t('impersonation.exit')) ?></a>
        </div>
    <?php endif; ?>
    <?php if (!$user): ?>
    <div class="guest-topbar">
        <a href="login.php" class="guest-brand">
            <img src="css/logo.png?v=2" alt="QMSPartner - Quality Management System" class="guest-brand-logo">
        </a>
        <span class="lang-switch">
            <?php foreach (AVAILABLE_LANGUAGES as $code => $label): ?>
                <a href="lang.php?lang=<?= h($code) ?>" class="<?= current_language() === $code ? 'lang-active' : '' ?>" aria-label="<?= h($label) ?>" title="<?= h($label) ?>" style="display:inline-flex; align-items:center; padding:2px;"><?= language_flag_svg($code) ?></a>
            <?php endforeach; ?>
        </span>
    </div>
    <?php endif; ?>
    <div class="app-shell">
    <?php if ($user): ?>
    <aside class="sidebar">
        <a href="home.php" class="sidebar-brand">
            <img src="css/logo.png?v=2" alt="QMSPartner - Quality Management System" class="sidebar-brand-logo">
        </a>
        <nav class="sidebar-nav">
            <?php if (is_gqar($user)): ?>
                <a href="index.php" class="sidebar-link<?= $isCurrent('index.php') ?>"><?= nav_icon('documents') ?><span><?= h(t('nav.documents')) ?></span></a>
                <a href="cases.php" class="sidebar-link<?= $isCurrent('cases.php') ?>"><?= nav_icon('cases') ?><span><?= h(t('nav.cases')) ?></span></a>
                <a href="audits.php" class="sidebar-link<?= $isCurrent('audits.php') ?>"><?= nav_icon('audits') ?><span><?= h(t('nav.audits')) ?></span></a>
                <a href="contract_overview.php" class="sidebar-link<?= $isCurrent('contract_overview.php') ?>"><?= nav_icon('contract') ?><span><?= h(t('nav.contract_overview')) ?></span></a>
            <?php else: ?>
                <?php if (has_permission($user, 'documents')): ?><a href="index.php" class="sidebar-link<?= $isCurrent('index.php') ?>"><?= nav_icon('documents') ?><span><?= h(t('nav.documents')) ?></span></a><?php endif; ?>
                <?php if (has_permission($user, 'cases')): ?><a href="cases.php" class="sidebar-link<?= $isCurrent('cases.php') ?>"><?= nav_icon('cases') ?><span><?= h(t('nav.cases')) ?></span></a><?php endif; ?>
                <?php
                    $showAudits = has_permission($user, 'audits');
                    $showRecords = has_permission($user, 'records');
                    $showEquipment = has_permission($user, 'equipment');
                    $showRisks = has_permission($user, 'risks');
                    $showSuppliers = has_permission($user, 'suppliers');
                    $showQualityObjectives = has_permission($user, 'quality_objectives');
                ?>
                <?php if ($showAudits || $showRecords || $showEquipment || $showRisks || $showSuppliers || $showQualityObjectives): ?>
                    <p class="sidebar-group-label"><?= h(t('nav.operations')) ?></p>
                    <?php if ($showAudits): ?><a href="audits.php" class="sidebar-link<?= $isCurrent('audits.php') ?>"><?= nav_icon('audits') ?><span><?= h(t('nav.audits')) ?></span></a><?php endif; ?>
                    <?php if ($showRecords): ?><a href="meetings.php" class="sidebar-link<?= $isCurrent('meetings.php') ?>"><?= nav_icon('meetings') ?><span><?= h(t('nav.meetings')) ?></span></a><?php endif; ?>
                    <?php if ($showEquipment): ?><a href="equipment.php" class="sidebar-link<?= $isCurrent('equipment.php') ?>"><?= nav_icon('equipment') ?><span><?= h(t('nav.equipment')) ?></span></a><?php endif; ?>
                    <?php if ($showRisks): ?><a href="risks.php" class="sidebar-link<?= $isCurrent('risks.php') ?>"><?= nav_icon('risks') ?><span><?= h(t('nav.risks')) ?></span></a><?php endif; ?>
                    <?php if ($showSuppliers): ?><a href="suppliers.php" class="sidebar-link<?= $isCurrent('suppliers.php') ?>"><?= nav_icon('suppliers') ?><span><?= h(t('nav.suppliers')) ?></span></a><?php endif; ?>
                    <?php if ($showQualityObjectives): ?><a href="quality_objectives.php" class="sidebar-link<?= $isCurrent('quality_objectives.php') ?>"><?= nav_icon('quality_objectives') ?><span><?= h(t('nav.quality_objectives')) ?></span></a><?php endif; ?>
                <?php endif; ?>
                <p class="sidebar-group-label"><?= h(t('nav.overview')) ?></p>
                <a href="contract_overview.php" class="sidebar-link<?= $isCurrent('contract_overview.php') ?>"><?= nav_icon('contract') ?><span><?= h(t('nav.contract_overview')) ?></span></a>
                <a href="reports.php" class="sidebar-link<?= $isCurrent('reports.php') ?>"><?= nav_icon('reports') ?><span><?= h(t('nav.reports')) ?></span></a>
            <?php endif; ?>
        </nav>
    </aside>
    <?php endif; ?>
    <div class="app-main">
    <?php if ($user): ?>
    <div class="content-topbar">
        <?php if (!is_gqar($user)): ?>
            <?php $showCustomers = has_permission($user, 'customers'); $showTemplates = has_permission($user, 'templates'); $isAdmin = $user['role'] === 'admin'; ?>
            <?php if ($showCustomers || $showTemplates || $isAdmin): ?>
                <details class="nav-dropdown">
                    <summary class="content-topbar-item"><?= nav_icon('system_settings') ?><span><?= h(t('nav.settings')) ?></span> <i class="ti ti-chevron-down"></i></summary>
                    <div class="nav-dropdown-menu">
                        <?php if ($showCustomers): ?><a href="customers.php"><?= nav_icon('customers') ?><span><?= h(t('nav.customers')) ?></span></a><?php endif; ?>
                        <?php if ($showTemplates): ?><a href="templates.php"><?= nav_icon('templates') ?><span><?= h(t('nav.templates')) ?></span></a><?php endif; ?>
                        <?php if ($isAdmin): ?>
                            <details class="nav-dropdown-nested">
                                <summary><?= nav_icon('organization') ?><span><?= h(t('nav.organization')) ?></span><i class="ti ti-chevron-right nav-dropdown-nested-chevron"></i></summary>
                                <div class="nav-dropdown-submenu">
                                    <a href="organisation.php"><?= nav_icon('organization') ?><span><?= h(t('organization.tab.chart')) ?></span></a>
                                    <a href="competence.php"><?= nav_icon('competence') ?><span><?= h(t('nav.competence')) ?></span></a>
                                    <a href="users.php"><?= nav_icon('users') ?><span><?= h(t('nav.users')) ?></span></a>
                                </div>
                            </details>
                            <a href="lists.php"><?= nav_icon('lists') ?><span><?= h(t('nav.lists')) ?></span></a>
                            <a href="permissions.php"><?= nav_icon('permissions') ?><span><?= h(t('nav.permissions')) ?></span></a>
                            <a href="system_settings.php"><?= nav_icon('system_settings') ?><span><?= h(t('nav.system_settings')) ?></span></a>
                        <?php endif; ?>
                    </div>
                </details>
            <?php endif; ?>
        <?php endif; ?>
        <a href="help.php" class="content-topbar-item"><?= nav_icon('help') ?><span><?= h(t('nav.help')) ?></span></a>
        <span class="content-topbar-divider"></span>
        <span class="user-tag"><?= h($user['name']) ?> (<?= h(role_label($user['role'])) ?>)</span>
        <span class="lang-switch">
            <?php foreach (AVAILABLE_LANGUAGES as $code => $label): ?>
                <a href="lang.php?lang=<?= h($code) ?>" class="<?= current_language() === $code ? 'lang-active' : '' ?>" aria-label="<?= h($label) ?>" title="<?= h($label) ?>" style="display:inline-flex; align-items:center; padding:2px;"><?= language_flag_svg($code) ?></a>
            <?php endforeach; ?>
        </span>
        <a href="logout.php" class="content-topbar-item content-topbar-logout"><?= nav_icon('logout') ?><span><?= h(t('nav.logout')) ?></span></a>
    </div>
    <?php endif; ?>
    <main class="container">
    <?php
}

function render_footer(): void {
    require_once __DIR__ . '/tasks.php';
    require_once __DIR__ . '/assistant.php';
    $footerUser = current_user();
    // GQAR er en ekstern, kontraktbegrænset rolle (se CLAUDE.md) — assistenten
    // overblikker interne forhold (sagsmængder, hvem har rapporteret hvad) der
    // ikke hører til den adskilte, snævrere GQAR-synlighed. Vises derfor ikke.
    if ($footerUser && !is_gqar($footerUser)) {
        render_assistant_widget($footerUser);
    }
    ?>
    </main>
    </div>
    </div>
    <div id="upload-overlay" class="upload-overlay" hidden
         data-text-converting="<?= h(t('upload.overlay.converting')) ?>"
         data-text-saving="<?= h(t('upload.overlay.saving')) ?>">
        <div class="upload-overlay-card">
            <span class="upload-overlay-spinner" aria-hidden="true"></span>
            <p data-upload-overlay-text><?= h(t('upload.overlay.saving')) ?></p>
        </div>
    </div>
    <script>
    document.addEventListener('click', function (e) {
        document.querySelectorAll('.nav-dropdown[open], .help-tip[open]').forEach(function (el) {
            if (!el.contains(e.target)) {
                el.removeAttribute('open');
            }
        });
    });

    // Viser en forklarende besked mens selve uploadet gemmes og (for Word-/Excel-filer)
    // sættes i kø til asynkron PDF-konvertering — i stedet for kun browserens egen,
    // uforklarede indlæsnings-ikon. Selve LibreOffice-konverteringen sker IKKE længere i
    // denne forespørgsel (omlagt 2026-12-02, se CLAUDE.md/memory) — den køres af et
    // separat cron-job (cron_process_conversions.php), så denne besked ses kun kortvarigt,
    // mens filen uploades og lægges i køen. Opt-in pr. formular via attributten
    // data-convert-notice, samme mønster som data-preserve ovenfor.
    document.querySelectorAll('form[data-convert-notice]').forEach(function (form) {
        form.addEventListener('submit', function () {
            var fileInput = form.querySelector('input[type="file"]');
            var overlay = document.getElementById('upload-overlay');
            if (!fileInput || !fileInput.value || !overlay) return;
            var ext = fileInput.value.split('.').pop().toLowerCase();
            var officeExts = ['doc', 'docx', 'xls', 'xlsx'];
            var textEl = overlay.querySelector('[data-upload-overlay-text]');
            if (textEl) {
                textEl.textContent = officeExts.indexOf(ext) !== -1
                    ? overlay.dataset.textConverting
                    : overlay.dataset.textSaving;
            }
            overlay.hidden = false;
        });
    });

    // Sikkerhedsnet mod at overlayet ovenfor "sidder fast" synligt: hvis browseren
    // (typisk Chrome) gengiver en side fra sin bfcache - fx ved at bruge Tilbage-knappen
    // lige efter et upload - genindlæses siden ikke fra bunden, og overlayet kan derfor
    // stå tilbage i den synlige tilstand, det havde, da brugeren navigerede væk. Skjul
    // det derfor eksplicit, hver gang en side vises (almindelig indlæsning ELLER en
    // bfcache-gendannelse, som 'pageshow' dækker begge dele af).
    window.addEventListener('pageshow', function () {
        var overlay = document.getElementById('upload-overlay');
        if (overlay) {
            overlay.hidden = true;
        }
    });

    // Bevar indtastede felter i opret-formularer, hvis siden vises igen pga. en valideringsfejl.
    // Opt-in pr. formular via attributten data-preserve="unikt-navn" — ingen effekt på andre formularer.
    document.querySelectorAll('form[data-preserve]').forEach(function (form) {
        var key = 'formdraft:' + form.dataset.preserve;
        var hadError = !!document.querySelector('.alert-danger');
        if (hadError) {
            try {
                var saved = JSON.parse(sessionStorage.getItem(key) || 'null');
                if (saved) {
                    Array.prototype.forEach.call(form.elements, function (el) {
                        if (!el.name || el.type === 'file' || el.type === 'submit' || el.type === 'hidden') return;
                        var val = saved[el.name];
                        if (val === undefined) return;
                        if (el.type === 'checkbox') {
                            if (el.name.slice(-2) === '[]') {
                                el.checked = Array.isArray(val) && val.indexOf(el.value) !== -1;
                            } else {
                                el.checked = !!val;
                            }
                        } else if (el.type === 'radio') {
                            el.checked = (el.value === val);
                        } else if (el.tagName === 'SELECT' && el.multiple) {
                            Array.prototype.forEach.call(el.options, function (opt) {
                                opt.selected = val.indexOf(opt.value) !== -1;
                            });
                        } else {
                            el.value = val;
                        }
                    });
                    form.querySelectorAll('select, input[type=checkbox]').forEach(function (el) {
                        el.dispatchEvent(new Event('change'));
                    });
                }
            } catch (e) {}
        } else {
            try { sessionStorage.removeItem(key); } catch (e) {}
        }

        form.addEventListener('submit', function () {
            var data = {};
            Array.prototype.forEach.call(form.elements, function (el) {
                if (!el.name || el.type === 'file' || el.type === 'submit' || el.type === 'hidden') return;
                if (el.type === 'checkbox') {
                    if (el.name.slice(-2) === '[]') {
                        if (!data[el.name]) data[el.name] = [];
                        if (el.checked) data[el.name].push(el.value);
                    } else {
                        data[el.name] = el.checked;
                    }
                } else if (el.type === 'radio') {
                    if (el.checked) data[el.name] = el.value;
                } else if (el.tagName === 'SELECT' && el.multiple) {
                    data[el.name] = Array.prototype.map.call(el.selectedOptions, function (o) { return o.value; });
                } else {
                    data[el.name] = el.value;
                }
            });
            try { sessionStorage.setItem(key, JSON.stringify(data)); } catch (e) {}
        });
    });
    </script>
    </body>
    </html>
    <?php
}
