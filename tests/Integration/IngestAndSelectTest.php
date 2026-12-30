<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Integration;

use MorningBrief\Application\App;
use MorningBrief\Application\IngestService;
use MorningBrief\Http\Request;
use MorningBrief\Infrastructure\Clock;
use PHPUnit\Framework\TestCase;

final class IngestAndSelectTest extends TestCase
{
    private App $app;
    private string $csrfCookie = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    protected function setUp(): void
    {
        $this->app = mb_boot();
        if (!$this->app->auth->ownerExists()) {
            $this->app->auth->createOwner('nik', 'correct-horse-battery');
        }
    }

    protected function tearDown(): void
    {
        mb_close_db($this->app->db);
    }

    public function testFixtureIngestSelectsStoriesAndDoesNotPublish(): void
    {
        $now = $this->app->db->now();
        $this->app->db->pdo()->exec("UPDATE topics SET enabled = 1, updated_at = UTC_TIMESTAMP(6)");
        foreach (['https://news.example.test/rss.xml', 'https://desk.example.test/rss.xml'] as $url) {
            $host = parse_url($url, PHP_URL_HOST);
            $this->app->db->pdo()->prepare(
                'INSERT INTO sources (normalized_url, source_type, host, publisher, enabled, health, created_at, updated_at)
                 VALUES (?, ?, ?, ?, 1, ?, ?, ?)'
            )->execute([$url, 'rss', $host, $host, 'unknown', $now, $now]);
        }

        $schedule = $this->app->settings->schedule();
        $this->assertNotNull($schedule);
        $created = $this->app->scheduler->enqueueStandard((int) $schedule['id'], '2026-11-15', $schedule, 'review');
        $this->assertNotNull($created);
        $this->app->worker->run(15);

        $titles = $this->app->db->pdo()->query('SELECT title FROM articles')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertContains('Fixture council opens new library wing', $titles);
        $this->assertContains('Fixture rail timetable consultation opens', $titles);
        $this->assertNotContains('Weekend sports results round-up', $titles);
        $this->assertNotContains('Fixture stale notice from last week', $titles);
        $this->assertNotContains('Fixture item dated after the edition cutoff', $titles);

        $library = (int) $this->app->db->pdo()->query("SELECT COUNT(*) FROM articles WHERE canonical_url = 'https://news.example.test/library'")->fetchColumn();
        $this->assertSame(1, $library);

        $railStories = (int) $this->app->db->pdo()->query("SELECT COUNT(*) FROM stories WHERE canonical_title = 'Fixture rail timetable consultation opens'")->fetchColumn();
        $this->assertSame(1, $railStories);
        $railLinks = (int) $this->app->db->pdo()->query(
            "SELECT COUNT(*) FROM story_articles sa JOIN stories s ON s.id = sa.story_id WHERE s.canonical_title = 'Fixture rail timetable consultation opens'"
        )->fetchColumn();
        $this->assertSame(2, $railLinks);

        $reported = (int) $this->app->db->pdo()->query('SELECT COUNT(*) FROM stories WHERE last_reported_at IS NOT NULL')->fetchColumn();
        $this->assertSame(0, $reported);
        $published = (int) $this->app->db->pdo()->query("SELECT COUNT(*) FROM episodes WHERE status = 'published'")->fetchColumn();
        $this->assertSame(0, $published);

        $run = $this->app->db->pdo()->prepare('SELECT id, state, current_stage, public_id FROM runs WHERE public_id = ?');
        $run->execute([$created['public_id']]);
        $row = $run->fetch();
        $this->assertNotSame('published', $row['state']);
        $this->assertSame('publish', $row['current_stage']);
        $this->assertSame('failed', $row['state']);
        $stages = $this->app->db->pdo()->query('SELECT stage_key, state FROM stage_runs WHERE run_id = ' . (int) $row['id'])->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->assertSame('succeeded', $stages['artwork']);
        $this->assertSame('succeeded', $stages['package']);
        $this->assertSame('succeeded', $stages['validate']);
        $this->assertSame('blocked', $stages['publish']);
        $this->assertArrayNotHasKey('notify', $stages);
        $blocked = $this->app->db->pdo()->query('SELECT error_code, error_summary FROM runs WHERE id = ' . (int) $row['id'])->fetch();
        $this->assertSame('fixture_not_publishable', $blocked['error_code']);
        $this->assertStringContainsString('fixture material is never published', $blocked['error_summary']);
        $this->assertSame(0, (int) $this->app->db->pdo()->query('SELECT COUNT(*) FROM episodes')->fetchColumn());
        $artwork = $this->app->artwork->artworkForRun((int) $row['id']);
        $this->assertNotNull($artwork);
        $this->assertSame('fixture_artwork', $artwork['kind']);
        $meta = json_decode((string) $artwork['meta_json'], true);
        $this->assertTrue($meta['fixture']);
        $this->assertSame('2026-11-15', $meta['local_date']);
        $this->assertStringContainsString('15 NOV 2026', (string) file_get_contents((string) $artwork['path']));
        $assembly = $this->app->assemble->assemblyForRun((int) $row['id']);
        $this->assertNotNull($assembly);
        $this->assertGreaterThan(1200, (int) $assembly['duration_ms']);
        $scripts = (int) $this->app->db->pdo()->query('SELECT COUNT(*) FROM scripts WHERE run_id = ' . (int) $row['id'])->fetchColumn();
        $this->assertSame(1, $scripts);
        $clips = (int) $this->app->db->pdo()->query('SELECT COUNT(*) FROM segments s JOIN scripts sc ON sc.id = s.script_id WHERE sc.run_id = ' . (int) $row['id'] . ' AND s.clip_artifact_id IS NOT NULL')->fetchColumn();
        $segments = (int) $this->app->db->pdo()->query('SELECT COUNT(*) FROM segments s JOIN scripts sc ON sc.id = s.script_id WHERE sc.run_id = ' . (int) $row['id'])->fetchColumn();
        $this->assertGreaterThan(0, $clips);
        $this->assertSame($segments, $clips);
        $segment = (string) $this->app->db->pdo()->query('SELECT display_text FROM segments s JOIN scripts sc ON sc.id = s.script_id WHERE sc.run_id = ' . (int) $row['id'] . ' AND s.claim_ids_json IS NOT NULL AND s.claim_ids_json <> \'[]\' ORDER BY s.id LIMIT 1')->fetchColumn();
        $this->assertStringContainsString('According to the stored fixture claim:', $segment);
        $packets = (int) $this->app->db->pdo()->query('SELECT COUNT(*) FROM research_packets WHERE run_id = ' . (int) $row['id'])->fetchColumn();
        $this->assertGreaterThan(0, $packets);
        $claim = (string) $this->app->db->pdo()->query('SELECT text FROM claims WHERE run_id = ' . (int) $row['id'] . ' ORDER BY id LIMIT 1')->fetchColumn();
        $this->assertStringContainsString('Fixture source states:', $claim);
        $invented = (int) $this->app->db->pdo()->query("SELECT COUNT(*) FROM claim_sources cs JOIN articles a ON a.id = cs.article_id JOIN claims c ON c.id = cs.claim_id WHERE c.run_id = " . (int) $row['id'] . " AND a.canonical_url NOT LIKE 'https://%.example.test/%'")->fetchColumn();
        $this->assertSame(0, $invented);

        $selections = (int) $this->app->db->pdo()->query('SELECT COUNT(*) FROM selections WHERE run_id = ' . (int) $row['id'])->fetchColumn();
        $this->assertGreaterThan(0, $selections);

        $spoiler = $this->app->db->pdo()->prepare("SELECT title_redacted FROM ingest_rejections WHERE run_id = ? AND reason = 'hard_exclusion'");
        $spoiler->execute([(int) $row['id']]);
        $this->assertSame('[redacted]', $spoiler->fetchColumn());

        $session = $this->app->auth->issueSession(1);
        $studio = $this->app->handle($this->request('GET', '/admin/editor', [], [
            'mb_session' => $session,
            'mb_csrf' => $this->csrfCookie,
        ]));
        $this->assertSame(200, $studio->status);
        $this->assertStringContainsString('Fixture rail timetable consultation opens', $studio->body);
        $this->assertStringContainsString('synthetic feeds', $studio->body);
        $this->assertStringContainsString('Research claims', $studio->body);
        $this->assertStringContainsString('Synthetic fixture material', $studio->body);
        $this->assertStringContainsString('Fixture script', $studio->body);
        $this->assertStringContainsString('According to the stored fixture claim:', $studio->body);
        $this->assertStringContainsString('Fixture audio', $studio->body);
        $this->assertStringContainsString('labelled fixture tones', $studio->body);
        $this->assertStringContainsString('Fixture assembly', $studio->body);
        $artworkUrl = '/admin/artwork/' . (int) $artwork['id'];
        $this->assertStringContainsString('Fixture artwork', $studio->body);
        $this->assertStringContainsString($artworkUrl, $studio->body);
        $this->assertStringContainsString('labelled fixture material', $studio->body);
        $this->assertStringContainsString('/admin/assemblies/' . (int) $assembly['id'], $studio->body);
        $this->assertStringNotContainsString('Artwork and publication stay blocked', $studio->body);
        $this->assertStringNotContainsString('style=', $studio->body);
        $inspector = $this->app->handle($this->request('GET', '/admin/runs/' . $row['public_id'], [], [
            'mb_session' => $session,
            'mb_csrf' => $this->csrfCookie,
        ]));
        $this->assertSame(200, $inspector->status);
        $this->assertStringContainsString($artworkUrl, $inspector->body);
        $this->assertStringContainsString('Fixture assembly', $inspector->body);
        $this->assertStringContainsString('labelled fixture material', $inspector->body);
        $this->assertStringContainsString('fixture artwork 600×600', $inspector->body);
        foreach ([$studio->body, $inspector->body] as $body) {
            $this->assertStringContainsString('Fixture package', $body);
            $this->assertStringContainsString('<summary>Transcript (', $body);
            $this->assertStringContainsString('/admin/packages/', $body);
            $this->assertStringNotContainsString('Packaging and publication stay blocked', $body);
            $this->assertStringNotContainsString('Validation and publication stay blocked', $body);
            $this->assertStringContainsString('Fixture validation', $body);
            $this->assertStringContainsString('All 11 test checks passed.', $body);
            $this->assertStringContainsString('does not make this package publishable', $body);
        }
        $this->assertStringNotContainsString('Artwork and publication stay blocked', $inspector->body);
        $this->assertStringNotContainsString('Audio and publication stay blocked', $inspector->body);

        $image = $this->app->handle($this->request('GET', $artworkUrl, [], [
            'mb_session' => $session,
            'mb_csrf' => $this->csrfCookie,
        ]));
        $this->assertSame(200, $image->status);
        $this->assertSame('image/png', $image->headers['Content-Type']);
        $this->assertSame('private, no-store', $image->headers['Cache-Control']);
        $this->assertNotNull($image->file);
        $this->assertSame("\x89PNG", substr((string) file_get_contents((string) $image->file), 0, 4));
        $guestImage = $this->app->handle($this->request('GET', $artworkUrl));
        $this->assertSame(303, $guestImage->status);
        $this->assertStringStartsWith('/login', $guestImage->headers['Location']);
        $notArtwork = $this->app->handle($this->request('GET', '/admin/artwork/' . (int) $assembly['id'], [], [
            'mb_session' => $session,
            'mb_csrf' => $this->csrfCookie,
        ]));
        $this->assertSame(404, $notArtwork->status);
        $this->assertStringContainsString('cannot become a published edition', $studio->body);
        $this->assertStringNotContainsString('Play episode', $studio->body);

        $assembled = $this->app->handle($this->request('GET', '/admin/assemblies/' . (int) $assembly['id'], [], [
            'mb_session' => $session,
            'mb_csrf' => $this->csrfCookie,
        ]));
        $this->assertSame(200, $assembled->status);
        $this->assertSame('audio/wav', $assembled->headers['Content-Type']);
        $this->assertNotNull($assembled->file);
        $this->assertSame('RIFF', substr((string) file_get_contents((string) $assembled->file), 0, 4));
        $guestAssembly = $this->app->handle($this->request('GET', '/admin/assemblies/' . (int) $assembly['id']));
        $this->assertSame(303, $guestAssembly->status);

        $clipId = (int) $this->app->db->pdo()->query('SELECT clip_artifact_id FROM segments WHERE clip_artifact_id IS NOT NULL ORDER BY id LIMIT 1')->fetchColumn();
        $this->assertGreaterThan(0, $clipId);
        $clip = $this->app->handle($this->request('GET', '/admin/clips/' . $clipId, [], [
            'mb_session' => $session,
            'mb_csrf' => $this->csrfCookie,
        ]));
        $this->assertSame(200, $clip->status);
        $this->assertSame('audio/wav', $clip->headers['Content-Type']);
        $this->assertNotNull($clip->file);
        $this->assertSame('RIFF', substr((string) file_get_contents((string) $clip->file), 0, 4));
        $guest = $this->app->handle($this->request('GET', '/admin/clips/' . $clipId));
        $this->assertSame(303, $guest->status);

        $today = $this->app->handle($this->request('GET', '/', [], [
            'mb_session' => $session,
            'mb_csrf' => $this->csrfCookie,
        ]));
        $this->assertStringContainsString('The first edition is not published yet', $today->body);
    }

