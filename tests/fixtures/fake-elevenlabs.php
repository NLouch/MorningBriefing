<?php

declare(strict_types=1);

/** A short MP3 tone sized to the text, for tests and the local mock endpoint. */
function fake_elevenlabs_audio(string $voice, string $text): string
{
    $tone = (string) file_get_contents(__DIR__ . (crc32($voice) % 2 === 0 ? '/tone-a.mp3' : '/tone-b.mp3'));
    return str_repeat($tone, max(1, min(6, intdiv(mb_strlen($text), 80) + 1)));
}
