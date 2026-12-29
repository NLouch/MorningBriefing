<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Unit;

use MorningBrief\Application\LiveAudioService;
use MorningBrief\Application\SourceEnricher;
use MorningBrief\Domain\Audio\Mp3;
use MorningBrief\Domain\Research\LiveDraftContent;
use MorningBrief\Domain\Security\SsrfGuard;
use MorningBrief\Http\Response;
use MorningBrief\Infrastructure\Adapters\ArticleExcerpt;
use MorningBrief\Infrastructure\Adapters\ElevenLabsSpeech;
use MorningBrief\Infrastructure\Adapters\FeedParser;
use MorningBrief\Infrastructure\Http\SafeHttpClient;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/fixtures/fake-elevenlabs.php';

final class LiveAudioPartsTest extends TestCase
{
    public function testMp3ValidationAndJoin(): void
    {
        $tone = fake_elevenlabs_audio('a', 'x');
        $tagged = "ID3\x04\x00\x00\x00\x00\x00\x05" . 'abcde' . $tone . 'TAG' . str_repeat("\0", 125);
        $clip = Mp3::parse($tagged);
        $this->assertSame($tone, $clip['frames']);
        $this->assertSame(96, $clip['bitrate']);
        $joined = Mp3::join([$clip, $clip], 350);
        $this->assertSame([[0, $clip['duration_ms']], [Mp3::ms($clip['count'] + 13), Mp3::ms(2 * $clip['count'] + 13)]], $joined['offsets']);
        $this->assertSame($joined['duration_ms'], Mp3::parse($joined['bytes'])['duration_ms']);
        foreach (['', 'not audio at all', substr($tone, 0, -10), str_repeat(Mp3::silence($clip['header']), 5)] as $bad) {
            try {
                Mp3::parse($bad);
                $this->fail('Accepted invalid audio.');
            } catch (\UnexpectedValueException $e) {
                $this->assertStringContainsString('MP3', $e->getMessage());
            }
        }
    }

    public function testRanges(): void
    {
        $this->assertSame([0, 1], Response::range('bytes=0-1', 100));
        $this->assertSame([50, 99], Response::range('bytes=50-', 100));
        $this->assertSame([90, 99], Response::range('bytes=-10', 100));
        $this->assertSame([10, 99], Response::range('bytes=10-500', 100));
        $this->assertFalse(Response::range('bytes=100-', 100));
        $this->assertNull(Response::range(null, 100));
    }

    public function testRequestsAndErrors(): void
    {
        $this->assertSame('dialogue', ElevenLabsSpeech::request('eleven_v4', 'v', 't')['api']);
        $this->assertSame('dialogue_socket', ElevenLabsSpeech::request('eleven_v4_turbo', 'v', 't')['api']);
        $this->assertSame('/text-to-speech/v?output_format=mp3_44100_96', ElevenLabsSpeech::request('eleven_multilingual_v2', 'v', 't')['path']);
        $err = static fn (string $code, string $msg = ''): string => ElevenLabsSpeech::errorMessage(401, (string) json_encode(['detail' => ['code' => $code, 'message' => $msg]]), 'k-secret');
        $this->assertStringContainsString('text_to_speech permission', $err('missing_permissions', 'missing text_to_speech'));
        $this->assertStringContainsString('paid ElevenLabs plan', $err('paid_plan_required'));
        $this->assertStringContainsString('run out of credits', $err('quota_exceeded'));
        $this->assertStringContainsString('presenter voices', $err('voice_not_found'));
        $cfg = static fn (string $env): array => ['env' => $env, 'providers' => ['elevenlabs' => ['mock_url' => 'http://127.0.0.1:8098/v1']]];
        $this->assertTrue(ElevenLabsSpeech::fromConfig($cfg('local'))->isMock());
        $this->assertFalse(ElevenLabsSpeech::fromConfig($cfg('staging'))->isMock());
        $this->assertSame('Hello Bee Bee See (news)', LiveAudioService::spoken('Hello BBC [news]', [['phrase' => 'bbc', 'speak_as' => 'Bee Bee See', 'case_sensitive' => 0]]));
    }