    public function testManualExcludeIsAuditedAndHardPolicyBlocksInclude(): void
    {
        $runId = (int) $this->app->db->pdo()->query('SELECT id FROM runs WHERE id IN (SELECT run_id FROM selections) ORDER BY id DESC LIMIT 1')->fetchColumn();
        if ($runId === 0) {
            $this->testFixtureIngestSelectsStoriesAndDoesNotPublish();
            $runId = (int) $this->app->db->pdo()->query('SELECT id FROM runs WHERE id IN (SELECT run_id FROM selections) ORDER BY id DESC LIMIT 1')->fetchColumn();
        }
        $this->assertGreaterThan(0, $runId);
        $selection = $this->app->db->pdo()->query('SELECT id, story_id FROM selections WHERE run_id = ' . $runId . ' AND included = 1 ORDER BY `rank` LIMIT 1')->fetch();
        $this->assertNotFalse($selection);

        $token = hash_hmac('sha256', $this->csrfCookie, (string) $this->app->config['key']);
        $session = $this->app->auth->issueSession(1);
        $exclude = $this->app->handle($this->request('POST', '/admin/editor', [
            '_csrf' => $token,
            'selection_id' => (string) $selection['id'],
            'action' => 'exclude',
        ], [
            'mb_session' => $session,
            'mb_csrf' => $this->csrfCookie,
        ]));
        $this->assertSame(303, $exclude->status);
        $included = (int) $this->app->db->pdo()->query('SELECT included FROM selections WHERE id = ' . (int) $selection['id'])->fetchColumn();
        $this->assertSame(0, $included);
        $audit = (int) $this->app->db->pdo()->query("SELECT COUNT(*) FROM audit_events WHERE event = 'selection.exclude'")->fetchColumn();
        $this->assertGreaterThan(0, $audit);

        $this->app->db->pdo()->prepare('UPDATE stories SET canonical_title = ?, summary = ? WHERE id = ?')
            ->execute(['Weekend sports results round-up', 'spoiler fixture', $selection['story_id']]);
        $include = $this->app->handle($this->request('POST', '/admin/editor', [
            '_csrf' => $token,
            'selection_id' => (string) $selection['id'],
            'action' => 'include',
        ], [
            'mb_session' => $session,
            'mb_csrf' => $this->csrfCookie,
        ]));
        $this->assertSame(200, $include->status);
        $this->assertStringContainsString('Hard policy still excludes this story', $include->body);
        $stillOut = (int) $this->app->db->pdo()->query('SELECT included FROM selections WHERE id = ' . (int) $selection['id'])->fetchColumn();
        $this->assertSame(0, $stillOut);
    }

