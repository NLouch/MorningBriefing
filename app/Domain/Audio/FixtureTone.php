<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Audio;

final class FixtureTone
{
    public const SAMPLE_RATE = 22050;
    public const DURATION_MS = 1200;

    public static function frequencyFor(string $speaker): int
    {
        return $speaker === 'B' ? 587 : 440;
    }

    public static function wav(int $durationMs, int $frequencyHz, int $sampleRate = self::SAMPLE_RATE): string
    {
        $durationMs = max(200, $durationMs);
        $frequencyHz = max(80, min(2000, $frequencyHz));
        $sampleRate = max(8000, $sampleRate);
        $samples = (int) max(1, round($sampleRate * $durationMs / 1000));
        $fade = max(1, (int) round($sampleRate * 0.02));
        $data = '';
        for ($i = 0; $i < $samples; $i++) {
            $envelope = min(1.0, $i / $fade, ($samples - 1 - $i) / $fade);
            $value = (int) round(sin(2 * M_PI * $frequencyHz * ($i / $sampleRate)) * 32767 * 0.22 * max(0.0, $envelope));
            $data .= self::littleEndianSample($value);
        }
        $dataSize = strlen($data);
        $header = 'RIFF' . pack('V', 36 + $dataSize) . 'WAVE'
            . 'fmt ' . pack('V', 16) . pack('v', 1) . pack('v', 1)
            . pack('V', $sampleRate) . pack('V', $sampleRate * 2) . pack('v', 2) . pack('v', 16)
            . 'data' . pack('V', $dataSize);
        return $header . $data;
    }

    private static function littleEndianSample(int $value): string
    {
        $value = max(-32767, min(32767, $value));
        if ($value < 0) {
            $value += 65536;
        }
        return pack('v', $value);
    }
}
