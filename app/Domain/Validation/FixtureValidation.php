<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Validation;

use MorningBrief\Domain\Audio\FixtureJoin;
use MorningBrief\Domain\Package\FixturePackage;

final class FixtureValidation
{
    public const VERSION = 'fixture-validate-v1';

    public const MEDIA = [
        'audio' => ['kind' => 'fixture_assembly', 'mime' => 'audio/wav', 'label' => 'Audio file'],
        'artwork' => ['kind' => 'fixture_artwork', 'mime' => 'image/png', 'label' => 'Cover file'],
        'transcript' => ['kind' => 'fixture_transcript', 'mime' => 'text/plain', 'label' => 'Transcript file'],
    ];

    /**
     * Runs every check independently where possible, so one failure does not hide the rest.
     *
     * @param array{
     *   run:string,
     *   local_date:string,
     *   manifest:?array{id:int,sha256:string,bytes:?string},
     *   media:array<string, ?array{id:int,kind:string,mime:string,sha256:string,byte_size:int,bytes:?string}>,
     *   script:list<array{segment_id:string,chapter_id:string,speaker_id:string,text:string,claim_ids:list<string>}>,
     *   script_chapters:list<array<string,mixed>>,
     *   claims:array<string, array{fixture:bool,text:string,sources:list<array{url:string,fixture:bool}>}>
     * } $input
     * @return list<array{key:string,label:string,passed:bool,detail:string}>
     */
    public static function checks(array $input): array
    {
        $manifestFile = $input['manifest'];
        $manifest = null;
        $readable = self::check('manifest', 'Manifest is readable', static function () use ($manifestFile, &$manifest): string {
            if ($manifestFile === null || $manifestFile['bytes'] === null) {
                throw new \RuntimeException('No stored fixture manifest was found.');
            }
            if (!hash_equals($manifestFile['sha256'], hash('sha256', $manifestFile['bytes']))) {
                throw new \RuntimeException('The manifest no longer matches its recorded checksum.');
            }
            $decoded = json_decode($manifestFile['bytes'], true);
            if (!is_array($decoded)) {
                throw new \RuntimeException('The manifest is not valid JSON.');
            }
            $manifest = $decoded;
            return (string) ($decoded['schema'] ?? 'JSON manifest');
        });
        $m = $manifest ?? [];
        $need = static function () use (&$manifest): array {
            if ($manifest === null) {
                throw new \RuntimeException('Not checked because the manifest could not be read.');
            }
            return $manifest;
        };

        $checks = [$readable];
        $checks[] = self::check('manifest_labels', 'Manifest is labelled fixture and not publishable', static function () use ($need, $input): string {
            $m = $need();
            if (($m['schema'] ?? null) !== FixturePackage::VERSION) {
                throw new \RuntimeException('The manifest schema is not the fixture package schema.');
            }
            if (($m['fixture'] ?? null) !== true || ($m['publishable'] ?? null) !== false) {
                throw new \RuntimeException('The manifest must be marked fixture and not publishable.');
            }
            if (($m['run'] ?? null) !== $input['run'] || ($m['local_date'] ?? null) !== $input['local_date']) {
                throw new \RuntimeException('The manifest belongs to another run or edition.');
            }
            return 'Labelled as test material for this run.';
        });

        foreach (self::MEDIA as $key => $expected) {
            $file = $input['media'][$key] ?? null;
            $checks[] = self::check($key . '_file', $expected['label'] . ' exists and matches its checksum', static function () use ($need, $file, $key, $expected): string {
                $m = $need();
                $ref = $m[$key] ?? null;
                if (!is_array($ref) || $file === null || $file['bytes'] === null || $file['bytes'] === '') {
                    throw new \RuntimeException('The file is missing.');
                }
                if (($ref['artifact_id'] ?? null) !== $file['id'] || $file['kind'] !== $expected['kind'] || ($ref['kind'] ?? null) !== $expected['kind']) {
                    throw new \RuntimeException('The manifest does not point at this run\'s fixture file.');
                }
                if ($file['mime'] !== $expected['mime'] || ($ref['mime'] ?? null) !== $expected['mime']) {
                    throw new \RuntimeException('The file type is not ' . $expected['mime'] . '.');
                }
                $actual = hash('sha256', $file['bytes']);
                if (!hash_equals($file['sha256'], $actual) || !hash_equals((string) ($ref['sha256'] ?? ''), $actual)) {
                    throw new \RuntimeException('The checksum does not match.');
                }
                if (($ref['byte_size'] ?? null) !== strlen($file['bytes']) || $file['byte_size'] !== strlen($file['bytes'])) {
                    throw new \RuntimeException('The file size does not match.');
                }
                return strlen($file['bytes']) . ' bytes.';
            });
        }

        $audio = $input['media']['audio']['bytes'] ?? null;
        $cover = $input['media']['artwork']['bytes'] ?? null;
        $text = $input['media']['transcript']['bytes'] ?? null;
        $duration = 0;

        $checks[] = self::check('audio_wav', 'WAV audio is readable and its duration matches', static function () use ($need, $audio, &$duration): string {
            $m = $need();
            $measured = self::wavDuration($audio);
            if (($m['duration_ms'] ?? null) !== $measured || ($m['audio']['duration_ms'] ?? null) !== $measured) {
                throw new \RuntimeException('The measured duration does not match the manifest.');
            }
            $duration = $measured;
            return $measured . ' ms.';
        });

        $checks[] = self::check('artwork_png', 'Cover is a valid PNG', static function () use ($need, $cover): string {
            $m = $need();
            [$width, $height] = self::pngSize($cover);
            if (($m['artwork']['width'] ?? null) !== $width || ($m['artwork']['height'] ?? null) !== $height) {
                throw new \RuntimeException('The image size does not match the manifest.');
            }
            if ($width !== $height) {
                throw new \RuntimeException('The cover is not square.');
            }
            return $width . '×' . $height . ' PNG.';
        });

        $lines = is_array($m['lines'] ?? null) ? array_values($m['lines']) : [];
        $chapters = is_array($m['chapters'] ?? null) ? array_values($m['chapters']) : [];

        $checks[] = self::check('transcript_script', 'Transcript matches the stored script', static function () use ($need, $input, $lines, $text): string {
            $need();
            if ($input['script'] === []) {
                throw new \RuntimeException('No stored script lines were found.');
            }
            if (count($lines) !== count($input['script'])) {
                throw new \RuntimeException('The transcript has a different number of lines from the script.');
            }
            foreach ($input['script'] as $i => $stored) {
                foreach ($stored as $field => $value) {
                    if (!is_array($lines[$i]) || ($lines[$i][$field] ?? null) !== $value) {
                        throw new \RuntimeException('Line ' . ($i + 1) . ' differs from the stored script.');
                    }
                }
                if (!is_int($lines[$i]['start_ms'] ?? null)) {
                    throw new \RuntimeException('Line ' . ($i + 1) . ' has no timing.');
                }
            }
            if ($text !== FixturePackage::transcript($lines, $input['local_date'])) {
                throw new \RuntimeException('The transcript file differs from the manifest lines.');
            }
            return count($lines) . ' lines.';
        });

        $checks[] = self::check('line_timings', 'Line timings are ordered and inside the audio', static function () use ($need, $lines, $duration): string {
            $need();
            if ($duration <= 0) {
                throw new \RuntimeException('Not checked because the audio length is unknown.');
            }
            if ($lines === []) {
                throw new \RuntimeException('There are no timed lines.');
            }
            $previous = 0;
            foreach ($lines as $i => $line) {
                [$start, $end] = self::span($line, 'Line ' . ($i + 1));
                if ($i === 0 && $start !== 0) {
                    throw new \RuntimeException('The first line does not start at 0.');
                }
                if ($start < $previous || $end > $duration) {
                    throw new \RuntimeException('Line ' . ($i + 1) . ' is out of order or outside the audio.');
                }
                $previous = $end;
            }
            if ($previous !== $duration) {
                throw new \RuntimeException('The last line does not end with the audio.');
            }
            return 'All ' . count($lines) . ' lines fit inside ' . $duration . ' ms.';
        });

        $checks[] = self::check('chapter_timings', 'Chapter timings are ordered and inside the audio', static function () use ($need, $input, $lines, $chapters, $duration): string {
            $m = $need();
            if ($duration <= 0) {
                throw new \RuntimeException('Not checked because the audio length is unknown.');
            }
            if (!is_array($m['chapters'] ?? null)) {
                throw new \RuntimeException('The manifest has no chapter list.');
            }
            $known = [];
            foreach ($input['script_chapters'] as $chapter) {
                $id = (string) ($chapter['chapter_id'] ?? '');
                if ($id !== '') {
                    $known[$id] = $chapter;
                }
            }
            $expected = [];
            foreach ($lines as $line) {
                $id = is_array($line) ? (string) ($line['chapter_id'] ?? '') : '';
                if (!isset($known[$id])) {
                    continue;
                }
                if ($expected !== [] && $expected[count($expected) - 1]['id'] === $id) {
                    continue;
                }
                $expected[] = ['id' => $id, 'start' => $expected === [] ? 0 : ($line['start_ms'] ?? null)];
            }
            if (count($expected) !== count($chapters)) {
                throw new \RuntimeException('The chapters do not match the stored script chapters.');
            }
            foreach ($chapters as $i => $chapter) {
                $label = 'Chapter ' . ($i + 1);
                [$start, $end] = self::span($chapter, $label);
                $source = $known[$expected[$i]['id']];
                if (($chapter['chapter_id'] ?? null) !== $expected[$i]['id']
                    || ($chapter['title'] ?? null) !== (string) ($source['title'] ?? $expected[$i]['id'])
                    || ($chapter['story_id'] ?? null) !== ($source['story_id'] ?? null)) {
                    throw new \RuntimeException($label . ' does not match the stored script.');
                }
                $next = $expected[$i + 1]['start'] ?? $duration;
                if ($start !== $expected[$i]['start'] || $end !== $next || $end > $duration) {
                    throw new \RuntimeException($label . ' is out of order or outside the audio.');
                }
            }
            return count($chapters) . ' chapters.';
        });

        $checks[] = self::check('fixture_sources', 'Cited sources come from stored fixture material', static function () use ($need, $input, $lines): string {
            $need();
            $urls = [];
            $count = 0;
            foreach ($lines as $line) {
                $ids = is_array($line) && is_array($line['claim_ids'] ?? null) ? $line['claim_ids'] : [];
                foreach ($ids as $id) {
                    $claim = $input['claims'][(string) $id] ?? null;
                    if ($claim === null || !$claim['fixture'] || $claim['sources'] === []) {
                        throw new \RuntimeException('A line cites a claim that is not stored fixture material for this run.');
                    }
                    if (!str_contains((string) ($line['text'] ?? ''), $claim['text'])) {
                        throw new \RuntimeException('A line does not contain the claim it cites.');
                    }
                    foreach ($claim['sources'] as $source) {
                        if (!$source['fixture']) {
                            throw new \RuntimeException('A cited source is not stored fixture material.');
                        }
                        $urls[$source['url']] = true;
                    }
                    $count++;
                }
            }
            return $count . ' claims from ' . count($urls) . ' stored fixture sources.';
        });

        return $checks;
    }