    public function testSourcePreviewUsesFixtureAndDoesNotStoreArticles(): void
    {
        $before = (int) $this->app->db->pdo()->query('SELECT COUNT(*) FROM articles')->fetchColumn();
        $token = hash_hmac('sha256', $this->csrfCookie, (string) $this->app->config['key']);
        $session = $this->app->auth->issueSession(1);
        $preview = $this->app->handle($this->request('POST', '/admin/sources', [
            '_csrf' => $token,
            'preview_url' => 'https://news.example.test/rss.xml',
        ], [
            'mb_session' => $session,
            'mb_csrf' => $this->csrfCookie,
        ]));
        $this->assertSame(200, $preview->status);
        $this->assertStringContainsString('synthetic fixture material', $preview->body);
        $this->assertStringContainsString('Fixture council opens new library wing', $preview->body);
        $after = (int) $this->app->db->pdo()->query('SELECT COUNT(*) FROM articles')->fetchColumn();
        $this->assertSame($before, $after);
    }

    public function testFixtureArtworkIsIdempotentRequeueableAndBlockedWhenLive(): void
    {
        $pdo = $this->app->db->pdo();
        $find = "SELECT owner_id FROM artifact_refs WHERE owner_type = 'run' AND role = 'fixture_artwork' ORDER BY owner_id LIMIT 1";
        $runId = (int) $pdo->query($find)->fetchColumn();
        if ($runId === 0) {
            $this->testFixtureIngestSelectsStoriesAndDoesNotPublish();
            $runId = (int) $pdo->query($find)->fetchColumn();
        }
        $this->assertGreaterThan(0, $runId);
        $unit = ['run_id' => $runId];
        $original = $this->app->artwork->artworkForRun($runId);
        $this->assertNotNull($original);
        $originalId = (int) $original['id'];
        $this->assertSame('artwork_no_assembly', $this->app->artwork->artwork(['run_id' => 0])['error']);
        $count = static fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM artifacts WHERE kind = 'fixture_artwork'")->fetchColumn();
        $refs = static fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM artifact_refs WHERE owner_type = 'run' AND owner_id = {$runId} AND role = 'fixture_artwork'")->fetchColumn();
        $before = $count();

        $again = $this->app->artwork->artwork($unit);
        $this->assertSame('succeeded', $again['state']);
        $this->assertSame($originalId, $again['progress']['artwork_artifact_id']);
        $this->assertSame($before, $count());
        $this->assertSame(1, $refs());

        $dropRef = static fn () => $pdo->exec("DELETE FROM artifact_refs WHERE owner_type = 'run' AND owner_id = {$runId} AND role = 'fixture_artwork'");
        $dropRef();
        $rerender = $this->app->artwork->artwork($unit);
        $this->assertSame($originalId, $rerender['progress']['artwork_artifact_id']);
        $this->assertSame($before, $count());

        // Identical bytes held by another kind must not be attached as fixture artwork.
        $dropRef();
        $sha = (string) $pdo->query('SELECT sha256 FROM artifacts WHERE id = ' . $originalId)->fetchColumn();
        $pdo->prepare("UPDATE artifacts SET kind = 'other_image', relative_path = ? WHERE id = ?")
            ->execute([$this->app->store->artifactRelative($sha, 'png'), $originalId]);

        $pdo->exec("DELETE FROM stage_runs WHERE run_id = {$runId} AND stage_key IN ('package', 'validate', 'publish')");
        $pdo->exec("UPDATE stage_runs SET state = 'pending' WHERE run_id = {$runId} AND stage_key = 'artwork'");
        $pdo->exec("UPDATE runs SET state = 'queued', error_code = NULL, current_stage = 'artwork' WHERE id = {$runId}");

        $live = mb_boot(['mode' => 'production', 'adapter_mode' => 'live', 'providers' => ['openai' => ['api_key' => 'unused', 'image_model' => 'unused']]]);
        $this->assertFalse($live->adapters->useFixtures());
        $live->worker->run(5);
        $run = $pdo->query('SELECT state, error_code, current_stage FROM runs WHERE id = ' . $runId)->fetch();
        $this->assertSame('failed', $run['state']);
        $this->assertSame('artwork_paid_blocked', $run['error_code']);
        $this->assertSame('artwork', $run['current_stage']);
        $this->assertNull($this->app->artwork->artworkForRun($runId));
        $this->assertSame('blocked', $live->artwork->artwork($unit)['state']);
        mb_close_db($live->db);

        // Staging runs stopped here by earlier code carry blocked_artwork.
        $pdo->exec("UPDATE runs SET error_code = 'blocked_artwork' WHERE id = {$runId}");
        $this->assertSame(1, $this->app->artwork->requeueBlocked());
        $this->assertSame(0, $this->app->artwork->requeueBlocked());
        $this->app->worker->run(5);
        $this->assertSame('publish', $pdo->query('SELECT current_stage FROM runs WHERE id = ' . $runId)->fetchColumn());

        $fresh = $this->app->artwork->artworkForRun($runId);
        $this->assertNotNull($fresh);
        $this->assertNotSame($originalId, (int) $fresh['id']);
        $this->assertSame('fixture_artwork', $fresh['kind']);
        $this->assertSame(1, $refs());
        $pdo->exec('DELETE FROM artifacts WHERE id = ' . $originalId);
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM episodes')->fetchColumn());
    }

