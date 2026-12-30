<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Unit;

use MorningBrief\Domain\Artwork\EpisodeCover;
use MorningBrief\Infrastructure\Adapters\OpenAiResponses;
use PHPUnit\Framework\TestCase;

final class CoverArtRequestTest extends TestCase
{
    public function testImageRequestUsesSupportedSquareAndMediumQuality(): void
    {
        $payload = OpenAiResponses::imageRequest('gpt-image-2.6-flare', 'A square cover');
        $this->assertSame('816x816', $payload['size']);
        $this->assertSame('medium', $payload['quality']);
        $this->assertSame(OpenAiResponses::IMAGE_SIZE, $payload['size']);
        $this->assertSame(OpenAiResponses::IMAGE_QUALITY, $payload['quality']);
        $this->assertSame('jpeg', $payload['output_format']);
        $this->assertSame(1, $payload['n']);
        $this->assertGreaterThanOrEqual(768, OpenAiResponses::IMAGE_SIDE);
        $this->assertSame(0, OpenAiResponses::IMAGE_SIDE % 16);
        $this->assertGreaterThanOrEqual(655360, OpenAiResponses::IMAGE_SIDE ** 2);
        $this->assertLessThan(655360, 768 * 768);
    }

    public function testComposedCoverFromNewSourceSizeStillValidates(): void
    {
        if (!EpisodeCover::available()) {
            $this->markTestSkipped('GD with FreeType is required to composite cover art.');
        }
        $src = imagecreatetruecolor(OpenAiResponses::IMAGE_SIDE, OpenAiResponses::IMAGE_SIDE);
        imagefilledrectangle($src, 0, 0, OpenAiResponses::IMAGE_SIDE, OpenAiResponses::IMAGE_SIDE, imagecolorallocate($src, 28, 42, 54));
        ob_start();
        imagejpeg($src, null, 85);
        $art = (string) ob_get_clean();
        imagedestroy($src);
        $this->assertTrue(EpisodeCover::usableArtwork($art));
        $info = EpisodeCover::inspect($art);
        $this->assertSame([OpenAiResponses::IMAGE_SIDE, OpenAiResponses::IMAGE_SIDE], [$info['width'], $info['height']]);

        $font = dirname(__DIR__, 2) . '/resources/fonts/PlayfairDisplay-Variable.ttf';
        $cover = EpisodeCover::compose(['name' => 'The Morning Brief', 'wordmark' => 'The Morning Brief'], 'Harbour bridge reopens after repairs', '2026-12-02', $art, null, $font);
        $this->assertSame('image/jpeg', $cover['mime']);
        $this->assertSame(3000, $cover['size']);

        $files = ['cover' => $cover['cover'], 'cover_1200' => $cover['thumb_1200'], 'cover_600' => $cover['thumb_600']];
        foreach (['cover' => 3000, 'cover_1200' => 1200, 'cover_600' => 600] as $name => $side) {
            $seen = EpisodeCover::inspect($files[$name]);
            $this->assertNotNull($seen);
            $this->assertSame([$side, $side, 'image/jpeg'], [$seen['width'], $seen['height'], $seen['mime']]);
        }

        $coverInfo = EpisodeCover::inspect($files['cover']);
        $this->assertNotNull($coverInfo);
        $this->assertSame($coverInfo['width'], $coverInfo['height']);
        $this->assertGreaterThanOrEqual(1400, $coverInfo['width']);
        $this->assertLessThanOrEqual(3000, $coverInfo['width']);
        $this->assertSame(3, $coverInfo['channels']);
        $this->assertNotFalse(@imagecreatefromstring($files['cover_600']));

        $fallback = EpisodeCover::compose(['name' => 'The Morning Brief'], 'Harbour bridge reopens after repairs', '2026-12-02', null, null, $font);
        $this->assertSame(3000, EpisodeCover::inspect($fallback['cover'])['width']);
        $this->assertSame(600, EpisodeCover::inspect($fallback['thumb_600'])['width']);
    }
}
