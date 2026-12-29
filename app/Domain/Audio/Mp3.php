<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Audio;

/** Reads and joins MPEG-1 Layer III streams frame by frame without decoding them. */
final class Mp3
{
    public const SAMPLE_RATE = 44100;
    public const SAMPLES_PER_FRAME = 1152;
    private const BITRATES = [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320];

    /**
     * Strips tags and metadata frames and checks that the bytes are a complete 44.1 kHz MP3 stream.
     *
     * @return array{frames:string,count:int,channels:int,bitrate:int,duration_ms:int,header:string,cbr:bool}
     * @throws \UnexpectedValueException
     */
    public static function parse(string $bytes): array
    {
        $length = strlen($bytes);
        $pos = 0;
        if (str_starts_with($bytes, 'ID3') && $length > 10) {
            $size = ((ord($bytes[6]) & 0x7f) << 21) | ((ord($bytes[7]) & 0x7f) << 14) | ((ord($bytes[8]) & 0x7f) << 7) | (ord($bytes[9]) & 0x7f);
            $pos = 10 + $size + ((ord($bytes[5]) & 0x10) ? 10 : 0);
        }
        if ($length - $pos >= 128 && substr($bytes, -128, 3) === 'TAG') {
            $length -= 128;
        }
        $start = null;
        $count = 0;
        $channels = 0;
        $bitrate = 0;
        $header = '';
        $sound = false;
        $cbr = true;
        while ($pos < $length) {
            if ($length - $pos < 4) {
                self::bad();
            }
            $h = unpack('N', substr($bytes, $pos, 4))[1];
            $index = ($h >> 12) & 0xf;
            if (($h >> 21) !== 0x7ff || (($h >> 19) & 3) !== 3 || (($h >> 17) & 3) !== 1
                || $index === 0 || $index === 15 || (($h >> 10) & 3) !== 0) {
                self::bad();
            }
            $rate = self::BITRATES[$index];
            $size = intdiv(144000 * $rate, self::SAMPLE_RATE) + (($h >> 9) & 1);
            if ($pos + $size > $length) {
                self::bad();
            }
            $mode = (($h >> 6) & 3) === 3 ? 1 : 2;
            $side = $mode === 1 ? 17 : 32;
            $tag = substr($bytes, $pos + 4 + $side, 4);
            if ($count === 0 && $start === null && ($tag === 'Xing' || $tag === 'Info' || substr($bytes, $pos + 36, 4) === 'VBRI')) {
                $pos += $size;
                continue;
            }
            if ($start === null) {
                $start = $pos;
                $channels = $mode;
                $bitrate = $rate;
                $header = substr($bytes, $pos, 4);
            } elseif ($mode !== $channels) {
                self::bad();
            } elseif ($rate !== $bitrate) {
                $cbr = false;
            }
            if (!$sound && trim(substr($bytes, $pos + 4, $side), "\0") !== '') {
                $sound = true;
            }
            $count++;
            $pos += $size;
        }
        if ($start === null || $count < 2 || !$sound) {
            self::bad();
        }
        return [
            'frames' => substr($bytes, $start, $length - $start),
            'count' => $count,
            'channels' => $channels,
            'bitrate' => $bitrate,
            'duration_ms' => self::ms($count),
            'header' => $header,
            'cbr' => $cbr,
        ];
    }

    private static function bad(): never
    {
        throw new \UnexpectedValueException('The audio was not a complete 44.1 kHz MP3 stream.');
    }

    public static function ms(int $frames): int
    {
        return (int) round($frames * self::SAMPLES_PER_FRAME * 1000 / self::SAMPLE_RATE);
    }

    /** One silent frame with the same bitrate and channel layout as the given header. */
    public static function silence(string $header): string
    {
        $h = unpack('N', $header)[1];
        $h = ($h | (1 << 16)) & ~(1 << 9);
        $rate = self::BITRATES[($h >> 12) & 0xf];
        $size = intdiv(144000 * $rate, self::SAMPLE_RATE);
        return pack('N', $h) . str_repeat("\0", $size - 4);
    }

    /**
     * Joins parsed clips in order with a silent gap between them.
     *
     * @param list<array{frames:string,count:int,channels:int,bitrate:int,duration_ms:int,header:string}> $clips
     * @return array{bytes:string,duration_ms:int,offsets:list<array{0:int,1:int}>}
     */
    public static function join(array $clips, int $gapMs): array
    {
        if ($clips === []) {
            throw new \UnexpectedValueException('There are no clips to join.');
        }
        $first = $clips[0];
        $gapFrames = max(0, (int) round($gapMs * self::SAMPLE_RATE / 1000 / self::SAMPLES_PER_FRAME));
        $gap = str_repeat(self::silence($first['header']), $gapFrames);
        $out = '';
        $at = 0;
        $offsets = [];
        foreach ($clips as $i => $clip) {
            if ($clip['channels'] !== $first['channels']) {
                throw new \UnexpectedValueException('The clips use different channel layouts.');
            }
            if ($i > 0) {
                $out .= $gap;
                $at += $gapFrames;
            }
            $offsets[] = [self::ms($at), self::ms($at + $clip['count'])];
            $out .= $clip['frames'];
            $at += $clip['count'];
        }
        return ['bytes' => $out, 'duration_ms' => self::ms($at), 'offsets' => $offsets];
    }
}
