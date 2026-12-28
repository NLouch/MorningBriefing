<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Unit;

use MorningBrief\Domain\Script\ScriptDraft;
use PHPUnit\Framework\TestCase;

final class ScriptDraftTest extends TestCase
{
    public function testScriptRejectsAClaimThatWasNotStored(): void
    {
        $script = $this->script(['claim-missing']);
        $errors = ScriptDraft::errors($script, ['claim-1']);
        $this->assertContains('A script segment cites a claim that was not stored for this run.', $errors);
    }

    public function testScriptRejectsASpokenWebAddress(): void
    {
        $script = $this->script(['claim-1']);
        $script['segments'][0]['spoken_text'] = 'See https://news.example.test/library';
        $errors = ScriptDraft::errors($script, ['claim-1']);
        $this->assertContains('A script segment reads a web address aloud.', $errors);
    }

    /** @param list<string> $claimIds @return array<string, mixed> */
    private function script(array $claimIds): array
    {
        return [
            'schema' => ScriptDraft::SCHEMA,
            'speakers' => [
                ['id' => 'A', 'display_name' => 'Presenter A'],
                ['id' => 'B', 'display_name' => 'Presenter B'],
            ],
            'chapters' => [['chapter_id' => 'intro', 'title' => 'Opening']],
            'segments' => [[
                'segment_id' => 'intro-1',
                'chapter_id' => 'intro',
                'speaker_id' => 'A',
                'display_text' => 'This is a fixture briefing.',
                'spoken_text' => 'This is a fixture briefing.',
                'claim_ids' => $claimIds,
            ]],
        ];
    }
}
