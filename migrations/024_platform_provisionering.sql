-- Organisations-provisionering (besluttet 2026-12-06, se CLAUDE.md/memory): indtil nu
-- kunne en ny kundeorganisation kun oprettes via setup.php, som er en engangs-bootstrap
-- der låser sig selv i det øjeblik der findes ÉN bruger i HELE systemet (ikke pr.
-- organisation) — der var reelt ingen gentagelig vej til at oprette kunde nr. 2.
-- Dette tilføjer en ny, selvstændig platform-administrator-rolle (adskilt fra den
-- almindelige organisations-/brugermodel, se includes/platform.php) der kan oprette og
-- (de)aktivere kundeorganisationer fra en ny, skjult side (platform_admin.php), samt
-- selve det felt (organizations.active) der gør en deaktivering mulig.

ALTER TABLE organizations
    ADD COLUMN active TINYINT(1) NOT NULL DEFAULT 1;

CREATE TABLE platform_admins (
    id INT NOT NULL AUTO_INCREMENT,
    name VARCHAR(120) NOT NULL,
    email VARCHAR(190) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

INSERT INTO schema_migrations (filename) VALUES ('024_platform_provisionering.sql');