    public function testFixtureAssemblyNeverReusesAnArtifactOfAnotherKind(): void
    {
        $pdo = $this->app->db->pdo();
        $find = "SELECT owner_id FROM artifact_refs WHERE owner_type = 'run' AND role = 'fixture_assembly' ORDER BY owner_id LIMIT 1";
        $runId = (int) $pdo->query($find)->fetchColumn();
        if ($runId === 0) {
            $this->testFixtureIngestSelectsStoriesAndDoesNotPublish();
            $runId = (int) $pdo->query($find)->fetchColumn();
        }
        $original = $this->app->assemble->assemblyForRun($runId);
        $this->assertNotNull($original);
        $originalId = (int) $original['id'];
        $dropRef = static fn () => $pdo->exec("DELETE FROM artifact_refs WHERE owner_type = 'run' AND owner_id = {$runId} AND role = 'fixture_assembly'");
        $dropRef();
        $pdo->exec("UPDATE artifacts SET kind = 'fixture_clip' WHERE id = {$originalId}");

        $result = $this->app->assemble->assemble(['run_id' => $runId]);
        $this->assertSame('succeeded', $result['state']);
        $assembly = $this->app->assemble->assemblyForRun($runId);
        $this->assertNotNull($assembly);
        $this->assertNotSame($originalId, (int) $assembly['id']);
        $this->assertSame('fixture_assembly', $assembly['kind']);

        $dropRef();
        $second = $this->app->assemble->assemble(['run_id' => $runId]);
        $this->assertSame((int) $assembly['id'], $second['progress']['assembly_artifact_id']);

        $dropRef();
        $pdo->exec('DELETE FROM artifacts WHERE id = ' . (int) $assembly['id']);
        $pdo->exec("UPDATE artifacts SET kind = 'fixture_assembly' WHERE id = {$originalId}");
        $restored = $this->app->assemble->assemble(['run_id' => $runId]);
        $this->assertSame($originalId, $restored['progress']['assembly_artifact_id']);
    }

