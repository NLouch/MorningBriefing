<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Unit;

use MorningBrief\Domain\Artwork\FixtureCover;
use MorningBrief\Domain\Audio\FixtureJoin;
use MorningBrief\Domain\Audio\FixtureTone;
use MorningBrief\Domain\Package\FixturePackage;
use MorningBrief\Domain\Validation\FixtureValidation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FixtureValidationTest extends TestCase
{
    public function testAConsistentFixturePackagePassesEveryCheck(): void
    {
        [$input, $manifest] = $this->fixture();
        $checks = FixtureValidation::checks($this->withManifest($input, $manifest));
        $this->assertCount(11, $checks);
        $this->assertSame([], $this->failed($checks));
    }

    /** @param callable(array<string,mixed>, array<string,mixed>):array{array<string,mixed>,array<string,mixed>} $change */
    #[DataProvider('failures')]
    public function testAFaultFailsTheMatchingCheck(string $key, callable $change): void
    {
        [$input, $manifest] = $this->fixture();
        [$input, $manifest] = $change($input, $manifest);
        $this->assertContains($key, $this->failed(FixtureValidation::checks($this->withManifest($input, $manifest))));
    }

    public function testAnUnreadableManifestFails(): void
    {
        [$input, $manifest] = $this->fixture();
        $input = $this->withManifest($input, $manifest);
        $input['manifest']['bytes'] = '{broken';
        $input['manifest']['sha256'] = hash('sha256', '{broken');
        $checks = FixtureValidation::checks($input);
        $this->assertSame('manifest', $checks[0]['key']);
        $this->assertFalse($checks[0]['passed']);
        $this->assertSame('The manifest is not valid JSON.', $checks[0]['detail']);
    }

    /** @return iterable<string, array{string, callable}> */
    public static function failures(): iterable
    {
        $manifest = static fn (callable $edit) => static fn (array $i, array $m) => [$i, $edit($m)];
        $input = static fn (callable $edit) => static fn (array $i, array $m) => [$edit($i), $m];
        $set = static fn (array $m, array $path, mixed $value): array => self::put($m, $path, $value);

        yield 'publishable' => ['manifest_labels', $manifest(fn ($m) => $set($m, ['publishable'], true))];
        yield 'other run' => ['manifest_labels', $manifest(fn ($m) => $set($m, ['run'], 'other'))];
        yield 'missing audio' => ['audio_file', $input(static function ($i) { $i['media']['audio'] = null; return $i; })];
        yield 'cover checksum' => ['artwork_file', $manifest(fn ($m) => $set($m, ['artwork', 'sha256'], str_repeat('0', 64)))];
        yield 'transcript missing' => ['transcript_file', $input(static function ($i) { $i['media']['transcript']['bytes'] = null; return $i; })];
        yield 'wrong duration' => ['audio_wav', $manifest(fn ($m) => $set($m, ['duration_ms'], 10))];
        yield 'truncated wav' => ['audio_wav', $input(static function ($i) { $i['media']['audio']['bytes'] = substr($i['media']['audio']['bytes'], 0, 100); return $i; })];
        yield 'broken png' => ['artwork_png', $input(static function ($i) { $i['media']['artwork']['bytes'] = substr($i['media']['artwork']['bytes'], 0, 200); return $i; })];
        yield 'changed script' => ['transcript_script', $input(static function ($i) { $i['script'][0]['text'] = 'Changed'; return $i; })];
        yield 'overlapping line' => ['line_timings', $manifest(fn ($m) => $set($m, ['lines', 1, 'start_ms'], 100))];
        yield 'chapter overrun' => ['chapter_timings', $manifest(fn ($m) => $set($m, ['chapters', 1, 'end_ms'], 999999))];
        yield 'non fixture source' => ['fixture_sources', $input(static function ($i) { $i['claims']['c1']['sources'][0]['fixture'] = false; return $i; })];
        yield 'unknown claim' => ['fixture_sources', $input(static function ($i) { $i['claims'] = []; return $i; })];
    }

    /** @param array<string|int, mixed> $data @param list<string|int> $path @return array<string|int, mixed> */
    private static function put(array $data, array $path, mixed $value): array
    {
        $key = array_shift($path);
        $data[$key] = $path === [] ? $value : self::put($data[$key], $path, $value);
        return $data;
    }

    /** @param list<array<string, mixed>> $checks @return list<string> */
    private function failed(array $checks): array
    {
        return array_values(array_column(array_filter($checks, static fn (array $c): bool => !$c['passed']), 'key'));
    }

    /** @return array{array<string, mixed>, array<string, mixed>} */
    private function fixture(): array
    {
        $tone = FixtureTone::wav(1200, 440);
        $audio = FixtureJoin::concat([$tone, $tone], 350);
        $cover = FixtureCover::png(FixtureCover::inputs([], '2026-12-29'));
        $script = [
            ['segment_id' => 'intro-1', 'chapter_id' => 'intro', 'speaker_id' => 'A', 'text' => 'Hello fixture.', 'claim_ids' => []],
            ['segment_id' => 'story-1-1', 'chapter_id' => 'story-1', 'speaker_id' => 'B', 'text' => 'Claim: Library opens.', 'claim_ids' => ['c1']],
        ];
        $chapters = [['chapter_id' => 'intro', 'title' => 'Opening', 'story_id' => null], ['chapter_id' => 'story-1', 'title' => 'Library', 'story_id' => 's1']];
        $duration = FixtureJoin::durationMs($audio);
        $timeline = FixturePackage::timeline(array_map(static fn ($l) => $l + ['duration_ms' => 1200], $script), $chapters, $duration);
        $transcript = FixturePackage::transcript($timeline['lines'], '2026-12-29');

        $media = [];
        $refs = [];
        $id = 1;
        foreach (['audio' => $audio, 'artwork' => $cover, 'transcript' => $transcript] as $key => $bytes) {
            $spec = FixtureValidation::MEDIA[$key];
            $media[$key] = ['id' => $id, 'kind' => $spec['kind'], 'mime' => $spec['mime'], 'sha256' => hash('sha256', $bytes), 'byte_size' => strlen($bytes), 'bytes' => $bytes];
            $refs[$key] = ['artifact_id' => $id++, 'kind' => $spec['kind'], 'mime' => $spec['mime'], 'sha256' => hash('sha256', $bytes), 'byte_size' => strlen($bytes)];
        }
        $input = [
            'run' => 'run-1',
            'local_date' => '2026-12-29',
            'manifest' => null,
            'media' => $media,
            'script' => $script,
            'script_chapters' => $chapters,
            'claims' => ['c1' => ['fixture' => true, 'text' => 'Library opens.', 'sources' => [['url' => 'https://news.example.test/library', 'fixture' => true]]]],
        ];
        $manifest = [
            'schema' => FixturePackage::VERSION,
            'fixture' => true,
            'publishable' => false,
            'run' => 'run-1',
            'local_date' => '2026-12-29',
            'audio' => $refs['audio'] + ['duration_ms' => $duration],
            'artwork' => $refs['artwork'] + ['width' => 600, 'height' => 600],
            'transcript' => $refs['transcript'],
            'duration_ms' => $duration,
            'chapters' => $timeline['chapters'],
            'lines' => $timeline['lines'],
        ];
        return [$input, $manifest];
    }

    /** @param array<string, mixed> $input @param array<string, mixed> $manifest @return array<string, mixed> */
    private function withManifest(array $input, array $manifest): array
    {
        $bytes = FixturePackage::encode($manifest);
        $input['manifest'] = ['id' => 9, 'sha256' => hash('sha256', $bytes), 'bytes' => $bytes];
        return $input;
    }
}
