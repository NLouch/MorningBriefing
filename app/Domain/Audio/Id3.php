<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Audio;

/** Writes and reads an ID3v2.4 tag with title, show, date, cover and chapter frames. */
final class Id3
{
    /**
     * @param array{title:string,show:string,artist:string,date:string,comment:string} $meta
     * @param list<array{title:string,start_ms:int,end_ms:int}> $chapters
     */
    public static function tag(array $meta, array $chapters, ?string $cover, string $coverMime = 'image/jpeg'): string
    {
        $frames = self::text('TIT2', $meta['title'])
            . self::text('TALB', $meta['show'])
            . self::text('TPE1', $meta['artist'])
            . self::text('TPE2', $meta['show'])
            . self::text('TDRC', $meta['date'])
            . self::text('TCON', 'Podcast')
            . self::frame('COMM', "\x03eng\x00" . self::clean($meta['comment']));
        $ids = [];
        $chaps = '';
        foreach (array_slice($chapters, 0, 255) as $i => $chapter) {
            $id = 'chp' . $i;
            $ids[] = $id . "\0";
            $chaps .= self::frame('CHAP', $id . "\0" . pack('NNNN', $chapter['start_ms'], $chapter['end_ms'], 0xFFFFFFFF, 0xFFFFFFFF) . self::text('TIT2', $chapter['title']));
        }
        if ($ids !== []) {
            $frames .= self::frame('CTOC', "toc\0\x03" . chr(count($ids)) . implode('', $ids)) . $chaps;
        }
        if ($cover !== null) {
            $frames .= self::frame('APIC', "\x03" . $coverMime . "\0\x03\x00" . $cover);
        }
        return "ID3\x04\x00\x00" . self::syncsafe(strlen($frames)) . $frames;
    }

    /** @return array{frames:array<string,string>,chapters:list<array{title:string,start_ms:int,end_ms:int}>,cover:bool} */
    public static function read(string $bytes): array
    {
        $out = ['frames' => [], 'chapters' => [], 'cover' => false];
        if (strlen($bytes) < 10 || !str_starts_with($bytes, "ID3\x04")) {
            return $out;
        }
        foreach (self::frames(substr($bytes, 10, self::unsyncsafe(substr($bytes, 6, 4)))) as [$id, $body]) {
            if ($id === 'APIC') {
                $out['cover'] = true;
            } elseif ($id === 'CHAP') {
                $end = strpos($body, "\0");
                if ($end === false || strlen($body) < $end + 17) {
                    continue;
                }
                [, $start, $stop] = unpack('N2', substr($body, $end + 1, 8));
                $title = '';
                foreach (self::frames(substr($body, $end + 17)) as [$sub, $value]) {
                    if ($sub === 'TIT2') {
                        $title = substr($value, 1);
                    }
                }
                $out['chapters'][] = ['title' => $title, 'start_ms' => $start, 'end_ms' => $stop];
            } elseif ($id[0] === 'T') {
                $out['frames'][$id] = substr($body, 1);
            }
        }
        return $out;
    }

    /** @return list<array{string,string}> */
    private static function frames(string $data): array
    {
        $list = [];
        $pos = 0;
        while ($pos + 10 <= strlen($data)) {
            $id = substr($data, $pos, 4);
            $size = self::unsyncsafe(substr($data, $pos + 4, 4));
            if (preg_match('/^[A-Z0-9]{4}$/', $id) !== 1 || $pos + 10 + $size > strlen($data)) {
                break;
            }
            $list[] = [$id, substr($data, $pos + 10, $size)];
            $pos += 10 + $size;
        }
        return $list;
    }

    private static function text(string $id, string $value): string
    {
        return self::frame($id, "\x03" . self::clean($value));
    }

    private static function clean(string $value): string
    {
        return str_replace("\0", '', mb_scrub($value, 'UTF-8'));
    }

    private static function frame(string $id, string $body): string
    {
        return $id . self::syncsafe(strlen($body)) . "\0\0" . $body;
    }

    private static function syncsafe(int $n): string
    {
        return chr(($n >> 21) & 0x7f) . chr(($n >> 14) & 0x7f) . chr(($n >> 7) & 0x7f) . chr($n & 0x7f);
    }

    private static function unsyncsafe(string $b): int
    {
        return ((ord($b[0]) & 0x7f) << 21) | ((ord($b[1]) & 0x7f) << 14) | ((ord($b[2]) & 0x7f) << 7) | (ord($b[3]) & 0x7f);
    }
}
