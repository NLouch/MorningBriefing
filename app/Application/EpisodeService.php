<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Package\EpisodePackage;
use MorningBrief\Domain\Pipeline\FeedMode;
use MorningBrief\Domain\Validation\EpisodeValidation;
use MorningBrief\Infrastructure\Database;
use MorningBrief\Infrastructure\Uuid;

/** Owner-confirmed publication and unpublication of finished live episodes. */
final class EpisodeService
{
    public const MEDIA = [
        'audio.mp3' => 'audio', 'audio' => 'audio', 'artwork.jpg' => 'cover', 'artwork.png' => 'cover', 'artwork' => 'cover',
        'cover-1200' => 'cover_1200', 'cover-600' => 'cover_600', 'chapters.json' => 'chapters', 'transcript.txt' => 'transcript', 'transcript.vtt' => 'vtt',
    ];

    public function __construct(
        private readonly Database $db,
        private readonly FinishService $finish,
        private readonly PublishService $publish,
        private readonly Audit $audit,
    ) {
    }

    /** @return array{ok:bool,error:?string} */
    public function publish(array $run, int $userId, string $reason, ?string $late = null): array
    {
        $runId = (int) $run['id'];
        $reason = mb_substr(trim($reason), 0, 200);
        if ($reason === '') {
            return ['ok' => false, 'error' => 'Give a short reason for publishing.'];
        }
        if (!FeedMode::isLiveFeeds($run) || $this->publish->hasFixtureMaterial($runId)) {
            return ['ok' => false, 'error' => 'Only finished live-feed episodes can be published.'];
        }
        $job = $this->finish->forRun($runId);
        if ($job === null || $job['package'] === null || !in_array($job['state'], ['ready', 'published'], true)) {
            return ['ok' => false, 'error' => 'This episode has not passed its checks.'];
        }
        $p = $job['package'];
        if ($late !== null && empty($p['late'])) {
            $p['late'] = $late;
            $p['summary'] = 'Late edition. ' . $p['summary'];
            $p['disclosures'][] = $late;
            $p['notes_html'] = EpisodePackage::notesHtml($p);
        }
        if (!EpisodeValidation::passed($this->finish->check($p))) {
            return ['ok' => false, 'error' => 'The episode no longer passes its checks. Finish it again before publishing.'];
        }
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('SELECT id FROM editions WHERE id = ? FOR UPDATE')->execute([$run['edition_id']]);
            $state = $pdo->prepare('SELECT state FROM runs WHERE id = ? FOR UPDATE');
            $state->execute([$runId]);
            if (in_array($state->fetchColumn(), ['cancelled', 'cancelling'], true)) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'This run was cancelled.'];
            }
            $stmt = $pdo->prepare('SELECT state, round, episode_id FROM live_finishes WHERE id = ? FOR UPDATE');
            $stmt->execute([$job['id']]);
            $now = $stmt->fetch();
            if ((int) $now['round'] !== (int) $job['round'] || !in_array($now['state'], ['ready', 'published'], true)) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'The episode changed. Review it again.'];
            }
            $at = $this->db->now();
            $other = $pdo->prepare("SELECT id FROM episodes WHERE edition_id = ? AND status = 'published' AND public_id <> ?");
            $other->execute([$run['edition_id'], $p['public_id']]);
            if ($other->fetchColumn() !== false) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Another episode for this edition is already published.'];
            }
            if ($now['episode_id'] !== null) {
                $pdo->prepare("UPDATE episodes SET status = 'published', unpublished_at = NULL, updated_at = ? WHERE id = ?")->execute([$at, $now['episode_id']]);
                $pdo->commit();
                $this->audit->record($userId, 'episode.republish', 'episode', $p['public_id'], ['reason' => $reason]);
                return ['ok' => true, 'error' => null];
            }
            $version = (int) $pdo->query('SELECT COALESCE(MAX(version), 0) + 1 FROM episodes WHERE edition_id = ' . (int) $run['edition_id'])->fetchColumn();
            $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($p['title'])), '-');
            $slug = $p['local_date'] . '-' . substr($slug, 0, 120) . '-' . substr($p['public_id'], 0, 8);
            $pdo->prepare("INSERT INTO episodes (public_id, edition_id, guid, version, status, title, summary, slug, language, duration_ms, mp3_artifact_id, art_artifact_id, transcript_artifact_id, chapters_artifact_id, published_at, created_at, updated_at) VALUES (?, ?, ?, ?, 'published', ?, ?, ?, 'en-GB', ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$p['public_id'], $run['edition_id'], $p['guid'], $version, mb_substr($p['title'], 0, 255), $p['summary'], $slug, $p['duration_ms'],
                    $p['files']['audio']['id'], $p['files']['cover']['id'], $p['files']['transcript']['id'], $p['files']['chapters']['id'], $at, $at, $at]);
            $episodeId = (int) $pdo->lastInsertId();
            $storyIds = [];
            $find = $pdo->prepare('SELECT id FROM stories WHERE public_id = ? FOR UPDATE');
            foreach ($p['stories'] as $i => $s) {
                if ($s['story_id'] === null) {
                    continue;
                }
                $find->execute([$s['story_id']]);
                $storyId = $find->fetchColumn();
                if ($storyId === false) {
                    continue;
                }
                $storyIds[$s['story_id']] = (int) $storyId;
                $prev = $pdo->prepare('SELECT id FROM story_updates WHERE story_id = ? ORDER BY id DESC LIMIT 1');
                $prev->execute([$storyId]);
                $previous = $prev->fetchColumn();
                $pdo->prepare('INSERT INTO story_updates (story_id, run_id, classification, delta_summary, evidence_json, created_at, previous_update_id) VALUES (?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$storyId, $runId, 'reported', $s['summary'], EpisodePackage::json(['episode' => $p['public_id'], 'claims' => array_column($s['claims'], 'claim_id')]), $at, $previous === false ? null : $previous]);
                $updateId = (int) $pdo->lastInsertId();
                $pdo->prepare('INSERT INTO episode_stories (episode_id, story_id, published_update_id, position, title_snapshot, summary_snapshot, classification, claim_snapshot_json, source_snapshot_json) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$episodeId, $storyId, $updateId, $i + 1, mb_substr($s['title'], 0, 255), $s['summary'], mb_substr($s['classification'], 0, 20), EpisodePackage::json($s['claims']), EpisodePackage::json($s['sources'])]);
                $pdo->prepare("UPDATE stories SET last_reported_at = ?, lifecycle_status = 'active', updated_at = ? WHERE id = ?")->execute([$at, $at, $storyId]);
            }
            $chapter = $pdo->prepare('INSERT INTO chapters (episode_id, script_id, story_id, chapter_key, title, position, start_ms, end_ms) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($p['chapters'] as $i => $c) {
                $chapter->execute([$episodeId, $p['script_id'], $storyIds[$c['story_id'] ?? ''] ?? null, $c['chapter_id'], mb_substr($c['title'], 0, 255), $i + 1, $c['start_ms'], $c['end_ms']]);
            }
            $pdo->prepare("UPDATE validation_checks SET episode_id = ? WHERE run_id = ? AND check_key LIKE 'episode.%'")->execute([$episodeId, $runId]);
            $pdo->prepare("UPDATE live_finishes SET state = 'published', episode_id = ?, updated_at = ? WHERE id = ?")->execute([$episodeId, $at, $job['id']]);
            if ($late !== null) {
                $pdo->prepare('UPDATE live_finishes SET package_json = ? WHERE id = ?')->execute([EpisodePackage::json($p), $job['id']]);
            }
            $pdo->prepare('UPDATE scripts SET approved_by = ?, approved_at = ? WHERE id = ?')->execute([$userId, $at, $p['script_id']]);
            $pdo->prepare("INSERT INTO stage_runs (run_id, stage_key, unit_key, attempt, state, error_summary, progress_json, started_at, finished_at) VALUES (?, 'publish', 'live_finish', 1, 'succeeded', 'Published by the owner.', ?, ?, ?) ON DUPLICATE KEY UPDATE finished_at = VALUES(finished_at)")
                ->execute([$runId, EpisodePackage::json(['feed_mode' => FeedMode::LIVE_FEEDS, 'episode' => $p['public_id']]), $at, $at]);
            $pdo->prepare("UPDATE runs SET current_stage = 'publish', completed_at = ? WHERE id = ?")->execute([$at, $runId]);
            $this->audit->record($userId, 'episode.publish', 'episode', $p['public_id'], ['run' => $run['public_id'], 'reason' => $reason, 'mastered' => $p['audio']['mastered'], 'stories' => count($storyIds)]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return ['ok' => true, 'error' => null];
    }

    /** @return array{ok:bool,error:?string} */
    public function unpublish(string $uuid, int $userId, string $reason): array
    {
        $reason = mb_substr(trim($reason), 0, 200);
        if ($reason === '') {
            return ['ok' => false, 'error' => 'Give a short reason for unpublishing.'];
        }
        $episode = $this->published($uuid);
        if ($episode === null) {
            return ['ok' => false, 'error' => 'That episode is not published.'];
        }
        $at = $this->db->now();
        $this->db->pdo()->prepare("UPDATE episodes SET status = 'unpublished', unpublished_at = ?, updated_at = ? WHERE id = ? AND status = 'published'")->execute([$at, $at, $episode['id']]);
        $this->audit->record($userId, 'episode.unpublish', 'episode', $uuid, ['reason' => $reason]);
        return ['ok' => true, 'error' => null];
    }

    /** A published episode with its package. */
    public function published(string $uuid): ?array
    {
        if (!Uuid::isValid($uuid)) {
            return null;
        }
        $stmt = $this->db->pdo()->prepare("SELECT e.*, ed.local_date, f.package_json FROM episodes e JOIN editions ed ON ed.id = e.edition_id JOIN live_finishes f ON f.episode_id = e.id WHERE e.public_id = ? AND e.status = 'published'");
        $stmt->execute([$uuid]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        $row['package'] = json_decode((string) $row['package_json'], true);
        unset($row['package_json']);
        return is_array($row['package']) ? $row : null;
    }

    public function media(string $uuid, string $kind): ?array
    {
        $name = self::MEDIA[$kind] ?? null;
        $episode = $name === null ? null : $this->published($uuid);
        return $episode === null ? null : $this->finish->file($episode['package'], $name);
    }

    /** @return list<array<string,mixed>> */
    public function feedItems(): array
    {
        $rows = $this->db->pdo()->query("SELECT e.published_at, f.package_json FROM episodes e JOIN live_finishes f ON f.episode_id = e.id WHERE e.status = 'published' ORDER BY e.published_at DESC, e.id DESC")->fetchAll();
        return array_map(static fn (array $r): array => FinishService::feedItem(json_decode((string) $r['package_json'], true), (string) $r['published_at']), $rows);
    }
}
