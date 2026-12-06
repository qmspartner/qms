# QMS Partner — Kvalitetsstyringssystem

PHP/MySQL kvalitetsstyringssystem (ISO 9001 + AQAP) for QMSPartner. Live på
qmspartner.dk/qms, ejer: Lennart Juhl. Dette repo er den egentlige sandhed om
systemet — denne fil beskriver de konventioner, der er etableret undervejs i
samarbejdet, så en ny session (eller en anden person) kan fortsætte uden at
skulle genopfinde dem.

## Miljø og levering — læs dette først

- **Ingen direkte adgang til den levende server eller database.** Alle
  kodeændringer leveres til Lennart som filer/zip (via SendUserFile i en
  Claude-session), aldrig ved at skrive direkte til produktionsserveren.
- **Reelt filrod på serveren:** `public_html/qms/` på cPanel-webhotellet —
  ikke kontoens rod. En tidligere levering blev udpakket forkert og førte til
  forvirring om hvorfor rettelser ikke slog igennem.
- **Zip-levering:** flad struktur uden en wrapper-mappe, der matcher
  destinationen (dvs. ikke en `qms/`-mappe udenom alt) — men filer under
  `includes/` og `includes/lang/` skal pakkes med den relative sti bevaret,
  så den matcher den virkelige mappestruktur, når Lennart udpakker oven på
  `public_html/qms/`.
- **SQL-migrationsscripts vises ALTID som ren tekst direkte i chat-svaret**,
  ikke kun i en leveret fil — Lennart kører dem manuelt i phpMyAdmin, og
  fil-links er ikke altid praktiske for ham. Dette gælder både
  skema-migrationer og engangs-data-reparationsscripts.
- **`config.php` committes ALDRIG** — den indeholder databasens rigtige
  adgangskode og er derfor i `.gitignore`. Skabelonen ligger i
  `config.example.php` (committet, med pladsholder-værdier). Den rigtige
  `config.php` findes kun direkte på serveren (og i en sessions lokale
  klon, hvis den er nødvendig til udvikling/test her) — den leveres aldrig
  til Lennart og ændres aldrig via en leveret zip-fil.
- **GitHub:** `github.com/qmspartner/qms` (privat). Push med
  `git push origin master:main` (lokal branch hedder `master`, remote
  default er `main`). Commit-beskeder afslutter med en attributionsfodnote
  — den aktuelle ordlyd og session-URL gives i hver sessions system-prompt;
  brug den, ikke en hardkodet værdi (den ændrer sig fra session til
  session).

## Validering før enhver levering

1. `php -l` på hver rørt fil — ingen undtagelser.
2. Sprog-parity mellem `includes/lang/da.php` og `includes/lang/en.php`:
   samme antal nøgler, ingen forskel i begge retninger. Kør:
   ```
   php -r '
   $da = include "includes/lang/da.php";
   $en = include "includes/lang/en.php";
   echo "da: " . count($da) . ", en: " . count($en) . "\n";
   print_r(array_diff(array_keys($da), array_keys($en)));
   print_r(array_diff(array_keys($en), array_keys($da)));
   '
   ```
3. `php tests/run_tests.php` — den (endnu begrænsede) test-suite for de rene,
   DB-fri rettigheds-/synlighedsfunktioner. Se "Tests og CI" nedenfor.
4. **`help.php` opdateres proaktivt**, hver gang en ny funktion eller en
   større ændring bygges — uden at skulle bedes om det. Både dansk og
   engelsk tekst (`help.*`-nøgler i begge sprogfiler).

Alle tre af punkt 1-3 køres også automatisk af GitHub Actions på hvert push
(`.github/workflows/ci.yml`) — se "Tests og CI" nedenfor. Det er stadig god
praksis at køre dem lokalt før en levering, så eventuelle fejl opdages før
der leveres en zip, ikke bagefter.

## Tests og CI

- **`tests/run_tests.php`**: en lille, afhængighedsfri test-runner (almindeligt
  PHP, ingen PHPUnit, ingen databaseforbindelse). Dækker i dag de rene
  rettigheds-/synlighedsfunktioner i `includes/functions.php`
  (`document_visibility_sql()`, `document_is_visible()`,
  `can_view_all_document_statuses()`, `can_approve_documents()`, `is_gqar()`,
  `user_has_contract()`, `contract_in_clause()`). Udvides med flere test-filer
  i `tests/`, efterhånden som flere rene (ikke-DB-afhængige) funktioner får
  dækning — funktioner der selv slår op i databasen (som `has_permission()`
  for ikke-admin-roller) kræver et test-skema og er bevidst ikke dækket endnu.
  Køres med `php tests/run_tests.php`.
- **`.github/workflows/ci.yml`**: kører automatisk på hvert push/PR til
  GitHub — `php -l` på alle filer, sprog-parity-tjekket, og test-suiten.
  Rører aldrig den levende server eller database; kører udelukkende på
  GitHubs egne maskiner mod koden i repoet. Dette er ikke en erstatning for
  at køre validering lokalt før en levering, men et sikkerhedsnet, der også
  fanger regressioner hvis koden redigeres et andet sted end i en
  Claude-session.

