-- Custom scheduled runs, their automatic occurrences, blackout dates and cron state.

CREATE TABLE scheduled_runs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(80) NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    repeat_kind VARCHAR(10) NOT NULL,
    weekdays VARCHAR(40) NOT NULL DEFAULT '',
    one_off_date DATE NULL,
    hours_back INT UNSIGNED NOT NULL,
    start_local CHAR(5) NOT NULL,
    cutoff_local CHAR(5) NOT NULL,
    ready_local CHAR(5) NOT NULL,
    episode_minutes INT UNSIGNED NULL,
    active_from DATETIME(6) NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE schedule_blackouts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    local_date DATE NOT NULL,
    note VARCHAR(120) NOT NULL DEFAULT '',
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY schedule_blackouts_date (local_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE automatic_runs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    scheduled_run_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(80) NOT NULL,
    local_date DATE NOT NULL,
    slot_key VARCHAR(40) NOT NULL,
    run_id BIGINT UNSIGNED NULL,
    state VARCHAR(20) NOT NULL,
    stage VARCHAR(20) NOT NULL,
    hours_back INT UNSIGNED NOT NULL,
    episode_minutes INT UNSIGNED NULL,
    start_at DATETIME(6) NOT NULL,
    cutoff_at DATETIME(6) NOT NULL,
    ready_at DATETIME(6) NOT NULL,
    owner_id BIGINT UNSIGNED NOT NULL,
    late TINYINT(1) NOT NULL DEFAULT 0,
    summary VARCHAR(255) NULL,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    finished_at DATETIME(6) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY automatic_runs_occurrence (scheduled_run_id, local_date),
    UNIQUE KEY automatic_runs_slot (slot_key),
    UNIQUE KEY automatic_runs_run (run_id),
    KEY automatic_runs_state (state),
    CONSTRAINT automatic_runs_run_fk FOREIGN KEY (run_id) REFERENCES runs (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cron_state (
    `key` VARCHAR(40) NOT NULL,
    value_json JSON NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE notification_events
    ADD COLUMN kind VARCHAR(20) NULL,
    ADD COLUMN subject VARCHAR(200) NULL,
    ADD COLUMN body TEXT NULL,
    ADD COLUMN next_attempt_at DATETIME(6) NULL,
    ADD UNIQUE KEY notification_once (incident_key, method);
