-- Asynkron PDF-konvertering (besluttet 2026-12-02, se CLAUDE.md/memory): selve
-- LibreOffice-omdannelsen flyttes væk fra den synkrone upload-forespørgsel og ind i et
-- separat cron-job (cron_process_conversions.php), der plukker ventende rækker herfra.
-- Begrundelse: konverteringen viste sig at kunne tage alt fra 2 til ca. 180 sekunder,
-- uforudsigeligt — langt forbi webhotellets egen PHP-tidsgrænse for en sideforespørgsel,
-- hvilket gav en helt blank side, uanset hvor meget vi finjusterede timeouts i selve
-- forespørgslen. Et cron-job har ikke denne tidsbegrænsning.
CREATE TABLE conversion_queue (
    id INT NOT NULL AUTO_INCREMENT,
    document_version_id INT NOT NULL,
    organization_id INT NOT NULL,
    status ENUM('Venter', 'I gang', 'Færdig', 'Fejlet') NOT NULL DEFAULT 'Venter',
    attempts INT NOT NULL DEFAULT 0,
    error_message VARCHAR(255) DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    started_at DATETIME DEFAULT NULL,
    finished_at DATETIME DEFAULT NULL,
    PRIMARY KEY (id),
    KEY idx_conversion_queue_status (status),
    KEY idx_conversion_queue_version (document_version_id),
    CONSTRAINT fk_conversion_queue_version FOREIGN KEY (document_version_id) REFERENCES document_versions (id) ON DELETE CASCADE,
    CONSTRAINT fk_conversion_queue_org FOREIGN KEY (organization_id) REFERENCES organizations (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

INSERT INTO schema_migrations (filename) VALUES ('023_konverteringskoe.sql');