## Migrationer

- Alle skemaændringer udover `schema.sql` ligger nummereret i `migrations/`
  (`NNN_kort_beskrivelse.sql`), i den orden de skal køres i — se
  `migrations/README.md` for den fulde konvention. Der er ingen automatisk
  runner; Lennart kører hver fil manuelt i phpMyAdmin, som hidtil, og SQL
  vises altid også som ren tekst i chat-svaret (se ovenfor).
- En `schema_migrations`-tabel (oprettet af `migrations/010_...sql`) holder
  styr på hvilke migrationsfiler der faktisk er kørt på den konkrete
  database. Hver ny migrationsfil skal slutte med en
  `INSERT INTO schema_migrations (filename) VALUES ('NNN_...sql');`-linje.

## Arkitektur

- **Multi-tenant:** stort set hver tabel/forespørgsel er scopet af
  `organization_id`. Glem ikke dette filter i nye queries. En fuld gennemgang
  (2026-12-06, "som en arkitekt") af alle id-baserede opslag, alle
  download-/slet-endpoints og de nyeste moduler fandt ingen steder, hvor én
  organisations data kan tilgås af en anden — det gennemgående mønster er at
  et id valideres mod `organization_id` ÉN gang tidligt i scriptet, hvorefter
  det genbruges resten af requesten uden at gentage filteret (ikke en genvej,
  et bevidst, konsekvent fulgt mønster).
- **Filopbevaring pr. organisation** (besluttet 2026-12-06): uploadede filer
  lå tidligere ALLE fladt i samme `uploads/`-mappe, adskilt udelukkende af
  applikationens egne `organization_id`-tjek og et ugætteligt, tilfældigt
  filnavn — intet i selve filsystemet forhindrede sammenblanding. Nu bages
  organisations-id'et ind i selve den gemte sti via
  `generate_stored_filename($organizationId, $extension)`
  (`includes/functions.php`): et nyt filnavn bliver fx `"5/ab12....pdf"` i
  stedet for bare `"ab12....pdf"`, og funktionen opretter organisationens
  undermappe (`uploads/5/`) hvis den ikke findes. Dette er den ENESTE
  ændring — alle eksisterende læse-/slette-steder (mønstret
  `UPLOAD_DIR . $x['stored_filename']`, over 40 steder i kodebasen) er
  UÆNDREDE og fortsætter med at virke præcis som før, både for nye filer og
  for filer der stadig ligger i den gamle, flade struktur fra før denne dato
  (deres `stored_filename` har intet `/` i sig). Der er bevidst IKKE kørt
  nogen engangsmigrering af gamle filer ind i undermapper — det er ikke
  nødvendigt for selve sikkerhedsgevinsten (den gælder fra nu og fremefter)
  og kan tages som et separat, lavrisiko oprydningspunkt senere, hvis det
  bliver relevant. `find_orphaned_uploads.php` er opdateret til at gennemgå
  begge strukturer (ren-tal-undermapper som organisations-mapper, alt andet
  som uidentificeret og urørt).
- **Platform-administration** (`includes/platform.php`, besluttet
  2026-12-06): et helt separat lag OVEN PÅ organisations-/brugermodellen,
  til at oprette og (de)aktivere kundeorganisationer — IKKE en del af den
  almindelige rolle-/rettighedsmodel (en platform-administrator er ikke en
  bruger i nogen organisation og har ingen adgang til kundedata, kun til
  organisationernes metadata: navn, oprettelsesdato, antal brugere,
  aktiv/deaktiveret-status). Egen tabel (`platform_admins`), egen
  session-nøgle (`$_SESSION['platform_admin']`, adskilt fra det almindelige
  `$_SESSION['user']`), eget login (`platform_login.php`), bootstrappet én
  gang via `platform_setup.php` (samme selvlåsende mønster som `setup.php`).
  `organizations.active` (migration `024_platform_provisionering.sql`)
  håndhæves to steder: `attempt_login()` afviser login for en deaktiveret
  organisation (uden at afsløre hvorfor), og `require_login()` logger en
  allerede indlogget bruger øjeblikkeligt ud via `organization_is_active()`,
  hvis organisationen deaktiveres midt i en session.
- **Rettighedsmodel** (`includes/auth.php`, `includes/functions.php`):
  - Roller: `admin` (fuld adgang), `editor` (redaktør), `approver`
    (godkender), `user` (almindelig bruger), `ledelse` (Ledelse — kun
    kvalitetsmål, se nedenfor), `gqar` (ekstern, kontraktbegrænset — styres
    helt separat, se nedenfor).
  - `require_login()`, `require_role([...])`, `require_permission($module,
    $action)`, `require_permission_allow_gqar($module, $action)`.
  - `has_permission($user, $module, $action)` slår op i
    `role_permissions`-tabellen (admin er altid sand).
  - `can_edit_documents($user)`, `can_approve_documents($user)`,
    `can_view_all_document_statuses($user)` (sand for admin/editor/approver,
    falsk for `user` — se dokumentsynlighed nedenfor).
