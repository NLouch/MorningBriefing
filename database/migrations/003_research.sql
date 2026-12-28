-- Research packets for one run and story. Claims stay in the foundation tables.

CREATE TABLE research_packets (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    run_id BIGINT UNSIGNED NOT NULL,
    story_id BIGINT UNSIGNED NOT NULL,
    schema_version VARCHAR(40) NOT NULL,
    adapter_identity VARCHAR(80) NOT NULL,
    validation_status VARCHAR(20) NOT NULL,
    packet_json JSON NOT NULL,
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY research_packets_run_story (run_id, story_id),
    CONSTRAINT research_packets_run_fk FOREIGN KEY (run_id) REFERENCES runs (id),
    CONSTRAINT research_packets_story_fk FOREIGN KEY (story_id) REFERENCES stories (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