    public function testFixturePackageIsPrivateIdempotentAndBlockedWhenLive(): void
    {
        $pdo = $this->app->db->pdo();
        $find = "SELECT owner_id FROM artifact_refs WHERE owner_type = 'run' AND role = 'fixture_package' ORDER BY owner_id LIMIT 1";
        $runId = (int) $pdo->query($find)->fetchColumn();
        if ($runId === 0) {
            $this->testFixtureIngestSelectsStoriesAndDoesNotPublish();
            $runId = (int) $pdo->query($find)->fetchColumn();
        }
        $unit = ['run_id' => $runId];
        $this->app->package->package($unit);
        $package = $this->app->package->packageForRun($runId);
        $this->assertNotNull($package);
        $manifest = $package['manifest'];
        $assembly = $this->app->assemble->assemblyForRun($runId);
        $artwork = $this->app->artwork->artworkForRun($runId);
        $this->assertTrue($manifest['fixture']);
        $this->assertFalse($manifest['publishable']);
        $this->assertSame((int) $assembly['id'], $manifest['audio']['artifact_id']);
        $this->assertSame('audio/wav', $manifest['audio']['mime']);
        $this->assertSame((int) $artwork['id'], $manifest['artwork']['artifact_id']);
        $this->assertSame((int) $assembly['duration_ms'], $manifest['duration_ms']);
        $this->assertSame(0, $manifest['chapters'][0]['start_ms']);
        $this->assertSame($manifest['duration_ms'], end($manifest['chapters'])['end_ms']);
        $script = $pdo->query('SELECT s.display_text FROM segments s JOIN scripts sc ON sc.id = s.script_id WHERE sc.run_id = ' . $runId . ' ORDER BY s.position')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame($script, array_column($manifest['lines'], 'text'));

        $cookies = ['mb_session' => $this->app->auth->issueSession(1), 'mb_csrf' => $this->csrfCookie];
        $manifestResponse = $this->app->handle($this->request('GET', '/admin/packages/' . (int) $package['id'], [], $cookies));
        $this->assertSame(200, $manifestResponse->status);
        $this->assertSame('application/json; charset=utf-8', $manifestResponse->headers['Content-Type']);
        $this->assertSame('private, no-store', $manifestResponse->headers['Cache-Control']);
        $transcriptUrl = '/admin/packages/' . (int) $package['transcript_id'];
        $transcript = $this->app->handle($this->request('GET', $transcriptUrl, [], $cookies));
        $this->assertSame('text/plain; charset=utf-8', $transcript->headers['Content-Type']);
        $text = (string) file_get_contents((string) $transcript->file);
        $this->assertStringStartsWith('FIXTURE TEST MATERIAL', $text);
        $this->assertStringContainsString((string) $script[2], $text);
        $guest = $this->app->handle($this->request('GET', $transcriptUrl));
        $this->assertSame(303, $guest->status);
        $this->assertStringStartsWith('/login', $guest->headers['Location']);
        $this->assertSame(404, $this->app->handle($this->request('GET', '/admin/packages/' . (int) $artwork['id'], [], $cookies))->status);
        $archive = $this->app->handle($this->request('GET', '/episodes', [], $cookies));
        $this->assertSame(200, $archive->status);
        $this->assertStringNotContainsString('/admin/packages/', $archive->body);
        $this->assertStringNotContainsString('Fixture briefing', $this->app->feed->rss('unused'));

        $again = $this->app->package->package($unit);
        $this->assertSame((int) $package['id'], $again['progress']['package_artifact_id']);

        $drop = static fn (string $role) => $pdo->prepare("DELETE FROM artifact_refs WHERE owner_type = 'run' AND owner_id = ? AND role = ?")->execute([$runId, $role]);
        $attach = static fn (int $id, string $role) => $pdo->prepare("INSERT INTO artifact_refs (artifact_id, owner_type, owner_id, role) VALUES (?, 'run', ?, ?)")->execute([$id, $runId, $role]);
        $drop('fixture_package');
        $this->assertSame((int) $package['id'], $this->app->package->package($unit)['progress']['package_artifact_id']);

        $drop('fixture_artwork');
        $this->assertNull($this->app->package->packageForRun($runId));
        $this->assertSame('package_no_artwork', $this->app->package->package($unit)['error']);
        $attach((int) $artwork['id'], 'fixture_artwork');
        $drop('fixture_assembly');
        $this->assertSame('package_no_assembly', $this->app->package->package($unit)['error']);
        $attach((int) $assembly['id'], 'fixture_assembly');
        $drop('fixture_package');
        $segment = $pdo->query('SELECT s.id, s.clip_artifact_id FROM segments s JOIN scripts sc ON sc.id = s.script_id WHERE sc.run_id = ' . $runId . ' ORDER BY s.position LIMIT 1')->fetch();
        $pdo->exec('UPDATE segments SET clip_artifact_id = NULL WHERE id = ' . (int) $segment['id']);
        $this->assertSame('package_missing_clip', $this->app->package->package($unit)['error']);
        $pdo->exec('UPDATE segments SET clip_artifact_id = ' . (int) $segment['clip_artifact_id'] . ' WHERE id = ' . (int) $segment['id']);

        $pdo->exec("DELETE FROM stage_runs WHERE run_id = {$runId} AND stage_key IN ('validate', 'publish')");
        $pdo->exec("UPDATE stage_runs SET state = 'pending' WHERE run_id = {$runId} AND stage_key = 'package'");
        $pdo->exec("UPDATE runs SET state = 'queued', error_code = NULL, current_stage = 'package' WHERE id = {$runId}");
        $live = mb_boot(['mode' => 'production', 'adapter_mode' => 'live']);
        $live->worker->run(5);
        mb_close_db($live->db);
        $this->assertSame('package_unverified', $pdo->query('SELECT error_code FROM runs WHERE id = ' . $runId)->fetchColumn());
        $this->assertNull($this->app->package->packageForRun($runId));

        $pdo->exec("UPDATE runs SET error_code = 'blocked_package' WHERE id = {$runId}");
        $this->assertSame(1, $this->app->package->requeueBlocked());
        $this->assertSame(0, $this->app->package->requeueBlocked());
        $this->app->worker->run(5);
        $this->assertSame('fixture_not_publishable', $pdo->query('SELECT error_code FROM runs WHERE id = ' . $runId)->fetchColumn());
        $this->assertSame((int) $package['id'], (int) $this->app->package->packageForRun($runId)['id']);
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM episodes')->fetchColumn());
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM chapters')->fetchColumn());
    }

