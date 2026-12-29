<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Unit;

use MorningBrief\Domain\Research\LiveDraftContent;
use MorningBrief\Domain\Setup\Providers;
use MorningBrief\Infrastructure\Adapters\OpenAiResponses;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/fixtures/fake-openai.php';

final class LiveDraftContentTest extends TestCase
{
    public function testResearchRejectsUnknownSourcesAndUnsupportedClaims(): void
    {
        $src = static fn (string $k, int $id, string $group): array => ['key' => $k, 'article_id' => $id, 'url' => "https://x.example/{$id}", 'publisher' => "Paper {$id}", 'group' => $group, 'title' => 'Bridge reopens', 'text' => 'The bridge reopened on Tuesday with 40 staff.', 'published' => '2026-12-01', 'retrieved' => '2026-12-01'];
        $stories = [
            ['id' => 1, 'key' => 's1', 'public_id' => 'p1', 'title' => 'Bridge', 'classification' => 'new', 'sources' => [$src('s1-1', 1, 'a'), $src('s1-2', 2, 'b')]],
            ['id' => 2, 'key' => 's2', 'public_id' => 'p2', 'title' => 'Other', 'classification' => 'new', 'sources' => [$src('s2-1', 3, 'a')]],
        ];
        $claim = static fn (string $t, array $refs, string $status = 'supported'): array => ['assertion' => $t, 'classification' => 'verified_fact', 'status' => $status, 'source_ids' => $refs, 'qualification' => ''];
        $rules = [['scope' => 'spoiler', 'pattern' => 'Marvel', 'match_type' => 'phrase']];
        $result = LiveDraftContent::research(['stories' => [
            ['story_id' => 's1', 'headline' => 'Bridge reopens', 'synopsis' => 'It reopened.', 'claims' => [
                $claim('The bridge reopened with 40 staff.', ['s1-1', 's1-2']),
                $claim('Unknown.', ['made-up']),
                $claim('Cross-story.', ['s2-1']),
                $claim('Uncited.', []),
                $claim('Ninety-nine is 99 staff.', ['s1-1']),
            ]],
            ['story_id' => 's2', 'headline' => 'Other', 'synopsis' => 'x', 'claims' => [
                $claim('Marvel plot.', ['s2-1']),
                $claim('See https://evil.example', ['s2-1']),
                $claim('Thin.', ['s2-1'], 'insufficient'),
            ]],
            ['story_id' => 's7', 'claims' => []],
        ]], $stories, $rules, '2026-12-01 00:00:00');
        $this->assertCount(1, $result['packets']);
        $claims = $result['packets'][0]['claims'];
        $this->assertCount(1, $claims);
        $this->assertSame('2 independent sources', $claims[0]['corroboration']);
        $this->assertSame(8, $result['rejected']);
    }

    public function testScriptValidation(): void
    {
        $plan = ['programme' => 'P', 'date' => '2026-12-02', 'date_words' => 'Wednesday 2 December 2026', 'target_minutes' => 15, 'max_minutes' => 20, 'wpm' => 150, 'target_words' => 2250, 'hosts' => ['A' => 'A', 'B' => 'B']];
        $stories = [['key' => 's1', 'story_id' => 'p1', 'headline' => 'Bridge', 'claims' => [['claim_id' => 's1-c1', 'assertion' => 'The bridge reopened with 40 staff.', 'qualification' => '', 'classification' => 'verified_fact', 'publishers' => ['Paper']]]]];
        $payload = OpenAiResponses::request('gpt-6.2-sol', 'live_script', '', LiveDraftContent::scriptInput($plan, $stories), [], 100);
        $good = fake_openai_output($payload);
        $this->assertTrue(LiveDraftContent::script($good, $plan, $stories, [])['live']);
        $cases = [
            'number' => static function (array $o): array { $o['chapters'][1]['segments'][0]['text'] = 'The bridge cost £3 million.'; return $o; },
            'link' => static function (array $o): array { $o['chapters'][1]['segments'][0]['text'] = 'Read more at bbc.co.uk.'; return $o; },
            'chapters' => static function (array $o): array { array_pop($o['chapters']); return $o; },
            'one presenter' => static function (array $o): array { foreach ($o['chapters'] as &$c) { foreach ($c['segments'] as &$s) { $s['speaker'] = 'A'; } } return $o; },
            'no claims' => static function (array $o): array { $o['chapters'][1]['segments'][0]['claim_ids'] = []; $o['chapters'][1]['segments'][0]['text'] = 'Hello.'; return $o; },
        ];
        foreach ($cases as $why => $mutate) {
            try {
                LiveDraftContent::script($mutate($good), $plan, $stories, []);
                $this->fail($why);
            } catch (\UnexpectedValueException $e) {
                $this->assertStringContainsString($why, $e->getMessage());
            }
        }
    }

    public function testMockEndpointOnlyLocally(): void
    {
        $cfg = static fn (string $env, string $url): array => ['env' => $env, 'providers' => ['openai' => ['mock_url' => $url]]];
        $this->assertTrue(OpenAiResponses::fromConfig($cfg('local', 'http://127.0.0.1:9000/v1'))->isMock());
        $this->assertFalse(OpenAiResponses::fromConfig($cfg('staging', 'http://127.0.0.1:9000/v1'))->isMock());
        $this->assertFalse(OpenAiResponses::fromConfig($cfg('production', 'http://127.0.0.1:9000/v1'))->isMock());
        $this->assertFalse(OpenAiResponses::fromConfig($cfg('local', 'https://evil.example/v1'))->isMock());
        $this->assertArrayNotHasKey('reasoning', OpenAiResponses::request('gpt-4.1', 'n', '', '', [], 1));
        $this->assertContains('gpt-6.2-sol', Providers::SUGGESTED_MODELS['research']);
        $this->assertSame(['gpt-image-2.6-flare', 'gpt-image-2.6-sunburst'], Providers::SUGGESTED_MODELS['image']);
        $this->assertSame(['eleven_v4', 'eleven_v4_turbo'], Providers::SUGGESTED_MODELS['tts']);
    }
}