    public static function wavDuration(?string $bytes): int
    {
        if ($bytes === null || strlen($bytes) <= 44 || unpack('V', substr($bytes, 4, 4))[1] + 8 !== strlen($bytes)) {
            throw new \RuntimeException('The audio is not a complete WAV file.');
        }
        try {
            $ms = FixtureJoin::durationMs($bytes);
        } catch (\Throwable) {
            throw new \RuntimeException('The audio is not a readable fixture WAV.');
        }
        $declared = substr($bytes, 36, 4) === 'data' ? unpack('V', substr($bytes, 40, 4))[1] : -1;
        if ($ms <= 0 || $declared !== strlen($bytes) - 44) {
            throw new \RuntimeException('The audio data is empty or truncated.');
        }
        return $ms;
    }

    /** @return array{int,int} */
    public static function pngSize(?string $bytes): array
    {
        if ($bytes === null || !str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            throw new \RuntimeException('The cover is not a PNG.');
        }
        $length = strlen($bytes);
        $offset = 8;
        $types = [];
        $header = '';
        $data = '';
        while ($offset + 12 <= $length) {
            $size = unpack('N', substr($bytes, $offset, 4))[1];
            $type = substr($bytes, $offset + 4, 4);
            if ($offset + 12 + $size > $length) {
                throw new \RuntimeException('The PNG is truncated.');
            }
            $body = substr($bytes, $offset + 8, $size);
            if (crc32($type . $body) !== unpack('N', substr($bytes, $offset + 8 + $size, 4))[1]) {
                throw new \RuntimeException('The PNG has a damaged chunk.');
            }
            $types[] = $type;
            if ($type === 'IHDR') {
                $header = $body;
            } elseif ($type === 'IDAT') {
                $data .= $body;
            }
            $offset += 12 + $size;
            if ($type === 'IEND') {
                break;
            }
        }
        if (($types[0] ?? '') !== 'IHDR' || strlen($header) !== 13 || end($types) !== 'IEND' || $offset !== $length || $data === '') {
            throw new \RuntimeException('The PNG structure is incomplete.');
        }
        $info = unpack('Nwidth/Nheight/Cdepth/Ccolor/Ccompression/Cfilter/Cinterlace', $header);
        $width = (int) $info['width'];
        $height = (int) $info['height'];
        $channels = [0 => 1, 2 => 3, 3 => 1, 6 => 4][$info['color']] ?? 0;
        if ($width < 1 || $height < 1 || $width > 4096 || $height > 4096 || $channels === 0 || $info['depth'] !== 8 || $info['interlace'] !== 0) {
            throw new \RuntimeException('The PNG format is not a supported fixture format.');
        }
        if ($info['color'] === 3 && !in_array('PLTE', $types, true)) {
            throw new \RuntimeException('The PNG has no colour palette.');
        }
        if (function_exists('gzuncompress')) {
            $expected = $height * (1 + $width * $channels);
            $raw = @gzuncompress($data, $expected + 1);
            if (!is_string($raw) || strlen($raw) !== $expected) {
                throw new \RuntimeException('The PNG image data could not be decoded.');
            }
        }
        return [$width, $height];
    }

    /** @return array{int,int} */
    private static function span(mixed $item, string $label): array
    {
        $start = is_array($item) ? ($item['start_ms'] ?? null) : null;
        $end = is_array($item) ? ($item['end_ms'] ?? null) : null;
        if (!is_int($start) || !is_int($end) || $start < 0 || $end <= $start) {
            throw new \RuntimeException($label . ' has invalid timing.');
        }
        return [$start, $end];
    }

    /** @param callable():string $run @return array{key:string,label:string,passed:bool,detail:string} */
    private static function check(string $key, string $label, callable $run): array
    {
        try {
            return ['key' => $key, 'label' => $label, 'passed' => true, 'detail' => $run()];
        } catch (\RuntimeException $e) {
            return ['key' => $key, 'label' => $label, 'passed' => false, 'detail' => $e->getMessage()];
        } catch (\Throwable) {
            return ['key' => $key, 'label' => $label, 'passed' => false, 'detail' => 'The stored data had an unexpected shape.'];
        }
    }
}
