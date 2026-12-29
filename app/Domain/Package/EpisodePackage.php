<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Package;

/** Chapters, transcript and show notes for a finished live episode. */
final class EpisodePackage
{
    public const VERSION = 'episode-package-v1';

    /** Contiguous chapters from the measured timeline. */
    public static function chapters(array $timeline, array $script, int $durationMs): array
    {
        $byId = array_column($script['chapters'], null, 'chapter_id');
        $out = [];
        $count = count($timeline);
        foreach (array_values($timeline) as $i => $c) {
            $start = $i === 0 ? 0 : (int) $c['start_ms'];
            $end = $i + 1 < $count ? (int) $timeline[$i + 1]['start_ms'] : $durationMs;
            $meta = $byId[$c['chapter_id']] ?? [];
            $out[] = [
                'chapter_id' => (string) $c['chapter_id'],
                'title' => (string) ($meta['title'] ?? $c['title']),
                'story_id' => $meta['story_id'] ?? null,
                'start_ms' => $start,
                'end_ms' => $end,
            ];
        }
        return $out;
    }

    public static function chaptersJson(array $chapters): string
    {
        return self::json(['version' => '1.2.0', 'chapters' => array_map(static fn (array $c): array => [
            'startTime' => round($c['start_ms'] / 1000, 3),
            'endTime' => round($c['end_ms'] / 1000, 3),
            'title' => $c['title'],
        ], $chapters)]);
    }

    public static function transcriptText(string $title, array $chapters, array $lines, ?string $attribution): string
    {
        $out = $title . "\n";
        foreach ($chapters as $c) {
            $out .= "\n[" . self::clock($c['start_ms']) . '] ' . $c['title'] . "\n";
            foreach ($lines as $l) {
                if ($l['chapter_id'] === $c['chapter_id']) {
                    $out .= $l['speaker'] . ': ' . $l['text'] . "\n";
                }
            }
        }
        return $out . ($attribution !== null ? "\n" . $attribution . "\n" : '');
    }

    public static function vtt(array $lines): string
    {
        $out = "WEBVTT\n";
        foreach ($lines as $i => $l) {
            $esc = static fn (string $s): string => str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $s);
            $out .= "\n" . ($i + 1) . "\n" . self::stamp($l['start_ms']) . ' --> ' . self::stamp($l['end_ms']) . "\n<v " . $esc($l['speaker']) . '>' . $esc($l['text']) . "\n";
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    public static function stories(array $packets, array $chapters): array
    {
        $starts = array_column($chapters, 'start_ms', 'chapter_id');
        $out = [];
        foreach ($packets as $p) {
            if (!isset($starts[$p['key']])) {
                continue;
            }
            $sources = [];
            foreach ($p['sources'] as $i => $s) {
                $url = (string) $s['canonical_url'];
                if (preg_match('#^https?://[^\s"<>]+$#i', $url) !== 1) {
                    continue;
                }
                $sources[] = [
                    'publisher' => (string) $s['publisher'], 'title' => (string) $s['headline'], 'url' => $url,
                    'published' => (string) ($s['published_at'] ?? ''), 'role' => $i === 0 ? 'primary' : 'corroborating',
                ];
            }
            $out[] = [
                'key' => (string) $p['key'], 'story_id' => $p['story_id'], 'title' => (string) $p['headline'], 'summary' => (string) $p['synopsis'],
                'classification' => (string) $p['classification'], 'start_ms' => $starts[$p['key']], 'sources' => $sources,
                'claims' => array_map(static fn (array $c): array => ['claim_id' => $c['claim_id'], 'text' => $c['assertion'], 'classification' => $c['classification']], $p['claims']),
            ];
        }
        return $out;
    }

    public static function notesHtml(array $package): string
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<p>' . $e($package['summary']) . '</p><ul>';
        foreach ($package['stories'] as $s) {
            $links = array_map(static fn (array $src): string => '<a href="' . $e($src['url']) . '">' . $e($src['publisher']) . '</a>', $s['sources']);
            $html .= '<li>' . self::clock($s['start_ms']) . ' ' . $e($s['title']) . ($links !== [] ? ' (' . implode(', ', $links) . ')' : '') . '</li>';
        }
        $html .= '</ul>';
        foreach ($package['disclosures'] as $d) {
            $html .= '<p>' . $e($d) . '</p>';
        }
        return $html;
    }

    public static function clock(int $ms): string
    {
        $s = intdiv(max(0, $ms), 1000);
        return $s >= 3600 ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60) : sprintf('%d:%02d', intdiv($s, 60), $s % 60);
    }

    private static function stamp(int $ms): string
    {
        return sprintf('%02d:%02d:%02d.%03d', intdiv($ms, 3_600_000), intdiv($ms % 3_600_000, 60_000), intdiv($ms % 60_000, 1000), $ms % 1000);
    }

    public static function json(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
    }
}
