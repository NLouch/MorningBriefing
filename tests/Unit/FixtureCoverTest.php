<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Unit;

use MorningBrief\Domain\Artwork\FixtureCover;
use PHPUnit\Framework\TestCase;

final class FixtureCoverTest extends TestCase
{
    public function testRendersADeterministicLabelledSquarePng(): void
    {
        $inputs = FixtureCover::inputs(['wordmark' => 'The Morning Brief', 'canvas' => '#101922', 'accent' => '#1CB9A5'], '2026-12-29');
        $this->assertSame('THE MORNING BRIEF', $inputs['wordmark']);
        $this->assertSame('29 DEC 2026', $inputs['date']);

        $png = FixtureCover::png($inputs);
        $this->assertSame($png, FixtureCover::png($inputs));
        $this->assertLessThan(64 * 1024, strlen($png));

        $size = getimagesizefromstring($png);
        $this->assertNotFalse($size);
        $this->assertSame('image/png', $size['mime']);
        $this->assertSame(FixtureCover::SIZE, $size[0]);
        $this->assertSame(FixtureCover::SIZE, $size[1]);

        $chunks = $this->chunks($png);
        $this->assertSame(['IHDR', 'PLTE', 'tEXt', 'IDAT', 'IEND'], array_keys($chunks));
        $this->assertStringContainsString('Fixture test material', $chunks['tEXt']);
        $this->assertStringContainsString('29 DEC 2026', $chunks['tEXt']);
        $this->assertSame("\x10\x19\x22", substr($chunks['PLTE'], 0, 3));
        $this->assertStringContainsString("\x1c\xb9\xa5", $chunks['PLTE']);

        $pixels = gzuncompress($chunks['IDAT']);
        $this->assertIsString($pixels);
        $this->assertSame(FixtureCover::SIZE * (FixtureCover::SIZE + 1), strlen($pixels));
    }

    public function testUsesBrandingAndEditionDate(): void
    {
        $base = FixtureCover::png(FixtureCover::inputs([], '2026-12-29'));
        $other = FixtureCover::png(FixtureCover::inputs(['name' => 'Nik’s News', 'accent' => '#ff3366'], '2026-12-29'));
        $later = FixtureCover::png(FixtureCover::inputs([], '2026-12-30'));

        $this->assertStringContainsString("NIK'S NEWS", $other);
        $this->assertStringContainsString("\xff\x33\x66", $this->chunks($other)['PLTE']);
        $this->assertNotSame($this->chunks($base)['IDAT'], $this->chunks($later)['IDAT']);
    }

    public function testFallsBackFromInvalidInputs(): void
    {
        $inputs = FixtureCover::inputs(['wordmark' => ['x'], 'name' => '✓✓', 'canvas' => 'red', 'accent' => 7], '2026-01-05');
        $this->assertSame(['wordmark' => 'THE MORNING BRIEF', 'date' => '5 JAN 2026', 'canvas' => '#101922', 'accent' => '#1CB9A5'], $inputs);

        $long = FixtureCover::inputs(['wordmark' => str_repeat('Programme ', 10)], '2026-01-05');
        $this->assertNotFalse(getimagesizefromstring(FixtureCover::png($long)));

        $this->expectException(\InvalidArgumentException::class);
        FixtureCover::inputs([], '');
    }

    /** @return array<string, string> */
    private function chunks(string $png): array
    {
        $this->assertSame("\x89PNG\r\n\x1a\n", substr($png, 0, 8));
        $offset = 8;
        $chunks = [];
        while ($offset < strlen($png)) {
            $length = unpack('N', substr($png, $offset, 4))[1];
            $type = substr($png, $offset + 4, 4);
            $data = substr($png, $offset + 8, $length);
            $crc = unpack('N', substr($png, $offset + 8 + $length, 4))[1];
            $this->assertSame(crc32($type . $data), $crc);
            $chunks[$type] = $data;
            $offset += 12 + $length;
        }
        return $chunks;
    }
}
