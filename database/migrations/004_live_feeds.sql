-- Records on each run which feeds it reads, so that choice cannot change after queueing.

ALTER TABLE runs ADD COLUMN feed_mode VARCHAR(20) NOT NULL DEFAULT 'fixture' AFTER mode;

UPDATE runs r
JOIN stage_runs s ON s.run_id = r.id AND s.stage_key = 'ingest'
SET r.feed_mode = 'standard'
WHERE JSON_VALUE(s.progress_json, '$.fixture') = 'false';