- **GQAR** (ekstern kontraktpart, NATO/AQAP-begrebet for en Government
  Quality Assurance Representative): `is_gqar($user)`,
  `user_has_contract($user, $baselineRef)`, `contract_in_clause(...)`. GQAR
  må kun se konfigurationsstyrede (`is_configuration_item = 1`), godkendte
  dokumenter inden for egen kontrakt (`baseline_reference`). Styres helt
  separat fra den almindelige rolle/rettighedsmodel — ikke en del af
  `permission_roles()`.

## Dokumentstatus og -synlighed

- `documents.status` enum: `Kladde`, `Til godkendelse`, `Godkendt`, `Udgået`.
- `document_versions.status` enum: `Kladde`, `Til godkendelse`, `Godkendt`,
  `Afvist`, `Arkiveret`.
- `documents.current_version_id` er den autoritative "aktuelt godkendte
  version"-reference. **UI skal altid følge denne**, ikke bare den senest
  uploadede række (`document_versions` sorteret efter `uploaded_at`) — en
  afventende eller afvist ny version må ikke få et dokument til fejlagtigt
  at se ud som om det har mistet sin godkendte version.
- **Synlighed pr. rolle:** almindelige brugere (`user`) ser kun dokumenter
  med `status = 'Godkendt'` — kladder, dokumenter til godkendelse og
  udgåede dokumenter er skjult for dem, overalt: dokumentlisten
  (`index.php`), dokumentsiden (`document.php`), selve fildownloadet
  (`download.php` — dette er det kritiske punkt, en direkte `version_id`-URL
  skal IKKE kunne omgå reglen), og dropdowns der linker et dokument til en
  revision/sag (`new_audit.php`, `new_case.php`, inkl. serverside-validering
  ved submit). Brug `can_view_all_document_statuses($user)` til dette, ikke
  en ny, separat kontrolstruktur. GQAR er allerede separat begrænset og
  tælles ikke med her.
- **Versionsnummerering er deferred/udregnet, ikke manuel:** et nyt
  dokument eller en ny version af et eksisterende dokument gemmer et
  pladsholder-nummer `'0.0'`, indtil den rent faktisk bliver godkendt.
  Det rigtige nummer udregnes først i `approve.php`, på godkendelsestidspunktet:
  første godkendelse nogensinde → altid `'1.0'`; senere godkendelser bruger
  et major/minor-valg truffet ved upload (`document_versions.revision_type`
  enum `major`/`minor`), som udregnes mod det forrige godkendte nummer.
  **Undtagelser med manuel indtastning:** importerede dokumenter
  (`is_imported`, deres historiske nummer kan ikke udregnes), og en "ny
  version" af et dokument hvis forrige godkendte nummer ikke følger
  `tal.tal`-formatet (uregelmæssigt legacy-nummer).
- **Dokument-skaller:** et nyt dokument kan oprettes uden fil endnu (kun
  metadata) via "Jeg har ikke filen klar endnu" i `upload_version.php`. Det
  giver en `document_versions`-række med `status = 'Kladde'` og
  `stored_filename`/`original_filename` = `NULL` (begge kolonner er
  nullable, ingen skemaændring behøvet). Godkenderen vælges IKKE ved
  oprettelsen — kun når filen rent faktisk vedhæftes, via
  `send_for_approval.php`. En skal vises med et "Ingen fil endnu"-badge og
  er allerede automatisk skjult for almindelige brugere via
  status-synlighedsreglen (status er `Kladde`).
- **"Opdater kladde af …" / Option B-mønster** (`send_for_approval.php`):
  at sende en kladde til godkendelse og at (valgfrit) udskifte dens fil er
  samme trin, samme side — ikke to separate flows. En fil-udskiftning
  opdaterer den EKSISTERENDE kladde-version-række på stedet (samme id),
  den opretter ikke en ny række, for at undgå at ophobe flere
  "Kladde"-rækker pr. dokument ved gentagne redigeringer.

## Data-/servicelag — modul for modul

Systemets ældre kode har al forretningslogik, databaseadgang og præsentation
smeltet sammen i hver enkelt scriptfil (se arkitekturproblem #1 fra
softwarearkitektur-gennemgangen i Claudes hukommelse). Det rettes IKKE i ét
stort ryk, men modul for modul — et modul flyttes kun til sit eget lag, når
der er en konkret anledning (typisk at flere filer allerede genskriver samme
forespørgsel).

