-- Editorial ingest and selection evidence. Does not create episodes.

CREATE TABLE ingest_rejections (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    run_id BIGINT UNSIGNED NOT NULL,
    source_id BIGINT UNSIGNED NULL,
    reason VARCHAR(40) NOT NULL,
    scope VARCHAR(40) NULL,
    url_hash CHAR(64) NULL,
    title_redacted VARCHAR(160) NULL,
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    KEY ingest_rejections_run (run_id, reason),
    CONSTRAINT ingest_rejections_run_fk FOREIGN KEY (run_id) REFERENCES runs (id),
    CONSTRAINT ingest_rejections_source_fk FOREIGN KEY (source_id) REFERENCES sources (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
