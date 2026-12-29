-- Owner-confirmed finishing of a live episode: mastering, cover art, packaging and validation.

CREATE TABLE live_finishes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    run_id BIGINT UNSIGNED NOT NULL,
    round INT UNSIGNED NOT NULL DEFAULT 1,
    state VARCHAR(20) NOT NULL,
    step VARCHAR(20) NOT NULL,
    confirmed_by BIGINT UNSIGNED NOT NULL,
    confirmed_at DATETIME(6) NOT NULL,
    estimate_micros BIGINT NOT NULL,
    ceiling_micros BIGINT NOT NULL,
    spent_before_micros BIGINT NOT NULL DEFAULT 0,
    plan_json JSON NOT NULL,
    work_json JSON NOT NULL,
    package_json JSON NULL,
    checks_json JSON NULL,
    episode_id BIGINT UNSIGNED NULL,
    error_summary VARCHAR(255) NULL,
    lease_token CHAR(36) NULL,
    lease_until DATETIME(6) NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY live_finishes_run (run_id),
    KEY live_finishes_episode (episode_id),
    CONSTRAINT live_finishes_run_fk FOREIGN KEY (run_id) REFERENCES runs (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE credentials MODIFY ciphertext VARBINARY(8192) NOT NULL;
