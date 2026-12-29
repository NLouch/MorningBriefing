-- Owner-confirmed paid research and scripting for one live-feed run.

CREATE TABLE live_drafts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    run_id BIGINT UNSIGNED NOT NULL,
    round INT UNSIGNED NOT NULL DEFAULT 1,
    state VARCHAR(20) NOT NULL,
    stage VARCHAR(20) NOT NULL,
    confirmed_by BIGINT UNSIGNED NOT NULL,
    confirmed_at DATETIME(6) NOT NULL,
    estimate_micros BIGINT NOT NULL,
    ceiling_micros BIGINT NOT NULL,
    spent_before_micros BIGINT NOT NULL DEFAULT 0,
    plan_json JSON NOT NULL,
    error_summary VARCHAR(255) NULL,
    lease_token CHAR(36) NULL,
    lease_until DATETIME(6) NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY live_drafts_run (run_id),
    CONSTRAINT live_drafts_run_fk FOREIGN KEY (run_id) REFERENCES runs (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE live_draft_calls (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    draft_id BIGINT UNSIGNED NOT NULL,
    round INT UNSIGNED NOT NULL,
    role VARCHAR(20) NOT NULL,
    batch INT UNSIGNED NOT NULL,
    attempt INT UNSIGNED NOT NULL DEFAULT 1,
    state VARCHAR(20) NOT NULL,
    provider_request_id BIGINT UNSIGNED NULL,
    response_id VARCHAR(120) NULL,
    max_output_tokens INT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY live_draft_calls_unit (draft_id, round, role, batch, attempt),
    CONSTRAINT live_draft_calls_draft_fk FOREIGN KEY (draft_id) REFERENCES live_drafts (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
