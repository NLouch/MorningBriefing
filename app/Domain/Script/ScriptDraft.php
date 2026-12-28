<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Script;

final class ScriptDraft
{
    public const SCHEMA = 'script-v1';

    /**
     * @param array<string, mixed> $script
     * @param list<string> $allowedClaimKeys
     * @return list<string>
     */
    public static function errors(array $script, array $allowedClaimKeys): array
    {
        $errors = [];
        if (($script['schema'] ?? '') !== self::SCHEMA) {
            $errors[] = 'Script schema is missing or unsupported.';
        }
        $speakers = $script['speakers'] ?? null;
        $chapters = $script['chapters'] ?? null;
        $segments = $script['segments'] ?? null;
        if (!is_array($speakers) || $speakers === []) {
            $errors[] = 'Script has no speakers.';
        }
        if (!is_array($chapters) || $chapters === []) {
            $errors[] = 'Script has no chapters.';
            $chapters = [];
        }
        if (!is_array($segments) || $segments === []) {
            $errors[] = 'Script has no segments.';
            $segments = [];
        }

        $speakerIds = [];
        foreach (is_array($speakers) ? $speakers : [] as $speaker) {
            $id = is_array($speaker) ? (string) ($speaker['id'] ?? '') : '';
            if ($id !== 'A' && $id !== 'B') {
                $errors[] = 'A script speaker is not A or B.';
                continue;
            }
            $speakerIds[$id] = true;
        }

        $chapterIds = [];
        foreach ($chapters as $chapter) {
            $id = is_array($chapter) ? (string) ($chapter['chapter_id'] ?? '') : '';
            if ($id === '') {
                $errors[] = 'A script chapter has no id.';
                continue;
            }
            $chapterIds[$id] = true;
        }

        $allowed = array_fill_keys($allowedClaimKeys, true);
        $segmentIds = [];
        foreach ($segments as $segment) {
            if (!is_array($segment)) {
                $errors[] = 'A script segment is not an object.';
                continue;
            }
            $id = (string) ($segment['segment_id'] ?? '');
            if ($id === '' || isset($segmentIds[$id])) {
                $errors[] = 'A script segment id is missing or repeated.';
            }
            $segmentIds[$id] = true;
            if (!isset($speakerIds[(string) ($segment['speaker_id'] ?? '')])) {
                $errors[] = 'A script segment uses an unknown speaker.';
            }
            if (!isset($chapterIds[(string) ($segment['chapter_id'] ?? '')])) {
                $errors[] = 'A script segment uses an unknown chapter.';
            }
            $display = trim((string) ($segment['display_text'] ?? ''));
            $spoken = trim((string) ($segment['spoken_text'] ?? ''));
            if ($display === '' || $spoken === '') {
                $errors[] = 'A script segment has no text.';
            }
            if (preg_match('#https?://#i', $spoken) === 1) {
                $errors[] = 'A script segment reads a web address aloud.';
            }
            $claimIds = $segment['claim_ids'] ?? [];
            if (!is_array($claimIds)) {
                $errors[] = 'A script segment has an invalid claim list.';
                continue;
            }
            foreach ($claimIds as $claimId) {
                if (!isset($allowed[(string) $claimId])) {
                    $errors[] = 'A script segment cites a claim that was not stored for this run.';
                }
            }
        }

        return array_values(array_unique($errors));
    }
}
