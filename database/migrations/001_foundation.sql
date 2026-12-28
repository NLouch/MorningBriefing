-- Morning Brief schema v1. UTC datetime(6), InnoDB, utf8mb4.

CREATE TABLE users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    username VARCHAR(80) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME(6) NOT NULL,
    last_login_at DATETIME(6) NULL,
    password_changed_at DATETIME(6) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY users_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sessions (
    id_hash CHAR(64) NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL,
    last_seen_at DATETIME(6) NOT NULL,
    expires_at DATETIME(6) NOT NULL,
    revoked_at DATETIME(6) NULL,
    PRIMARY KEY (id_hash),
    KEY sessions_user (user_id),
    CONSTRAINT sessions_user_fk FOREIGN KEY (user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_attempts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    username_norm VARCHAR(80) NOT NULL,
    ip_hash CHAR(64) NOT NULL,
    attempted_at DATETIME(6) NOT NULL,
    succeeded TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY login_attempts_lookup (username_norm, ip_hash, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE settings (
    `key` VARCHAR(80) NOT NULL,
    typed_value JSON NOT NULL,
    schema_version INT UNSIGNED NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    updated_by BIGINT UNSIGNED NULL,
    PRIMARY KEY (`key`),
    CONSTRAINT settings_user_fk FOREIGN KEY (updated_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE setting_versions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    config_json JSON NOT NULL,
    config_hash CHAR(64) NOT NULL,
    version_no INT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL,
    created_by BIGINT UNSIGNED NULL,
    PRIMARY KEY (id),
    UNIQUE KEY setting_versions_no (version_no),
    CONSTRAINT setting_versions_user_fk FOREIGN KEY (created_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE schedules (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(80) NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    timezone VARCHAR(64) NOT NULL,
    rules_json JSON NOT NULL,
    start_local CHAR(5) NOT NULL,
    target_local CHAR(5) NOT NULL,
    cutoff_local CHAR(5) NOT NULL,
    late_policy VARCHAR(40) NOT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    KEY schedules_enabled (enabled)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE topics (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug VARCHAR(80) NOT NULL,
    name VARCHAR(120) NOT NULL,
    description TEXT NULL,
    priority VARCHAR(20) NOT NULL,
    daily_policy VARCHAR(20) NOT NULL,
    default_depth VARCHAR(20) NOT NULL DEFAULT 'standard',
    position INT NOT NULL DEFAULT 0,
    geo_json JSON NULL,
    include_terms_json JSON NULL,
    caps_json JSON NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY topics_slug (slug),
    KEY topics_priority_position (priority, position)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sources (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    normalized_url VARCHAR(500) NOT NULL,
    source_type VARCHAR(20) NOT NULL DEFAULT 'rss',
    host VARCHAR(255) NOT NULL,
    publisher VARCHAR(120) NULL,
    priority VARCHAR(20) NOT NULL DEFAULT 'neutral',
    quality_tier VARCHAR(20) NOT NULL DEFAULT 'standard',
    independence_group VARCHAR(80) NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 0,
    etag VARCHAR(255) NULL,
    last_modified VARCHAR(80) NULL,
    last_fetch_at DATETIME(6) NULL,
    last_success_at DATETIME(6) NULL,
    health VARCHAR(20) NOT NULL DEFAULT 'unknown',
    config_json JSON NULL,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY sources_url (normalized_url),
    KEY sources_enabled_fetch (enabled, last_fetch_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE source_topics (
    source_id BIGINT UNSIGNED NOT NULL,
    topic_id BIGINT UNSIGNED NOT NULL,
    weight DECIMAL(6,3) NULL,
    PRIMARY KEY (source_id, topic_id),
    CONSTRAINT source_topics_source_fk FOREIGN KEY (source_id) REFERENCES sources (id),
    CONSTRAINT source_topics_topic_fk FOREIGN KEY (topic_id) REFERENCES topics (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE exclusion_rules (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    scope VARCHAR(40) NOT NULL,
    pattern VARCHAR(255) NOT NULL,
    match_type VARCHAR(20) NOT NULL,
    override_for VARCHAR(80) NULL,
    reason VARCHAR(255) NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE articles (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    source_id BIGINT UNSIGNED NULL,
    canonical_url VARCHAR(1000) NOT NULL,
    url_hash CHAR(64) NOT NULL,
    original_url VARCHAR(1000) NOT NULL,
    title VARCHAR(500) NOT NULL,
    publisher VARCHAR(120) NULL,
    author VARCHAR(120) NULL,
    language VARCHAR(16) NULL,
    published_at DATETIME(6) NULL,
    updated_at DATETIME(6) NULL,
    retrieved_at DATETIME(6) NOT NULL,
    fingerprint CHAR(64) NOT NULL,
    allowed_excerpt TEXT NULL,
    metadata_json JSON NULL,
    PRIMARY KEY (id),
    UNIQUE KEY articles_url_hash (url_hash),
    KEY articles_published (published_at),
    KEY articles_source_published (source_id, published_at),
    KEY articles_fingerprint (fingerprint),
    CONSTRAINT articles_source_fk FOREIGN KEY (source_id) REFERENCES sources (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE article_topics (
    article_id BIGINT UNSIGNED NOT NULL,
    topic_id BIGINT UNSIGNED NOT NULL,
    match_score DECIMAL(6,3) NULL,
    origin VARCHAR(20) NOT NULL,
    PRIMARY KEY (article_id, topic_id),
    CONSTRAINT article_topics_article_fk FOREIGN KEY (article_id) REFERENCES articles (id),
    CONSTRAINT article_topics_topic_fk FOREIGN KEY (topic_id) REFERENCES topics (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE voices (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    provider VARCHAR(40) NOT NULL,
    external_voice_id VARCHAR(80) NOT NULL,
    name VARCHAR(80) NOT NULL,
    locale VARCHAR(16) NOT NULL,
    accent VARCHAR(40) NULL,
    model VARCHAR(80) NULL,
    settings_json JSON NULL,
    authorised TINYINT(1) NOT NULL DEFAULT 0,
    enabled TINYINT(1) NOT NULL DEFAULT 0,
    validation_status VARCHAR(20) NOT NULL DEFAULT 'unverified',
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY voices_provider_ext (provider, external_voice_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE pronunciation_rules (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    phrase VARCHAR(120) NOT NULL,
    locale VARCHAR(16) NOT NULL DEFAULT 'en-GB',
    speak_as VARCHAR(120) NOT NULL,
    phoneme_json JSON NULL,
    case_sensitive TINYINT(1) NOT NULL DEFAULT 0,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE provider_profiles (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    kind VARCHAR(40) NOT NULL,
    adapter_key VARCHAR(40) NOT NULL,
    model VARCHAR(80) NOT NULL DEFAULT '',
    options_json JSON NULL,
    credential_ref VARCHAR(80) NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 0,
    validated_at DATETIME(6) NULL,
    capability_json JSON NULL,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY provider_profiles_kind (kind)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE editions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    schedule_id BIGINT UNSIGNED NULL,
    local_date DATE NOT NULL,
    timezone VARCHAR(64) NOT NULL,
    edition_type VARCHAR(20) NOT NULL,
    instance_key VARCHAR(80) NOT NULL,
    scheduled_at DATETIME(6) NOT NULL,
    target_at DATETIME(6) NOT NULL,
    cutoff_at DATETIME(6) NOT NULL,
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY editions_instance (instance_key),
    CONSTRAINT editions_schedule_fk FOREIGN KEY (schedule_id) REFERENCES schedules (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE artifacts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    kind VARCHAR(40) NOT NULL,
    relative_path VARCHAR(255) NOT NULL,
    mime VARCHAR(80) NOT NULL,
    byte_size BIGINT UNSIGNED NOT NULL,
    sha256 CHAR(64) NOT NULL,
    input_hash CHAR(64) NULL,
    duration_ms INT UNSIGNED NULL,
    meta_json JSON NULL,
    status VARCHAR(20) NOT NULL,
    created_at DATETIME(6) NOT NULL,
    validated_at DATETIME(6) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY artifacts_path (relative_path),
    KEY artifacts_input_hash (kind, input_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE episodes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    public_id CHAR(36) NOT NULL,
    edition_id BIGINT UNSIGNED NOT NULL,
    guid CHAR(36) NOT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    status VARCHAR(20) NOT NULL,
    title VARCHAR(255) NOT NULL,
    summary TEXT NULL,
    slug VARCHAR(180) NOT NULL,
    language VARCHAR(16) NOT NULL DEFAULT 'en-GB',
    duration_ms INT UNSIGNED NULL,
    mp3_artifact_id BIGINT UNSIGNED NULL,
    art_artifact_id BIGINT UNSIGNED NULL,
    transcript_artifact_id BIGINT UNSIGNED NULL,
    chapters_artifact_id BIGINT UNSIGNED NULL,
    published_at DATETIME(6) NULL,
    unpublished_at DATETIME(6) NULL,
    replacement_id BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY episodes_public (public_id),
    UNIQUE KEY episodes_guid (guid),
    UNIQUE KEY episodes_slug (slug),
    KEY episodes_status_published (status, published_at),
    KEY episodes_edition_version (edition_id, version),
    CONSTRAINT episodes_edition_fk FOREIGN KEY (edition_id) REFERENCES editions (id),
    CONSTRAINT episodes_mp3_fk FOREIGN KEY (mp3_artifact_id) REFERENCES artifacts (id),
    CONSTRAINT episodes_art_fk FOREIGN KEY (art_artifact_id) REFERENCES artifacts (id),
    CONSTRAINT episodes_transcript_fk FOREIGN KEY (transcript_artifact_id) REFERENCES artifacts (id),
    CONSTRAINT episodes_chapters_fk FOREIGN KEY (chapters_artifact_id) REFERENCES artifacts (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE stories (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    public_id CHAR(36) NOT NULL,
    canonical_title VARCHAR(255) NOT NULL,
    summary TEXT NULL,
    lifecycle_status VARCHAR(20) NOT NULL,
    first_seen_at DATETIME(6) NOT NULL,
    last_seen_at DATETIME(6) NOT NULL,
    last_reported_at DATETIME(6) NULL,
    event_date DATE NULL,
    entities_json JSON NULL,
    geo_json JSON NULL,
    fingerprint CHAR(64) NOT NULL,
    merged_into_id BIGINT UNSIGNED NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY stories_public (public_id),
    KEY stories_status_seen (lifecycle_status, last_seen_at),
    CONSTRAINT stories_merged_fk FOREIGN KEY (merged_into_id) REFERENCES stories (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE story_articles (
    story_id BIGINT UNSIGNED NOT NULL,
    article_id BIGINT UNSIGNED NOT NULL,
    relevance_score DECIMAL(6,3) NULL,
    evidence_role VARCHAR(20) NOT NULL,
    linked_at DATETIME(6) NOT NULL,
    origin VARCHAR(20) NOT NULL,
    PRIMARY KEY (story_id, article_id),
    CONSTRAINT story_articles_story_fk FOREIGN KEY (story_id) REFERENCES stories (id),
    CONSTRAINT story_articles_article_fk FOREIGN KEY (article_id) REFERENCES articles (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE story_topics (
    story_id BIGINT UNSIGNED NOT NULL,
    topic_id BIGINT UNSIGNED NOT NULL,
    relevance DECIMAL(6,3) NULL,
    PRIMARY KEY (story_id, topic_id),
    CONSTRAINT story_topics_story_fk FOREIGN KEY (story_id) REFERENCES stories (id),
    CONSTRAINT story_topics_topic_fk FOREIGN KEY (topic_id) REFERENCES topics (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE runs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    public_id CHAR(36) NOT NULL,
    edition_id BIGINT UNSIGNED NOT NULL,
    parent_run_id BIGINT UNSIGNED NULL,
    settings_version_id BIGINT UNSIGNED NULL,
    state VARCHAR(32) NOT NULL,
    started_at DATETIME(6) NULL,
    completed_at DATETIME(6) NULL,
    deadline_at DATETIME(6) NOT NULL,
    current_stage VARCHAR(32) NULL,
    error_code VARCHAR(40) NULL,
    error_summary VARCHAR(255) NULL,
    heartbeat_at DATETIME(6) NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL,
    mode VARCHAR(20) NOT NULL DEFAULT 'run',
    PRIMARY KEY (id),
    UNIQUE KEY runs_public (public_id),
    KEY runs_state (state),
    CONSTRAINT runs_edition_fk FOREIGN KEY (edition_id) REFERENCES editions (id),
    CONSTRAINT runs_parent_fk FOREIGN KEY (parent_run_id) REFERENCES runs (id),
    CONSTRAINT runs_settings_fk FOREIGN KEY (settings_version_id) REFERENCES setting_versions (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE ingest_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    run_id BIGINT UNSIGNED NOT NULL,
    source_id BIGINT UNSIGNED NULL,
    kind VARCHAR(20) NOT NULL,
    query_or_url_redacted VARCHAR(500) NOT NULL,
    response_status INT NULL,
    counts_json JSON NULL,
    elapsed_ms INT UNSIGNED NULL,
    error_code VARCHAR(40) NULL,
    fetched_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    KEY ingest_events_run_source (run_id, source_id),
    CONSTRAINT ingest_events_run_fk FOREIGN KEY (run_id) REFERENCES runs (id),
    CONSTRAINT ingest_events_source_fk FOREIGN KEY (source_id) REFERENCES sources (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE story_updates (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    story_id BIGINT UNSIGNED NOT NULL,
    run_id BIGINT UNSIGNED NOT NULL,
    classification VARCHAR(20) NOT NULL,
    delta_summary TEXT NULL,
    evidence_json JSON NULL,
    created_at DATETIME(6) NOT NULL,
    previous_update_id BIGINT UNSIGNED NULL,
    PRIMARY KEY (id),
    CONSTRAINT story_updates_story_fk FOREIGN KEY (story_id) REFERENCES stories (id),
    CONSTRAINT story_updates_run_fk FOREIGN KEY (run_id) REFERENCES runs (id),
    CONSTRAINT story_updates_prev_fk FOREIGN KEY (previous_update_id) REFERENCES story_updates (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE claims (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    story_id BIGINT UNSIGNED NOT NULL,
    run_id BIGINT UNSIGNED NOT NULL,
    external_claim_key VARCHAR(80) NOT NULL,
    text TEXT NOT NULL,
    classification VARCHAR(40) NOT NULL,
    status VARCHAR(20) NOT NULL,
    as_of DATETIME(6) NULL,
    qualification TEXT NULL,
    confidence_note TEXT NULL,
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    CONSTRAINT claims_story_fk FOREIGN KEY (story_id) REFERENCES stories (id),
    CONSTRAINT claims_run_fk FOREIGN KEY (run_id) REFERENCES runs (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE claim_sources (
    claim_id BIGINT UNSIGNED NOT NULL,
    article_id BIGINT UNSIGNED NOT NULL,
    relationship VARCHAR(20) NOT NULL,
    evidence_note TEXT NULL,
    PRIMARY KEY (claim_id, article_id),
    CONSTRAINT claim_sources_claim_fk FOREIGN KEY (claim_id) REFERENCES claims (id),
    CONSTRAINT claim_sources_article_fk FOREIGN KEY (article_id) REFERENCES articles (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE selections (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    run_id BIGINT UNSIGNED NOT NULL,
    story_id BIGINT UNSIGNED NOT NULL,
    included TINYINT(1) NOT NULL,
    score DECIMAL(6,2) NOT NULL,
    score_breakdown_json JSON NOT NULL,
    `rank` INT UNSIGNED NOT NULL,
    reason_json JSON NULL,
    classification VARCHAR(20) NOT NULL,
    target_seconds INT UNSIGNED NULL,
    manual_override TINYINT(1) NOT NULL DEFAULT 0,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    UNIQUE KEY selections_run_story_version (run_id, story_id, version),
    CONSTRAINT selections_run_fk FOREIGN KEY (run_id) REFERENCES runs (id),
    CONSTRAINT selections_story_fk FOREIGN KEY (story_id) REFERENCES stories (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE corrections (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    story_id BIGINT UNSIGNED NOT NULL,
    original_episode_id BIGINT UNSIGNED NOT NULL,
    original_claim_id BIGINT UNSIGNED NOT NULL,
    corrected_claim_id BIGINT UNSIGNED NULL,
    reason TEXT NOT NULL,
    status VARCHAR(20) NOT NULL,
    created_at DATETIME(6) NOT NULL,
    reported_episode_id BIGINT UNSIGNED NULL,
    PRIMARY KEY (id),
    CONSTRAINT corrections_story_fk FOREIGN KEY (story_id) REFERENCES stories (id),
    CONSTRAINT corrections_orig_ep_fk FOREIGN KEY (original_episode_id) REFERENCES episodes (id),
    CONSTRAINT corrections_orig_claim_fk FOREIGN KEY (original_claim_id) REFERENCES claims (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE episode_stories (
    episode_id BIGINT UNSIGNED NOT NULL,
    story_id BIGINT UNSIGNED NOT NULL,
    published_update_id BIGINT UNSIGNED NULL,
    position INT UNSIGNED NOT NULL,
    title_snapshot VARCHAR(255) NOT NULL,
    summary_snapshot TEXT NULL,
    classification VARCHAR(20) NOT NULL,
    claim_snapshot_json JSON NULL,
    source_snapshot_json JSON NULL,
    PRIMARY KEY (episode_id, story_id),
    KEY episode_stories_story (story_id),
    CONSTRAINT episode_stories_episode_fk FOREIGN KEY (episode_id) REFERENCES episodes (id),
    CONSTRAINT episode_stories_story_fk FOREIGN KEY (story_id) REFERENCES stories (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE scripts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    run_id BIGINT UNSIGNED NOT NULL,
    version INT UNSIGNED NOT NULL,
    status VARCHAR(20) NOT NULL,
    model VARCHAR(80) NULL,
    prompt_version VARCHAR(40) NULL,
    schema_version VARCHAR(20) NOT NULL,
    content_hash CHAR(64) NOT NULL,
    approved_by BIGINT UNSIGNED NULL,
    approved_at DATETIME(6) NULL,
    script_json JSON NOT NULL,
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY scripts_run_version (run_id, version),
    CONSTRAINT scripts_run_fk FOREIGN KEY (run_id) REFERENCES runs (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE chapters (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    episode_id BIGINT UNSIGNED NOT NULL,
    script_id BIGINT UNSIGNED NULL,
    story_id BIGINT UNSIGNED NULL,
    chapter_key VARCHAR(80) NOT NULL,
    title VARCHAR(255) NOT NULL,
    position INT UNSIGNED NOT NULL,
    start_ms INT UNSIGNED NOT NULL,
    end_ms INT UNSIGNED NOT NULL,
    artifact_id BIGINT UNSIGNED NULL,
    PRIMARY KEY (id),
    UNIQUE KEY chapters_episode_key (episode_id, chapter_key),
    CONSTRAINT chapters_episode_fk FOREIGN KEY (episode_id) REFERENCES episodes (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE segments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    script_id BIGINT UNSIGNED NOT NULL,
    chapter_key VARCHAR(80) NOT NULL,
    segment_key VARCHAR(80) NOT NULL,
    speaker CHAR(1) NOT NULL,
    voice_id BIGINT UNSIGNED NULL,
    position INT UNSIGNED NOT NULL,
    display_text TEXT NOT NULL,
    spoken_text TEXT NOT NULL,
    claim_ids_json JSON NULL,
    estimated_ms INT UNSIGNED NULL,
    clip_artifact_id BIGINT UNSIGNED NULL,
    start_ms INT UNSIGNED NULL,
    end_ms INT UNSIGNED NULL,
    content_hash CHAR(64) NOT NULL,
    status VARCHAR(20) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY segments_script_key (script_id, segment_key),
    KEY segments_script_position (script_id, position),
    CONSTRAINT segments_script_fk FOREIGN KEY (script_id) REFERENCES scripts (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE artifact_refs (
    artifact_id BIGINT UNSIGNED NOT NULL,
    owner_type VARCHAR(40) NOT NULL,
    owner_id BIGINT UNSIGNED NOT NULL,
    role VARCHAR(40) NOT NULL,
    PRIMARY KEY (artifact_id, owner_type, owner_id, role),
    CONSTRAINT artifact_refs_artifact_fk FOREIGN KEY (artifact_id) REFERENCES artifacts (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE playback_progress (
    user_id BIGINT UNSIGNED NOT NULL,
    episode_id BIGINT UNSIGNED NOT NULL,
    position_ms INT UNSIGNED NOT NULL,
    completed TINYINT(1) NOT NULL DEFAULT 0,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (user_id, episode_id),
    CONSTRAINT playback_user_fk FOREIGN KEY (user_id) REFERENCES users (id),
    CONSTRAINT playback_episode_fk FOREIGN KEY (episode_id) REFERENCES episodes (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE feedback (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    episode_id BIGINT UNSIGNED NULL,
    story_id BIGINT UNSIGNED NULL,
    dimension VARCHAR(20) NOT NULL,
    value VARCHAR(40) NOT NULL,
    note TEXT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    KEY feedback_target (user_id, story_id, dimension, active),
    CONSTRAINT feedback_user_fk FOREIGN KEY (user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE stage_runs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    run_id BIGINT UNSIGNED NOT NULL,
    stage_key VARCHAR(32) NOT NULL,
    unit_key VARCHAR(80) NOT NULL,
    attempt INT UNSIGNED NOT NULL DEFAULT 1,
    state VARCHAR(20) NOT NULL,
    lease_owner VARCHAR(80) NULL,
    lease_token CHAR(36) NULL,
    lease_until DATETIME(6) NULL,
    heartbeat_at DATETIME(6) NULL,
    input_hash CHAR(64) NULL,
    output_artifact_id BIGINT UNSIGNED NULL,
    progress_json JSON NULL,
    next_attempt_at DATETIME(6) NULL,
    error_code VARCHAR(40) NULL,
    error_summary VARCHAR(255) NULL,
    started_at DATETIME(6) NULL,
    finished_at DATETIME(6) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY stage_runs_unit (run_id, stage_key, unit_key, attempt),
    KEY stage_runs_claim (state, next_attempt_at),
    CONSTRAINT stage_runs_run_fk FOREIGN KEY (run_id) REFERENCES runs (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE provider_requests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    run_id BIGINT UNSIGNED NULL,
    stage_run_id BIGINT UNSIGNED NULL,
    provider_profile_id BIGINT UNSIGNED NULL,
    request_key CHAR(64) NOT NULL,
    input_hash CHAR(64) NOT NULL,
    external_request_id VARCHAR(120) NULL,
    status VARCHAR(20) NOT NULL,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    predicted_cost_micros BIGINT NULL,
    actual_cost_micros BIGINT NULL,
    currency CHAR(3) NOT NULL DEFAULT 'GBP',
    usage_json JSON NULL,
    result_artifact_id BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL,
    settled_at DATETIME(6) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY provider_requests_key (request_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE budgets (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    scope VARCHAR(20) NOT NULL,
    currency CHAR(3) NOT NULL DEFAULT 'GBP',
    limit_micros BIGINT NULL,
    warning_pct INT UNSIGNED NOT NULL DEFAULT 80,
    hard_stop TINYINT(1) NOT NULL DEFAULT 1,
    effective_from DATETIME(6) NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE price_catalog (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    provider VARCHAR(40) NOT NULL,
    model VARCHAR(80) NOT NULL,
    pricing_version VARCHAR(40) NOT NULL,
    meter_type VARCHAR(40) NOT NULL,
    per_unit_micros BIGINT NOT NULL,
    quantity BIGINT NOT NULL DEFAULT 1,
    currency CHAR(3) NOT NULL,
    effective_at DATETIME(6) NOT NULL,
    source_note VARCHAR(255) NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cost_ledger (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    provider_request_id BIGINT UNSIGNED NULL,
    run_id BIGINT UNSIGNED NULL,
    entry_type VARCHAR(20) NOT NULL,
    money_micros BIGINT NOT NULL,
    currency CHAR(3) NOT NULL,
    gbp_micros BIGINT NOT NULL,
    fx_rate_text VARCHAR(40) NOT NULL,
    pricing_version VARCHAR(40) NULL,
    occurred_at DATETIME(6) NOT NULL,
    reason VARCHAR(255) NOT NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE feed_tokens (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    label VARCHAR(80) NOT NULL,
    token_hash CHAR(64) NOT NULL,
    scopes_json JSON NOT NULL,
    issued_at DATETIME(6) NOT NULL,
    revoked_at DATETIME(6) NULL,
    last_used_at DATETIME(6) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY feed_tokens_hash (token_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE validation_checks (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    run_id BIGINT UNSIGNED NOT NULL,
    episode_id BIGINT UNSIGNED NULL,
    check_key VARCHAR(80) NOT NULL,
    severity VARCHAR(20) NOT NULL,
    passed TINYINT(1) NOT NULL,
    details_json JSON NULL,
    checked_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    CONSTRAINT validation_run_fk FOREIGN KEY (run_id) REFERENCES runs (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE audit_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    actor_id BIGINT UNSIGNED NULL,
    event VARCHAR(80) NOT NULL,
    entity_type VARCHAR(40) NULL,
    entity_id VARCHAR(80) NULL,
    correlation_id CHAR(36) NULL,
    redacted_details_json JSON NULL,
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    KEY audit_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE notification_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    run_id BIGINT UNSIGNED NULL,
    incident_key VARCHAR(80) NOT NULL,
    method VARCHAR(20) NOT NULL,
    status VARCHAR(20) NOT NULL,
    attempt INT UNSIGNED NOT NULL DEFAULT 1,
    error_code VARCHAR(40) NULL,
    sent_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    KEY notification_incident (incident_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE backups (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    manifest_path VARCHAR(255) NOT NULL,
    created_at DATETIME(6) NOT NULL,
    type VARCHAR(20) NOT NULL,
    verified_at DATETIME(6) NULL,
    size BIGINT UNSIGNED NULL,
    status VARCHAR(20) NOT NULL,
    encryption_key_id VARCHAR(40) NULL,
    retention_until DATETIME(6) NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE health_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    check_name VARCHAR(80) NOT NULL,
    result VARCHAR(20) NOT NULL,
    details_redacted_json JSON NULL,
    checked_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    KEY health_checked (checked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS schema_migrations (
    version VARCHAR(80) NOT NULL,
    applied_at DATETIME(6) NOT NULL,
    PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
