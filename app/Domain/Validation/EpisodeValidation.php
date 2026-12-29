<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Validation;

use MorningBrief\Domain\Artwork\EpisodeCover;
use MorningBrief\Domain\Audio\Id3;
use MorningBrief\Domain\Audio\Mp3;
use MorningBrief\Domain\Package\EpisodePackage;
use MorningBrief\Domain\Package\PodcastFeed;
use MorningBrief\Domain\Pipeline\FeedMode;

/** Checks a finished live episode before it can be published. */
final class EpisodeValidation
{
    public const LUFS_TOLERANCE = 1.5;

    /**
     * @param array<string, ?string> $files
     * @return list<array{key:string,label:string,severity:string,passed:bool,detail:string}>
     */
    public static function checks(array $p, array $files, string $feed, string $base): array
    {
        $checks = [];
        $add = static function (string $key, string $label, callable $run, string $severity = 'error') use (&$checks): void {
            try {
                $checks[] = ['key' => $key, 'label' => $label, 'severity' => $severity, 'passed' => true, 'detail' => (string) $run()];
            } catch (\UnexpectedValueException $e) {
                $checks[] = ['key' => $key, 'label' => $label, 'severity' => $severity, 'passed' => false, 'detail' => $e->getMessage()];
            }
        };
        $need = static function (bool $ok, string $why): void {
            if (!$ok) {
                throw new \UnexpectedValueException($why);
            }
        };
        $file = static function (string $name) use ($files, $need): string {
            $need(is_string($files[$name] ?? null) && $files[$name] !== '', 'The ' . $name . ' file is missing or damaged.');
            return $files[$name];
        };

        $add('files', 'Every packaged file is present and matches its checksum', static function () use ($p, $file, $need): string {
            foreach ($p['files'] as $name => $f) {
                $need(hash('sha256', $file($name)) === $f['sha256'], 'The ' . $name . ' file has changed.');
            }
            return count($p['files']) . ' files verified.';
        });

        $add('audio', 'Audio is a complete MP3 of the expected length', static function () use ($p, $file, $need): string {
            $mp3 = Mp3::parse($file('audio'));
            $need(abs($mp3['duration_ms'] - $p['duration_ms']) <= 100, 'The audio length does not match the package.');
            $need(abs($mp3['duration_ms'] - $p['audio']['source_ms']) <= 1000, 'The finished audio length differs from the review mix.');
            if ($p['audio']['mastered']) {
                $need($mp3['channels'] === 1 && $mp3['bitrate'] === 96 && $mp3['cbr'], 'The mastered audio is not mono 96 kbps CBR.');
            }
            return ($mp3['channels'] === 1 ? 'Mono' : 'Stereo') . ', 44.1 kHz, ' . $mp3['bitrate'] . ' kbps' . ($mp3['cbr'] ? ' CBR' : ' VBR') . ', ' . EpisodePackage::clock($mp3['duration_ms']) . '.';
        });

        if ($p['audio']['mastered']) {
            $add('loudness', 'Loudness and true peak meet the targets', static function () use ($p, $need): string {
                $a = $p['audio'];
                $need(isset($a['lufs'], $a['true_peak']), 'Loudness was not measured.');
                $need(abs($a['lufs'] + 19) <= self::LUFS_TOLERANCE, 'Loudness is ' . $a['lufs'] . ' LUFS, outside the −19 LUFS target.');
                $need($a['true_peak'] <= -1.0, 'True peak is ' . $a['true_peak'] . ' dBTP, above −1 dBTP.');
                return $a['lufs'] . ' LUFS integrated, ' . $a['true_peak'] . ' dBTP true peak.';
            });
            $add('silence', 'No long silences', static function () use ($p, $need): string {
                $s = (float) ($p['audio']['silence_seconds'] ?? 0);
                $need($s <= 10, 'The audio contains ' . $s . ' seconds of long silence.');
                return $s > 0 ? $s . ' seconds of silence.' : 'None found.';
            });
        } else {
            $add('loudness', 'Audio mastering', static function (): string {
                throw new \UnexpectedValueException('Unmastered review audio, chosen by the owner. Loudness was not normalised.');
            }, 'warning');
        }

        $add('duration', 'Programme length', static function () use ($p, $need): string {
            $need($p['duration_ms'] <= $p['max_minutes'] * 60_000 * 1.25, 'The episode is much longer than the maximum programme length.');
            return EpisodePackage::clock($p['duration_ms']) . ' of a ' . $p['max_minutes'] . '-minute maximum.';
        });
        if ($p['duration_ms'] < ($p['min_minutes'] ?? 0) * 60_000) {
            $add('short', 'Minimum programme length', static function () use ($p): string {
                throw new \UnexpectedValueException('Shorter than the ' . $p['min_minutes'] . '-minute minimum.');
            }, 'warning');
        }

        $add('artwork', 'Cover art is a valid square podcast image', static function () use ($p, $file, $need): string {
            $info = EpisodeCover::inspect($file('cover'));
            $need($info !== null && $info['width'] === $info['height'] && $info['width'] >= 1400 && $info['width'] <= 3000, 'The cover is not a square image between 1400 and 3000 pixels.');
            $need($info['mime'] === $p['artwork']['mime'], 'The cover type does not match.');
            $need($info['mime'] !== 'image/jpeg' || $info['channels'] === 3, 'The cover is not RGB.');
            foreach (['cover_1200' => 1200, 'cover_600' => 600] as $name => $side) {
                $t = EpisodeCover::inspect($file($name));
                $need($t !== null && $t['width'] === $side && $t['height'] === $side, 'The ' . $side . ' pixel thumbnail is invalid.');
            }
            if (EpisodeCover::available()) {
                $need(@imagecreatefromstring($file('cover_600')) !== false, 'The cover thumbnail cannot be decoded.');
            }
            return $info['width'] . '×' . $info['height'] . ' ' . ($info['mime'] === 'image/jpeg' ? 'JPEG' : 'PNG') . ' with 1200 and 600 pixel thumbnails.';
        });
        if ($p['artwork']['fallback']) {
            $add('artwork_fallback', 'Generated cover art', static function () use ($p): string {
                throw new \UnexpectedValueException('Branded fallback cover used. ' . ($p['artwork']['reason'] ?? ''));
            }, 'warning');
        }

        $add('chapters', 'Chapters are ordered and inside the audio', static function () use ($p, $file, $need): string {
            $chapters = $p['chapters'];
            $need($chapters !== [] && $chapters[0]['start_ms'] === 0, 'The first chapter does not start at zero.');
            $prev = -1;
            foreach ($chapters as $c) {
                $need($c['start_ms'] > $prev && $c['end_ms'] > $c['start_ms'] && $c['end_ms'] <= $p['duration_ms'], 'Chapter "' . $c['title'] . '" has invalid timing.');
                $prev = $c['start_ms'];
            }
            $json = json_decode($file('chapters'), true);
            $need(is_array($json['chapters'] ?? null) && count($json['chapters']) === count($chapters), 'The chapters file does not match.');
            $keys = array_column($chapters, 'chapter_id');
            foreach ($p['stories'] as $s) {
                $need(in_array($s['key'], $keys, true), 'A story has no chapter.');
            }
            return count($chapters) . ' chapters.';
        });

        $add('tags', 'MP3 tags and embedded chapters', static function () use ($p, $file, $need): string {
            $tags = Id3::read($file('audio'));
            $need(($tags['frames']['TIT2'] ?? '') === $p['title'] && isset($tags['frames']['TALB'], $tags['frames']['TDRC']), 'The MP3 tags are missing.');
            $need($tags['cover'], 'The MP3 has no embedded cover.');
            $need(array_column($tags['chapters'], 'start_ms') === array_column($p['chapters'], 'start_ms'), 'The embedded chapters do not match.');
            return 'Title, show, date, cover and ' . count($tags['chapters']) . ' chapters embedded.';
        });

        $add('transcript', 'Transcript matches the spoken script', static function () use ($p, $file, $need): string {
            $lines = $p['transcript'];
            $need($lines !== [] && count($lines) === $p['segment_count'], 'The transcript is missing lines.');
            $text = $file('transcript');
            $prev = 0;
            foreach ($lines as $l) {
                $need($l['start_ms'] >= $prev && $l['end_ms'] > $l['start_ms'] && $l['end_ms'] <= $p['duration_ms'] + 1000, 'A transcript line has invalid timing.');
                $need(str_contains($text, $l['text']), 'The transcript file is missing a line.');
                $prev = $l['end_ms'];
            }
            $vtt = $file('vtt');
            $need(str_starts_with($vtt, 'WEBVTT') && substr_count($vtt, ' --> ') === count($lines), 'The captions file does not match.');
            return count($lines) . ' lines with captions.';
        });

        $add('sources', 'Every story cites real sources', static function () use ($p, $need): string {
            $need($p['stories'] !== [], 'The episode has no stories.');
            foreach ($p['stories'] as $s) {
                $need($s['sources'] !== [], '"' . $s['title'] . '" has no sources.');
                foreach ($s['sources'] as $src) {
                    $need(!FeedMode::isFixtureHost($src['url']), 'A source is test material.');
                }
            }
            return count($p['stories']) . ' items with sources.';
        });

        $add('feed', 'Candidate podcast feed is valid', static function () use ($feed, $base, $p, $need): string {
            $problems = PodcastFeed::problems($feed, $base);
            $need($problems === [], $problems[0] ?? '');
            $need(str_contains($feed, '>' . $p['guid'] . '</guid>'), 'The episode is missing from the candidate feed.');
            return 'RSS 2.0 with Apple Podcasts fields.';
        });

        return $checks;
    }

    public static function passed(array $checks): bool
    {
        if ($checks === []) {
            return false;
        }
        foreach ($checks as $c) {
            if (!$c['passed'] && $c['severity'] === 'error') {
                return false;
            }
        }
        return true;
    }
}