    public function testFixtureValidationReportsFailuresAndAFixtureRunIsNeverPublished(): void
    {
        $pdo = $this->app->db->pdo();
        $find = "SELECT owner_id FROM artifact_refs WHERE owner_type = 'run' AND role = 'fixture_validation' ORDER BY owner_id LIMIT 1";
        $runId = (int) $pdo->query($find)->fetchColumn();
        if ($runId === 0) {
            $this->testFixtureIngestSelectsStoriesAndDoesNotPublish();
            $runId = (int) $pdo->query($find)->fetchColumn();
        }
        $unit = ['run_id' => $runId];
        $first = $this->app->validate->validate($unit);
        $this->assertSame('succeeded', $first['state']);
        $second = $this->app->validate->validate($unit);
        $this->assertSame($first['progress']['validation_artifact_id'], $second['progress']['validation_artifact_id']);
        $refs = static fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM artifact_refs WHERE owner_id = {$runId} AND role = 'fixture_validation'")->fetchColumn();
        $this->assertSame(1, $refs());
        $report = $this->app->validate->validationForRun($runId);
        $this->assertTrue($report['fixture']);
        $this->assertFalse($report['publishable']);
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM validation_checks')->fetchColumn());

        $requeue = static function (string $stage) use ($pdo, $runId): void {
            $pdo->prepare('DELETE FROM stage_runs WHERE run_id = ? AND id > (SELECT id FROM (SELECT id FROM stage_runs WHERE run_id = ? AND stage_key = ?) s)')->execute([$runId, $runId, $stage]);
            $pdo->prepare("UPDATE stage_runs SET state = 'pending' WHERE run_id = ? AND stage_key = ?")->execute([$runId, $stage]);
            $pdo->prepare("UPDATE runs SET state = 'queued', error_code = NULL, current_stage = ? WHERE id = ?")->execute([$stage, $runId]);
        };
        $error = static fn (): string => (string) $pdo->query('SELECT error_code FROM runs WHERE id = ' . $runId)->fetchColumn();

        $segment = $pdo->query('SELECT s.id, s.display_text FROM segments s JOIN scripts sc ON sc.id = s.script_id WHERE sc.run_id = ' . $runId . ' ORDER BY s.position LIMIT 1')->fetch();
        $edit = $pdo->prepare('UPDATE segments SET display_text = ? WHERE id = ?');
        $edit->execute(['A changed line.', $segment['id']]);
        $requeue('validate');
        $this->app->worker->run(5);
        $this->assertSame('validate_transcript_script', $error());
        $this->assertFalse($this->app->validate->validationForRun($runId)['passed']);
        $this->assertSame(1, $refs());
        $publicId = (string) $pdo->query('SELECT public_id FROM runs WHERE id = ' . $runId)->fetchColumn();
        $page = $this->app->handle($this->request('GET', '/admin/runs/' . $publicId, [], ['mb_session' => $this->app->auth->issueSession(1), 'mb_csrf' => $this->csrfCookie]));
        $this->assertStringContainsString('1 of 11 test checks failed.', $page->body);
        $this->assertStringContainsString('Transcript matches the stored script · Line 1 differs from the stored script.', $page->body);
        $edit->execute([$segment['display_text'], $segment['id']]);

        $live = mb_boot(['mode' => 'production', 'adapter_mode' => 'live']);
        $requeue('validate');
        $live->worker->run(5);
        $this->assertSame('validate_unverified', $error());
        $pdo->exec("UPDATE runs SET error_code = 'blocked_validate' WHERE id = {$runId}");
        $this->assertSame(1, $this->app->validate->requeueBlocked());
        $this->assertSame(0, $this->app->validate->requeueBlocked());
        $this->app->worker->run(5);
        $this->assertSame('fixture_not_publishable', $error());
        $this->assertTrue($this->app->validate->validationForRun($runId)['passed']);

        // The guard holds even when a worker in live mode picks up a fixture run.
        $requeue('publish');
        $live->worker->run(5);
        $this->assertSame('fixture_not_publishable', $error());
        $this->assertSame('blocked', $live->publish->publish($unit)['state']);
        $this->assertSame('blocked_publish', $live->publish->publish(['run_id' => 0])['error']);
        $this->assertSame('fixture_not_publishable', $this->app->publish->publish(['run_id' => 0])['error']);
        $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM stage_runs WHERE stage_key = 'notify'")->fetchColumn());
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM episodes')->fetchColumn());
        $this->assertStringNotContainsString('Fixture briefing', $this->app->feed->rss('unused'));
        mb_close_db($live->db);
    }

