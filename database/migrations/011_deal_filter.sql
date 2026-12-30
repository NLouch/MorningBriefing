-- Optional AI filter for deals, adverts and other promotional feed items.

ALTER TABLE sources ADD COLUMN deal_filter VARCHAR(10) NULL AFTER enabled;

CREATE TABLE deal_filters (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    run_id BIGINT UNSIGNED NOT NULL,
    round INT UNSIGNED NOT NULL DEFAULT 1,
    state VARCHAR(20) NOT NULL,
    confirmed_by BIGINT UNSIGNED NULL,
    confirmed_at DATETIME(6) NULL,
    estimate_micros BIGINT NOT NULL DEFAULT 0,
    ceiling_micros BIGINT NOT NULL DEFAULT 0,
    spent_before_micros BIGINT NOT NULL DEFAULT 0,
    plan_json JSON NOT NULL,
    error_summary VARCHAR(255) NULL,
    lease_token CHAR(36) NULL,
    lease_until DATETIME(6) NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY deal_filters_run (run_id),
    CONSTRAINT deal_filters_run_fk FOREIGN KEY (run_id) REFERENCES runs (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE deal_filter_calls (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    filter_id BIGINT UNSIGNED NOT NULL,
    round INT UNSIGNED NOT NULL,
    batch INT UNSIGNED NOT NULL,
    attempt INT UNSIGNED NOT NULL DEFAULT 1,
    state VARCHAR(20) NOT NULL,
    provider_request_id BIGINT UNSIGNED NULL,
    response_id VARCHAR(120) NULL,
    max_output_tokens INT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY deal_filter_calls_unit (filter_id, round, batch, attempt),
    CONSTRAINT deal_filter_calls_filter_fk FOREIGN KEY (filter_id) REFERENCES deal_filters (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE article_filters (
    article_id BIGINT UNSIGNED NOT NULL,
    content_hash CHAR(64) NOT NULL,
    kind VARCHAR(12) NOT NULL,
    reason VARCHAR(180) NOT NULL,
    model VARCHAR(80) NOT NULL,
    classified_at DATETIME(6) NOT NULL,
    PRIMARY KEY (article_id),
    CONSTRAINT article_filters_article_fk FOREIGN KEY (article_id) REFERENCES articles (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