- **`includes/documents.php`** er det første modul: et dokument-repository
  der kapsler de forespørgsler mod `documents`, der ellers var genskrevet i
  `index.php`, `document.php`, `new_audit.php` og `new_case.php`:
  `document_find()`, `document_list()`, `document_stats()`,
  `document_list_for_linking()`, `document_validate_link()`. Scriptfilerne
  kalder disse i stedet for selv at bygge SQL. `home.php`s
  dashboard-statistik er bevidst IKKE flyttet herind — den beregner et
  andet sæt tal pr. rolle og passer ikke ind i de samme funktioner.
  Modulet har desuden to version-centrerede (ikke dokument-centrerede)
  funktioner, tilføjet senere: `document_version_find()` erstatter to
  ordret identiske opslag i `download.php` og `download_template.php`
  (`document_versions JOIN documents`, scopet via dokumentet) — den tager
  et valgfrit `templateOnly`-filter til skabelon-varianten, men bærer selv
  ingen autorisationslogik, fordi `document_is_visible()`-tjekket og
  "forældet version"-advarslen kun gælder for `download.php` og ikke for
  skabeloner. `stream_file_download()` erstatter den ordret kopierede
  HTTP-header/`readfile()`-blok, der fandtes i begge de samme to filer.
  **CSV-eksport** (`export_documents_csv.php`, se "Vaner og stil" om det
  stående mønster og `render_csv_export_dropdown()` i `includes/functions.php`
  for selve dropdown-markup'en, der er fælles for alle moduler): genbruger
  `document_list()` med enten index.php's egne filterparametre
  (`scope=filtered`) eller uden søgning/kategori-/status-filtre, men med
  brugerens aktuelle skabelon-valg bevaret (`scope=all`, default) —
  `document_list()` håndhæver altid `document_visibility_sql($user)`, så
  eksporten aldrig kan vise mere end selve listen. Dette var det første
  modul der fik mønstret (lang-nøglerne hed oprindeligt `documents.export.*`,
  men blev generaliseret til `export.csv.*` da mønstret blev rullet ud til
  `cases.php`, `audits.php`, `suppliers.php`, `equipment.php`,
  `quality_objectives.php` og `customers.php` — se deres respektive
  `export_<modul>_csv.php`).
- **`includes/cases.php`** er det andet modul: et sags-repository for
  `cases`, der kapsler de forespørgsler der var genskrevet i `cases.php` og
  `case.php`: `case_find()`, `case_list()`, `case_stats()`, samt den
  centrale GQAR-synlighedsregel `case_visibility_sql()`/`case_is_visible()`
  (sager har ingen "almindelig bruger ser mindre"-regel — kun GQAR er
  begrænset, til sager med `requires_customer_notification = 1` inden for
  egen kontrakt). `home.php`s og `contract_overview.php`s statistik bruger
  samme grundregel i en anden forespørgselsform og er bevidst IKKE flyttet
  herind, af samme grund som `document_stats()`/`home.php` ovenfor.
- **`includes/audits.php`** er det tredje modul: et audit-repository for
  `audits`, der kapsler de forespørgsler der var genskrevet i `audits.php`
  og `audit.php`: `audit_find()`, `audit_list()`, `audit_stats()`
  (kører to forespørgsler — audits-tabellen for "planlagt i år", cases-
  tabellen for "åbne fund" — samlet i ét svar, fordi begge hører til samme
  stat-grid), samt `audit_visibility_sql()`/`audit_is_visible()` (samme
  mønster som sager: kun GQAR er begrænset, her til EKSTERNE audits inden
  for egen kontrakt). Samme afgrænsning som ovenfor for `home.php`s/
  `contract_overview.php`s statistik.
- **`includes/suppliers.php`** er det fjerde modul: et leverandør-
  repository for `suppliers` (`supplier_find()`, `supplier_list()`,
  `supplier_stats()`). I modsætning til de tre andre moduler er der
  INGEN GQAR-synlighedsregel her — `suppliers.php`/`supplier_detail.php`
  bruger `require_permission()`, ikke `require_permission_allow_gqar()`,
  så GQAR har slet ikke adgang til leverandørmodulet. De mindre, enkeltstående
  leverandør-forespørgsler (dropdown-liste og eksistens-tjek i `new_case.php`,
  `delete_supplier.php`, `includes/functions.php`) er bevidst IKKE flyttet
  herind — de forekommer hver kun ét sted, så der er ingen duplikering at
  rydde op på.
- **`includes/employees.php`** er det femte modul: et medarbejder-
  repository (`employee_find()`). Bemærk navnet — ved at kigge på
  "kompetencer" viste det sig at den egentlige duplikering ikke lå i selve
  kvalifikations-forespørgslerne (kompetencematricen, "Mine
  opgaver"-panelet og dashboard-statistikken henter hver sit specifikke
  udsnit af `employee_qualifications`, ikke den samme forespørgsel igen og
  igen, og er bevidst IKKE flyttet til noget modul), men i ét identisk
  `SELECT * FROM employees WHERE id = ? AND organization_id = ?`-opslag,
  skrevet tre gange (`employee_log.php`, `employee_qualification.php`,
  `edit_employee.php`). Samtidig blev en reel navngivningsfejl fundet og
  rettet: `can_manage_employee_offboarding($user, $employee)` i
  `includes/functions.php` ("admin eller denne medarbejders nærmeste
  leder") er omdøbt til `can_manage_employee()`, fordi den IKKE kun bruges
  til fratrædelse (`offboard_employee.php`, `employee_log.php`) — den
  samme regel var samtidig genskrevet to gange til under andre navne i
  `employee_qualification.php` og `download_qualification_evidence.php`.
  Den er bevidst IKKE flyttet til `includes/employees.php`, fordi den
  bruges tværs over moduler (kompetencer og fratrædelse) og derfor hører
  til det generelle rettighedslag i `functions.php`, samme sted som
  `is_gqar()` m.fl.
- **`includes/customers.php`** er det sjette modul: et kunde-repository
  (`customer_find()`, `customer_list()`, `customer_stats()`). Som
  leverandører har kunder ingen GQAR-synlighedsregel. Duplikeringen her
  var mindre end i de andre moduler (kun `edit_customer.php` genskrev
  `customer_find()`s forespørgsel ordret), men modulet følger samme
  mønster som de øvrige for konsistens. Dropdown-/eksistens-tjekket i
  `new_case.php`/`delete_customer.php` og den fulde CSV-eksport i
  `export_customers_csv.php` er bevidst IKKE flyttet herind.
- **`includes/equipment.php`** er det syvende modul: et udstyr-repository
  (`equipment_find()`, `equipment_list()`, `equipment_stats()`). Som
  leverandører/kunder er der ingen GQAR-synlighedsregel. `equipment_find()`
  erstatter to næsten-identiske opslag — `equipment_detail.php`s join mod
  `users` for ansvarligt navn, og `new_calibration.php`s simplere,
  ikke-joinede opslag — begge forenet i den ene, joinede udgave, da den
  ekstra `responsible_name`-kolonne ikke gør skade der hvor den ikke bruges.
  `equipment_stats()` samler to forespørgsler (total/snart-kalibrering og
  antal med seneste kalibrering ikke godkendt) i ét svar, samme mønster som
  `audit_stats()`. Eksistens-tjekket i `delete_equipment.php`, det
  enkeltstående dropdown-opslag i `includes/functions.php`, og
  `home.php`s/`contract_overview.php`s aggregerede udstyrsstatistik (anden
  forespørgselsform, andet formål) er bevidst IKKE flyttet herind.
- **`includes/quality_objectives.php`** er det ottende modul: et
  kvalitetsmål-repository (ISO 9001 §6.2 kvalitetsmål), med
  `quality_objective_find()`, `quality_objective_list()`,
  `quality_objective_stats()`, `quality_objective_measurement_list()`,
  `quality_objective_measurement_add()`, `quality_objective_all_period_ends()`.
  Modulet har desuden et sæt RENE, DB-fri periode-/påmindelsesfunktioner
  (`quality_objective_period_step()`, `quality_objective_period_ends_until()`,
  `quality_objective_next_due_period()`), i dag kun brugt af
  `includes/tasks.php` (live, ved hvert sidevisning) til opgaven på "Mine
  opgaver" — der er BEVIDST ingen e-mail-påmindelse/cron-job for
  kvalitetsmål (fravalgt af Lennart; var oprindeligt bygget som
  `send_quality_objective_reminders.php` + `notify_quality_objective_reminder()`,
  fjernet igen sammen med kolonnen `last_reminder_sent_period_end`, se
  `migrations/012_fjern_kvalitetsmaal_reminder_kolonne.sql`). Ny rolle,
  `ledelse` (Ledelse): kun den (og Administrator) har som udgangspunkt
  adgang til modulet `quality_objectives` i rettighedsgitteret — se
  `seed_default_permissions()`s særtilfælde for netop dette modul. Målets
  egen EJER har desuden adgang til sit eget mål uden at have modul-adgang
  (samme `can_manage_X`-mønster som `can_manage_employee()`), til at
  indberette målinger og sætte sin egen påmindelsesfrist
  (`can_manage_quality_objective()` i `includes/functions.php`).
- **`includes/action_items.php`** er det niende modul: et underaktions-repository
  ("handlingsplaner med underaktioner", Fase 1 af flere planlagte), med
  `action_item_list_for_case()` (valgfrit `$category`-filter),
  `action_item_has_open_for_case()`, `action_item_category_counts_for_case()`,
  `action_item_add()`, `action_item_close()`, `action_item_reopen()`,
  `action_item_mark_na()`, `action_item_delete()`,
  `action_item_evidence_find_for_item()`, `action_item_evidence_add()`,
  `action_item_evidence_delete_for_item()`, `action_items_for_owner_tasks()`.
  En underaktion (`action_items`) er et sporbart lag (ejer, deadline, status,
  bevis) der i Sager-modulet nu ERSTATTER selve redigeringsfeltet for
  Korrigerende/Forebyggende handling — `cases.corrective_action`/
  `preventive_action` bevares uændret i databasen (udelukkende eksempeldata
  ramt indtil videre), men vises/redigeres ikke længere nogen steder. Hver
  underaktion hører til én af to kategorier (`action_items.category`:
  Korrigerende/Forebyggende), og kan have ét vedhæftet bevis
  (`action_item_evidence`, én række ad gangen — et nyt upload sletter den
  forrige fil og -række, se `case.php`s `upload_evidence`-handling).
  `action_items.case_id` er i dag altid sat; en senere fase (Risici,
  Ledelsens evaluering) tilføjer flere nullable forælder-kolonner efter
  samme mønster (se `migrations/013_underaktioner.sql`s kommentar om
  `chk_actionitems_has_parent`) — BEVIDST ikke én generisk
  `parent_type`/`parent_id`-kolonne, for at bevare rigtige FK-constraints,
  i tråd med resten af skemaet.
  For de sagstyper der kræver lukningsdokumentation
  (`$requiresClosureDocumentation` i `case.php`: Afvigelse, Audit fund,
  Kundeklage, Leverandør reklamation) kan en sag IKKE sættes til "Lukket",
  mens den enten har åbne underaktioner, eller mangler mindst én underaktion
  i hver af de to kategorier (`$blocksClosure` i `case.php`) — "Lukket" vises
  som deaktiveret mulighed i status-dropdown'en når det er tilfældet. For de
  øvrige sagstyper (Forslag, Observation, Mistænkt forfalsket del) er
  underaktioner et valgfrit værktøj uden lukke-krav, markeret med en
  "valgfrit"-badge i UI'et.
  At AFSLUTTE en underaktion kræver, på de blokerende sagstyper, enten et
  vedhæftet bevis ELLER at den i stedet markeres 'N/A' (ikke relevant) med en
  påkrævet, logget begrundelse (`na_reason`/`na_logged_by`/`na_logged_at`) —
  samme mønster som fratrædelsens påkrævede, loggede begrundelse. På de
  øvrige sagstyper kan den afsluttes frit, uden bevis. En åben underaktion
  med ejer+frist surfaces i "Mine opgaver" (`includes/tasks.php`), ligesom
  kvalitetsmål og fratrædelse, uanset kategori.
  Tilføjelse/sletning af underaktioner kræver `can_manage_cases()`; at
  afslutte/genåbne/uploade bevis for en underaktion kræver det SAMME, ELLER
  at man selv er underaktionens ejer (så ejeren kan lukke sin egen opgave fra
  "Mine opgaver" uden fuld sagsadgang); at markere 'N/A' kræver
  `can_manage_cases()` (ikke ejeren alene, da det er en undtagelse fra selve
  kravet, ikke blot en afslutning af ens egen opgave).
- **`includes/assistant.php`** er det tiende modul: QMS-assistenten, et
  flydende "assistent"-ikon (`render_assistant_widget()`) vist globalt i
  bunden af hver side via `render_footer()`. Den genbruger `get_my_tasks()`
  fra `includes/tasks.php` i stedet for at opfinde en ny datakilde:
  `assistant_today_items()` er en ren filtreringsfunktion der kun beholder
  de opgaver med `urgency` 'danger'/'warning' (overskredet/snart
  forfaldende) til fanen "I dag" — resten (godkendelser, kommende
  revisioner m.v.) venter til fanen "Denne uge", som viser hele
  opgavelisten. "Denne uge" har desuden en "Iagttagelser"-sektion fra
  `assistant_observations(PDO $db, int $organizationId)`: mønster-agtige
  observationer beregnet direkte mod `cases`-tabellen (bevidst IKKE i
  `includes/cases.php` — det er assistent-specifik "er der noget
  usædvanligt"-logik, ikke en genbrugt sagsforespørgsel). Algoritmen
  sammenligner et glidende 7-dages vindue (i dag og 6 dage tilbage) med et
  8-ugers gennemsnit umiddelbart forud for det (et rullende vindue, ikke en
  kalenderuge, så sammenligningen er retfærdig uanset ugedag), og finder
  to typer iagttagelser: (A) en sagstype med usædvanligt mange sager i
  vinduet (mindst 2, og mindst dobbelt så mange som baseline-ugegennemsnittet
  — med særlig tekst hvis typen slet ikke er set i baseline-perioden), og
  (B) én rapportør med 3+ sager i vinduet (kun tjekket hvis færre end 2
  iagttagelser allerede er fundet). Begrænset til maks. 2 iagttagelser i alt.
  Assistenten vises kun med ring/notifikations-mærke når
  `$hasSomething = !empty($todayItems) || !empty($observations)` er sand —
  ikonet er altid der som manuel indgang, men panelet åbner kun automatisk
  ved sidevisning hvis der er noget at bemærke OG brugeren ikke allerede har
  klikket "Vis ikke igen i dag" (ren klient-side `localStorage`, nøglet pr.
  bruger-id og dags dato — bevidst ingen ny DB-tabel/kolonne til dette, da
  det kun er en visningsbekvemmelighed, ikke persistent tilstand). Vises
  IKKE for GQAR (`is_gqar($user)`, tjekket i `render_footer()` før kaldet) —
  assistenten overblikker organisationsbredde/interne forhold (sagsmængder
  pr. type, hvem har rapporteret hvad), som falder uden for GQARs bevidst
  snævre, kontrakt-scopede synlighed. **Bemærk et afvigende mønster:**
  modulet requirer KUN `functions.php` ved indlæsning, ikke `tasks.php` —
  selvom `render_assistant_widget()` kalder `get_my_tasks()`. Det er fordi
  `tasks.php` kræver `db.php`/`config.php`, og `config.php` er gitignored og
  findes ikke i et rent GitHub Actions-checkout; at kræve den ved modul-
  indlæsning ville gøre `tests/run_tests.php` (som kun loader de rene,
  DB-fri moduler) CI-brudt. I stedet requirer `render_footer()` i
  `functions.php` selv `tasks.php`, lige før den (for ikke-GQAR-brugere)
  kalder `render_assistant_widget()` — kun ved faktisk sidevisning, med
  databaseadgang allerede til rådighed, aldrig ved test-indlæsning.
- **`includes/organization.php`** er det ellevte modul: organisationsdiagrammet
  (Indstillinger → Organisation), bygget automatisk fra `users.manager_user_id` —
  intet at sætte op, kun en side der altid er opdateret. Viser KUN systembrugere,
  bevidst: `employees.manager_user_id` peger på `users.id`, ikke på en anden
  `employees`-række, så en medarbejder uden login kan i dag ikke selv stå som leder
  for andre medarbejdere i diagrammet (kendt, dokumenteret begrænsning, se
  `organization.php`s note-tekst og `help.php`). `organization_build_tree(array
  $users, array $employeeCounts): array` er en ren, DB-fri funktion der bygger et
  (muligt) skov af træer af en flad brugerliste — en bruger hvis leder ikke findes i
  listen (inaktiv/slettet) bliver bevidst sin egen rod i stedet for at fejle.
  `organization_chart_subtree_width()`/`organization_chart_place_node()`/
  `organization_chart_layout()` er en klassisk to-pas træ-layout-algoritme (bredde
  bottom-up, position top-down, en leder centreres over sine børns midtpunkter) —
  også ren og DB-fri, så hele layoutet testes uden database. Kun
  `organization_users()` og `organization_employee_counts()` (begge enkle,
  en-forespørgsel) rører PDO. `organization.php`-siden selv bygger forbindelses-
  linjerne (SVG) ud fra layoutets x/y-koordinater, samme "en-til-mange"-tegne-mønster
  som blev brugt i det godkendte mock-up. Admin-only (`require_role(['admin'])`,
  samme som `users.php`/`competence.php`). Samtidig tilføjet: `users.title`
  (migration `015_organisation_titel.sql`) — en jobtitel på systembrugere, der ikke
  fandtes før (rollen admin/redaktør/godkender/bruger/GQAR/ledelse er en rettighed,
  ikke en jobtitel), redigeres på `users.php`/`edit_user.php` som ethvert andet felt.
  Navigationen samler samtidig "Organisation" (ny undermenu: Organisationsdiagram,
  Medarbejdere, Brugere) under Indstillinger — det tidligere flade "Kompetence"-punkt
  udgik, fordi kompetencer allerede hører til Mennesker-området (`competence.php`),
  så "Medarbejdere" nu er den fælles indgang til begge.
- **Risikomodulet dækker nu også muligheder** (ISO 9001 §6.1 kræver begge) — ikke et
  nyt modul, men en udvidelse af det eksisterende: `risks.type` enum
  (`Risiko`/`Mulighed`, DEFAULT `Risiko`, migration `016_muligheder.sql`) på samme
  `risks`-tabel. `risks.php` har en fane til hver type (`?type=mulighed` for
  muligheder); kun Risici-fanen viser sandsynlighed/konsekvens-matrixen — muligheder
  har bevidst kun en enkel Høj/Mellem/Lav-prioritet (`opportunity_band()` i
  `functions.php`, samme grænseværdier som `risk_band()`, men med Kritisk/Høj slået
  sammen til ét niveau og OMVENDT farvelogik: høj prioritet er attraktiv, altså grøn,
  ikke alarmerende rød). `consequence`-kolonnen genbruges som "gevinst" for en
  mulighed — intet nyt felt, kun anden label i UI'et afhængig af `type`. Egen liste
  `opportunity_category` (samme `list_items`-mekanisme som `risk_category`,
  administrerbar under Indstillinger → Lister). Oprettelse sker via en separat
  formular, `new_opportunity.php` (parallel til `new_risk.php`), men rediger-/
  detaljesiden er fælles (`risk.php`, fuldt type-bevidst: viser ikke
  restrisiko-felterne for en mulighed). Tælles **sammen** i ledelsens evaluering
  (`new_management_review.php`s risiko-optælling har bevidst intet `type`-filter -
  tæller alt i `risks`-tabellen), men holdes **adskilt** alle andre steder
  (`home.php`, `contract_overview.php` fik eksplicit `AND type = 'Risiko'` tilføjet,
  så de ikke stille begynder at tælle muligheder med som risici).
- Nye moduler følger samme mønster: en fil `includes/<modul>.php`, der
  requirer `includes/functions.php` selv (så den er selvstændig), og
  almindelige funktioner — ikke klasser, for at matche resten af kodebasens
  stil.
- Når et moduls logik flyttes, udvides `tests/run_tests.php` (eller en ny
  fil i `tests/`) med dækning af det, der flyttes — se `tests/fake_pdo.php`
  for hvordan repository-funktioner, der tager en `PDO`, testes uden en
  rigtig database (en simpel stub, der husker den byggede SQL og de bundne
  parametre, i stedet for at udføre dem). For en funktion der selv laver
  flere forespørgsler i rækkefølge (fx `audit_stats()`), sæt `$db->rowsQueue`
  til et array af rækkesæt (ét pr. forespørgsel) i stedet for
  `$db->rowsToReturn`, og nulstil `$db->statements = []` umiddelbart før
  kaldet, så man kun inspicerer de forespørgsler funktionen selv laver.

## Standard-hjælpefunktioner (`includes/functions.php` m.fl.)

`t($key, $vars=[])` / `h()` (htmlspecialchars) / `csrf_field()` /
`render_header()` / `render_footer()` / `status_badge_class()` /
`status_label()` / `category_label()` / `log_action($docId, $versionId,
$action, $details)` / `notify_assigned_approver(...)` og andre
`notify_*`-funktioner i `includes/notifications.php` / `list_active_values()`
/ `document_category_prefix()` / `get_latest_template_document($category)`.
Skabeloner (`is_template`) får altid dokument-ID-præfikset `TMP`, uanset
kategoriens eget præfiks.

## Vaner og stil

- Dansk er systemets primære sprog; engelsk følger med i parallelle
  sprogfiler (`includes/lang/da.php` / `en.php`), altid i parity.
- Kodekommentarer, der forklarer *hvorfor* en ikke-triviel beslutning er
  taget (fx version-nummerering, synlighedsregler), er værdsat og bør
  bevares/udbygges, ikke fjernes, når koden ændres.
- Mock-ups af UI-forslag til diskussion leveres som interaktive
  Design-canvas-artifacts (claude.ai), ikke som statiske billeder — flere
  forslag side om side på samme canvas, når de hænger sammen tematisk.
- Lennart beslutter arkitektur gennem diskussion (ofte nummererede
  spørgsmål/svar) før noget bygges — vent på et eksplicit "værsgo, byg det"
  (eller lignende) ved større, irreversible designvalg; mindre,
  entydige ting kan bygges direkte.
- **CSV-eksport er standard på enhver ny liste-/oversigtsside** (en side hvor
  hovedindholdet er en `.doc-table` over organisationens egne data — altså
  ikke en indlejret tabel på en detalje-/redigeringsside, en indstillings-
  /tilladelses-matrix, eller en importforhåndsvisning): samme mønster som
  dokumentoversigten (se "CSV-eksport"-afsnittet under
  `includes/documents.php` nedenfor, og rullet ud til `cases.php`,
  `audits.php`, `suppliers.php`, `equipment.php`, `quality_objectives.php`
  og `customers.php`) — en diskret dropdown-knap lige over tabellen med
  valg mellem "Hele listen" og "Filtreret liste", der kalder et
  `export_<modul>_csv.php`-endpoint som genbruger modulets egen
  `_list()`-funktion (så synligheds-/rettighedsregler automatisk stemmer
  overens med selve listen). **Genbrug `render_csv_export_dropdown()`**
  (i `includes/functions.php`, bruger lang-nøglerne `export.csv.*` og
  CSS-klasserne `.nav-dropdown`/`.nav-dropdown-menu-end`/
  `.export-csv-trigger`) i stedet for at håndskrive disclosure-markup'en
  igen — den tager `$allHref`/`$allCount` og valgfrit `$filteredHref`/
  `$filteredCount`. Har modulets `_list()`-funktion slet ingen filtre (kun
  sortering, som `customer_list()`), udelad `$filteredHref` (lad den være
  `null`): "hele" og "filtreret" ville være identiske, så funktionen viser
  da ét enkelt eksport-link uden dropdown i stedet. Placér knappen/linket i
  en højrestillet række lige over `<table class="doc-table">` — enten i
  samme række som en eksisterende sekundær kontrol (som "Vis også
  skabeloner" på dokumentoversigten) eller, hvis siden ikke har en, i en ny
  `<div style="display:flex; justify-content:flex-end; ...">`-række for sig
  selv (som `cases.php`/`audits.php`/`equipment.php`/
  `quality_objectives.php`). Indfør dette proaktivt, uden at skulle bedes
  om det, når en ny liste-/oversigtsside bygges.

## Kendte, bevidst udskudte punkter

En stående backlog/gap-liste for systemet føres i Claudes hukommelsesfil om
projektet (ikke i dette repo, for at undgå to kilder til samme sandhed) —
Lennart beder periodisk om at se den. Et par konkrete, endnu ikke rettede
ting fundet undervejs:

- `new_quality_plan.php` har stadig et manuelt, påkrævet
  versionsnummer-felt — ikke tilpasset den deferred/udregnede
  nummererings-logik, som resten af systemet nu bruger.
- `audit.php` / `case.php` viser et allerede linket dokuments titel
  (via et simpelt `LEFT JOIN`) uanset dokumentets status — ikke rettet
  med samme synlighedsregel som resten (kun titel/nummer eksponeres,
  ikke indhold).
