-- Encrypted provider credentials, per-call usage estimates and indexes for budget checks.

CREATE TABLE credentials (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(60) NOT NULL,
    ciphertext VARBINARY(2048) NOT NULL,
    nonce BINARY(24) NOT NULL,
    key_version INT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY credentials_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE price_catalog
    ADD COLUMN estimated_units BIGINT UNSIGNED NOT NULL DEFAULT 1 AFTER quantity,
    ADD KEY price_catalog_provider (provider, model, active);

ALTER TABLE cost_ledger
    ADD KEY cost_ledger_occurred (occurred_at),
    ADD KEY cost_ledger_run (run_id);
