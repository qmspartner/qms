-- "PDF-ved-godkendelse": fra nu af konverteres en uploadet Word-/Excel-fil automatisk
-- til PDF via en server-side LibreOffice (headless) - se includes/documents.php,
-- convert_office_file_to_pdf()/document_process_uploaded_file(). `stored_filename`
-- forbliver den fil, der rent faktisk godkendes/vises/downloades (fremover altid
-- pdf/jpg/jpeg/png for konverterede filer), mens de to nye kolonner her holder den
-- oprindelige Office-fil ("kildefilen"), gemt permanent så den kan bruges til at
-- redigere videre på dokumentet senere (besluttet fremfor at kassere den, 2026-12-01).
-- Begge kolonner er NULL for alle eksisterende rækker og for enhver fil, der i forvejen
-- var pdf/jpg/jpeg/png ved upload (der er så intet "kildedokument" adskilt fra selve
-- den godkendte fil).

ALTER TABLE document_versions
    ADD COLUMN source_stored_filename VARCHAR(255) DEFAULT NULL AFTER original_filename,
    ADD COLUMN source_original_filename VARCHAR(255) DEFAULT NULL AFTER source_stored_filename;

INSERT INTO schema_migrations (filename) VALUES ('022_pdf_ved_godkendelse_kildefil.sql');