    public function testFixtureRunBeforeTheCutoffKeepsItsFixtureStories(): void
    {
        $pdo = $this->app->db->pdo();
        if ((int) $pdo->query("SELECT COUNT(*) FROM sources WHERE host = 'news.example.test' AND enabled = 1")->fetchColumn() === 0) {
            $this->testFixtureIngestSelectsStoriesAndDoesNotPublish();
        }
        $schedule = $this->app->settings->schedule();
        $this->assertNotNull($schedule);
        $this->assertStringStartsWith('04:30', (string) $schedule['cutoff_local']);
        $created = $this->app->scheduler->enqueueStandard((int) $schedule['id'], '2026-11-20', $schedule, 'review');
        $this->assertNotNull($created);
        $runId = (int) $created['run_id'];

        // 01:00 Europe/London, well before the 04:30 cutoff.
        $clock = new Clock(new \DateTimeImmutable('2026-11-20 01:00:00', new \DateTimeZone('UTC')));
        $ingest = new IngestService($this->app->db, $this->app->settings, $this->app->adapters, $clock);
        $this->assertSame('succeeded', $ingest->ingest(['run_id' => $runId])['state']);

        $rejections = $pdo->query('SELECT title_redacted, reason FROM ingest_rejections WHERE run_id = ' . $runId)->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->assertArrayNotHasKey('Fixture council opens new library wing', $rejections);
        $this->assertArrayNotHasKey('Fixture Westminster debate on local libraries', $rejections);
        $this->assertSame('outside_lookback', $rejections['Fixture stale notice from last week']);
        $this->assertSame('future_dated', $rejections['Fixture item dated after the edition cutoff']);

        $selection = $this->app->selection->select(['run_id' => $runId]);
        $this->assertGreaterThan(0, $selection['progress']['clusters']);
        $debate = $pdo->query("SELECT published_at FROM articles WHERE canonical_url = 'https://news.example.test/westminster-libraries'")->fetchColumn();
        $this->assertSame('2026-11-20 03:30:00.000000', $debate);
        $pdo->exec("UPDATE runs SET state = 'cancelled' WHERE id = {$runId}");
    }

    /** @param array<string, mixed> $post @param array<string, string> $cookies */
    private function request(string $method, string $path, array $post = [], array $cookies = []): Request
    {
        return new Request($method, $path, [], $post, ['REMOTE_ADDR' => '127.0.0.1', 'REQUEST_METHOD' => $method], $cookies);
    }
}