    public function testTurboUsesTheDialogueSocket(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        fclose($server);
        $log = (string) tempnam(sys_get_temp_dir(), 'ws');
        $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/fixtures/fake-elevenlabs-socket.php', (string) $port, $log], [], $pipes);
        usleep(300_000);
        $result = (new ElevenLabsSpeech(null, "http://127.0.0.1:{$port}/v1"))->speak('key', 'eleven_v4_turbo', 'v', 'Hello there');
        proc_close($process);
        $seen = json_decode((string) file_get_contents($log), true);
        unlink($log);
        $this->assertSame(200, $result['status']);
        $this->assertSame(fake_elevenlabs_audio('v', 'x'), $result['body']);
        $this->assertStringContainsString('GET /v1/text-to-dialogue/stream-input?output_format=mp3_44100_96&model_id=eleven_v4_turbo', $seen[0]);
        $this->assertSame(['voices' => ['v']], json_decode($seen[1], true));
        $this->assertSame('Hello there', json_decode($seen[2], true)['inputs'][0]['text']);
    }

    public function testLongerFeedExcerptsAndPermittedPages(): void
    {
        $long = str_repeat('The council met on Tuesday to discuss the new library. ', 30);
        $xml = '<rss xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel><item><title>T</title><link>https://news.example/a</link><description>Short.</description><content:encoded><![CDATA[<p>' . $long . '</p>]]></content:encoded></item></channel></rss>';
        $item = (new FeedParser())->parse($xml)[0];
        $this->assertSame('Short.', $item['summary']);
        $this->assertSame(ArticleExcerpt::LIMIT, mb_strlen($item['excerpt']));

        $this->assertTrue(ArticleExcerpt::allowed("User-agent: *\nDisallow: /private", '/news/a'));
        $this->assertFalse(ArticleExcerpt::allowed("User-agent: *\nDisallow: /news", '/news/a'));
        $this->assertFalse(ArticleExcerpt::allowed("User-agent: *\nAllow: /\n\nUser-agent: GPTBot\nDisallow: /", '/news/a'));
        $this->assertNull(ArticleExcerpt::extract('<html><script type="application/ld+json">{"isAccessibleForFree": false}</script><article><p>' . $long . '</p></article></html>'));

        $fetched = [];
        $http = new SafeHttpClient(new SsrfGuard(static fn (): array => ['93.184.216.34']), 5, 500_000, static function (string $url) use (&$fetched, $long): array {
            $fetched[] = $url;
            return match ($url) {
                'https://open.example/robots.txt' => ['status' => 404, 'headers' => [], 'body' => ''],
                'https://open.example/a' => ['status' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => '<html><body><nav><p>' . str_repeat('Menu item ', 10) . '</p></nav><article><p>' . $long . '</p></article></body></html>'],
                'https://closed.example/robots.txt' => ['status' => 200, 'headers' => [], 'body' => "User-agent: GPTBot\nDisallow: /"],
                default => ['status' => 500, 'headers' => [], 'body' => ''],
            };
        });
        $stories = (new SourceEnricher($http))->enrich([
            ['sources' => [['url' => 'https://open.example/a', 'text' => 'Short.', 'kind' => 'feed_summary']]],
            ['sources' => [['url' => 'https://closed.example/b', 'text' => 'Short.', 'kind' => 'feed_summary']]],
        ], []);
        $this->assertSame('article_excerpt', $stories[0]['sources'][0]['kind']);
        $this->assertStringStartsWith('Short. The council met', $stories[0]['sources'][0]['text']);
        $this->assertStringNotContainsString('Menu item', $stories[0]['sources'][0]['text']);
        $this->assertSame('Short.', $stories[1]['sources'][0]['text']);
        $this->assertNotContains('https://closed.example/b', $fetched);
    }

    public function testStoryWordGuide(): void
    {
        $story = ['claims' => [['assertion' => str_repeat('word ', 40), 'qualification' => '']]];
        $this->assertSame(72, LiveDraftContent::storyWords($story, ['target_words' => 2250], 5));
        $this->assertSame(45, LiveDraftContent::storyWords($story, ['target_words' => 100], 2));
        $this->assertStringContainsString('35 to 55 words', LiveDraftContent::scriptInstructions());
    }
}
