<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Unit;

use MorningBrief\Domain\Audio\FixtureTone;
use PHPUnit\Framework\TestCase;

final class FixtureToneTest extends TestCase
{
    public function testWritesAPlayableWavTone(): void
    {
        $wav = FixtureTone::wav(1200, 440);
        $this->assertSame('RIFF', substr($wav, 0, 4));
        $this->assertSame('WAVE', substr($wav, 8, 4));
        $this->assertSame('fmt ', substr($wav, 12, 4));
        $this->assertSame('data', substr($wav, 36, 4));
        $dataSize = unpack('V', substr($wav, 40, 4))[1];
        $this->assertSame(strlen($wav) - 44, $dataSize);
        $this->assertGreaterThan(1000, $dataSize);
        $this->assertNotSame($wav, FixtureTone::wav(1200, 587));
    }
}
