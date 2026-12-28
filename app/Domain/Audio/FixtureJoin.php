<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Audio;

final class FixtureJoin
{
    /**
     * @param list<string> $wavs
     */
    public static function concat(array $wavs, int $gapMs = 350): string
    {
        if ($wavs === []) {
            throw new \InvalidArgumentException('No fixture clips were available to join.');
        }
        $rate = null;
        $pcm = '';
        foreach ($wavs as $index => $wav) {
            $parsed = self::pcm($wav);
            if ($rate === null) {
                $rate = $parsed['rate'];
            } elseif ($rate !== $parsed['rate']) {
                throw new \RuntimeException('Fixture clips use different sample rates.');
            }
            if ($index > 0 && $gapMs > 0) {
                $pcm .= str_repeat("\0\0", (int) max(0, round($rate * $gapMs / 1000)));
            }
            $pcm .= $parsed['pcm'];
        }
        $dataSize = strlen($pcm);
        $header = 'RIFF' . pack('V', 36 + $dataSize) . 'WAVE'
            . 'fmt ' . pack('V', 16) . pack('v', 1) . pack('v', 1)
            . pack('V', $rate) . pack('V', $rate * 2) . pack('v', 2) . pack('v', 16)
            . 'data' . pack('V', $dataSize);
        return $header . $pcm;
    }

    public static function durationMs(string $wav): int
    {
        $parsed = self::pcm($wav);
        $samples = intdiv(strlen($parsed['pcm']), 2);
        return (int) round($samples * 1000 / $parsed['rate']);
    }

    /** @return array{rate:int,pcm:string} */
    private static function pcm(string $wav): array
    {
        if (strlen($wav) < 44 || substr($wav, 0, 4) !== 'RIFF' || substr($wav, 8, 4) !== 'WAVE') {
            throw new \RuntimeException('Fixture clip is not a WAV file.');
        }
        $rate = unpack('V', substr($wav, 24, 4))[1];
        $channels = unpack('v', substr($wav, 22, 2))[1];
        $bits = unpack('v', substr($wav, 34, 2))[1];
        if ($channels !== 1 || $bits !== 16 || $rate < 8000) {
            throw new \RuntimeException('Fixture clip format is not the expected mono WAV.');
        }
        $offset = 12;
        $length = strlen($wav);
        while ($offset + 8 <= $length) {
            $chunk = substr($wav, $offset, 4);
            $size = unpack('V', substr($wav, $offset + 4, 4))[1];
            $offset += 8;
            if ($chunk === 'data') {
                return ['rate' => $rate, 'pcm' => substr($wav, $offset, $size)];
            }
            $offset += $size + ($size % 2);
        }
        throw new \RuntimeException('Fixture clip has no audio data.');
    }
}
