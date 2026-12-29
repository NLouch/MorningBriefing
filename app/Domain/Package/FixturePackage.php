<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Package;

final class FixturePackage
{
    public const VERSION = 'fixture-package-v1';

    /**
     * Place each stored script line on the joined audio timeline and group chapters.
     *
     * @param list<array{segment_id:string,chapter_id:string,speaker_id:string,text:string,claim_ids:list<string>,duration_ms:int}> $lines
     * @param list<array<string, mixed>> $scriptChapters
     * @return array{gap_ms:int,lines:list<array<string,mixed>>,chapters:list<array<string,mixed>>}
     */
    public static function timeline(array $lines, array $scriptChapters, int $totalMs): array
    {
        if ($lines === [] || $totalMs <= 0) {
            throw new \InvalidArgumentException('Fixture package needs script lines and audio.');
        }
        $clipMs = 0;
        foreach ($lines as $line) {
            if ($line['duration_ms'] <= 0) {
                throw new \InvalidArgumentException('A fixture clip has no length.');
            }
            $clipMs += $line['duration_ms'];
        }
        $gaps = count($lines) - 1;
        $spare = $totalMs - $clipMs;
        if ($spare < -($gaps + 1) || ($gaps === 0 && abs($spare) > 1)) {
            throw new \RuntimeException('Fixture clips do not match the joined audio length.');
        }
        $gap = $gaps > 0 ? max(0, $spare) / $gaps : 0.0;

        $placed = [];
        $offset = 0;
        foreach ($lines as $i => $line) {
            $start = $offset + $i * $gap;
            $offset += $line['duration_ms'];
            $placed[] = [
                'segment_id' => $line['segment_id'],
                'chapter_id' => $line['chapter_id'],
                'speaker_id' => $line['speaker_id'],
                'text' => $line['text'],
                'claim_ids' => $line['claim_ids'],
                'start_ms' => (int) round($start),
                'end_ms' => $i === $gaps ? $totalMs : (int) round($offset + $i * $gap),
            ];
        }

        $byId = [];
        foreach ($scriptChapters as $chapter) {
            $id = (string) ($chapter['chapter_id'] ?? '');
            if ($id !== '') {
                $byId[$id] = $chapter;
            }
        }
        $chapters = [];
        foreach ($placed as $line) {
            $id = $line['chapter_id'];
            if (!isset($byId[$id])) {
                continue;
            }
            $last = count($chapters) - 1;
            if ($last >= 0 && $chapters[$last]['chapter_id'] === $id) {
                continue;
            }
            if ($last >= 0) {
                $chapters[$last]['end_ms'] = $line['start_ms'];
            }
            $source = $byId[$id];
            $chapters[] = [
                'chapter_id' => $id,
                'title' => (string) ($source['title'] ?? $id),
                'story_id' => $source['story_id'] ?? null,
                'start_ms' => $last < 0 ? 0 : $line['start_ms'],
                'end_ms' => $totalMs,
            ];
        }

        return ['gap_ms' => (int) round($gap), 'lines' => $placed, 'chapters' => $chapters];
    }

    /** @param list<array<string, mixed>> $lines */
    public static function transcript(array $lines, string $localDate): string
    {
        $out = [
            'FIXTURE TEST MATERIAL - not for publication',
            'Fixture transcript for ' . $localDate . '. Lines repeat the stored fixture script.',
            'The audio is labelled tones, not speech.',
            '',
        ];
        foreach ($lines as $line) {
            $out[] = '[' . self::clock((int) $line['start_ms']) . '] Presenter ' . $line['speaker_id'] . ': ' . $line['text'];
        }
        return implode("\n", $out) . "\n";
    }

    public static function clock(int $ms): string
    {
        $tenths = intdiv(max(0, $ms), 100);
        return sprintf('%02d:%02d.%d', intdiv($tenths, 600), intdiv($tenths, 10) % 60, $tenths % 10);
    }

    /** @param array<string, mixed> $manifest */
    public static function encode(array $manifest): string
    {
        return json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }
}
