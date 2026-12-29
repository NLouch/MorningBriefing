<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Unit;

use MorningBrief\Domain\Audio\Id3;
use MorningBrief\Domain\Package\EpisodePackage;
use MorningBrief\Domain\Package\PodcastFeed;
use MorningBrief\Infrastructure\Adapters\CloudConvertMastering;
use MorningBrief\Infrastructure\Adapters\MetOfficeForecast;
use MorningBrief\Infrastructure\Http\ProviderHttp;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/fixtures/fake-metoffice.php';

final class FinishedEpisodeUnitTest extends TestCase
{
    public function testForecastSummaryAndAttribution(): void
    {
        $now = new \DateTimeImmutable('2026-12-02 06:00:00', new \DateTimeZone('UTC'));
        $f = MetOfficeForecast::summarise(fake_metoffice_hourly($now), '2026-12-02', 'Europe/London', $now);
        $this->assertSame([6, 21, 60], [$f['from_hour'], $f['to_hour'], $f['rain_pct']]);
        $this->assertSame('light rain', $f['parts']['afternoon']);
        $packet = MetOfficeForecast::packet($f, 'Leeds');
        $this->assertSame('weather', $packet['key']);
        $this->assertNull($packet['story_id']);
        $this->assertStringContainsString('Met Office', $packet['claims'][0]['assertion']);
        $this->assertSame('Powered by Met Office data', $packet['weather']['attribution']);
    }

    public function testStaleOrMissingForecastIsRefused(): void
    {
        $now = new \DateTimeImmutable('2026-12-02 06:00:00', new \DateTimeZone('UTC'));
        foreach ([[fake_metoffice_hourly($now->modify('-2 days')), '2026-12-02'], [fake_metoffice_hourly($now), '2026-12-10'], [[], '2026-12-02']] as [$json, $date]) {
            try {
                MetOfficeForecast::summarise($json, $date, 'Europe/London', $now);
                $this->fail('Expected refusal');
            } catch (\UnexpectedValueException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testCloudConvertParsingAndTrustedHosts(): void
    {
        $this->assertNull(CloudConvertMastering::parseMeasurement('{"input_i":"-inf","input_tp":"0","input_lra":"0","input_thresh":"0","target_offset":"0"}'));
        $v = CloudConvertMastering::parseVerification("silence_end: 9 | silence_duration: 3.5\nSummary:\n I: -19.1 LUFS\n Peak: -2.0 dBFS");
        $this->assertSame(['lufs' => -19.1, 'true_peak' => -2.0, 'silence_seconds' => 3.5], $v);
        $called = false;
        $client = new CloudConvertMastering(new ProviderHttp(static function () use (&$called): array {
            $called = true;
            return ['status' => 200, 'body' => 'x'];
        }));
        $this->assertNull($client->download(['tasks' => [['name' => 'export', 'result' => ['files' => [['url' => 'https://evil.example/cloudconvert.com']]]]]]));
        $this->assertFalse($called);
        $this->assertNull(ProviderHttp::mockUrl(['env' => 'staging', 'providers' => ['metoffice' => ['mock_url' => 'http://127.0.0.1:9000']]], 'metoffice'));
    }

    public function testId3AndFeedRoundTrip(): void
    {
        $chapters = [['chapter_id' => 'intro', 'title' => 'Hello & welcome', 'start_ms' => 0, 'end_ms' => 1000], ['chapter_id' => 'outro', 'title' => 'Bye', 'start_ms' => 1000, 'end_ms' => 2000]];
        $tag = Id3::read(Id3::tag(['title' => 'Café', 'show' => 'Show', 'artist' => 'A', 'date' => '2026-12-02', 'comment' => 'c'], $chapters, 'jpg', 'image/jpeg'));
        $this->assertSame('Café', $tag['frames']['TIT2']);
        $this->assertSame([0, 1000], array_column($tag['chapters'], 'start_ms'));
        $this->assertSame('1.2.0', json_decode(EpisodePackage::chaptersJson($chapters), true)['version']);
        $xml = PodcastFeed::build('https://x.example', 't', ['name' => 'A & B'], [['public_id' => 'u', 'guid' => 'g', 'title' => '<T>', 'summary' => 's', 'notes' => '<p>n</p>', 'published_at' => '2026-12-02 06:00:00', 'duration_ms' => 2000, 'bytes' => 10, 'art' => 'artwork.jpg']]);
        $this->assertSame([], PodcastFeed::problems($xml, 'https://x.example'));
        $this->assertNotSame([], PodcastFeed::problems($xml, 'https://y.example'));
    }
}
