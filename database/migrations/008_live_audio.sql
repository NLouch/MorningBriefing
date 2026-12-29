-- Owner-confirmed voice samples and review audio for a live draft.

CREATE TABLE live_audio (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    run_id BIGINT UNSIGNED NOT NULL,
    kind VARCHAR(20) NOT NULL,
    round INT UNSIGNED NOT NULL DEFAULT 1,
    state VARCHAR(20) NOT NULL,
    confirmed_by BIGINT UNSIGNED NOT NULL,
    confirmed_at DATETIME(6) NOT NULL,
    estimate_micros BIGINT NOT NULL,
    ceiling_micros BIGINT NOT NULL,
    spent_before_micros BIGINT NOT NULL DEFAULT 0,
    plan_json JSON NOT NULL,
    result_json JSON NULL,
    artifact_id BIGINT UNSIGNED NULL,
    error_summary VARCHAR(255) NULL,
    lease_token CHAR(36) NULL,
    lease_until DATETIME(6) NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY live_audio_run_kind (run_id, kind),
    CONSTRAINT live_audio_run_fk FOREIGN KEY (run_id) REFERENCES runs (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE live_audio_clips (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    audio_id BIGINT UNSIGNED NOT NULL,
    position INT UNSIGNED NOT NULL,
    segment_id BIGINT UNSIGNED NULL,
    chapter_key VARCHAR(80) NOT NULL,
    speaker CHAR(1) NOT NULL,
    spoken_text TEXT NOT NULL,
    voice VARCHAR(80) NOT NULL,
    input_hash CHAR(64) NOT NULL,
    characters INT UNSIGNED NOT NULL,
    reserve_micros BIGINT NOT NULL,
    state VARCHAR(20) NOT NULL,
    round INT UNSIGNED NOT NULL DEFAULT 0,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    total_attempts INT UNSIGNED NOT NULL DEFAULT 0,
    provider_request_id BIGINT UNSIGNED NULL,
    artifact_id BIGINT UNSIGNED NULL,
    error_summary VARCHAR(255) NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY live_audio_clips_unit (audio_id, position),
    CONSTRAINT live_audio_clips_audio_fk FOREIGN KEY (audio_id) REFERENCES live_audio (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
