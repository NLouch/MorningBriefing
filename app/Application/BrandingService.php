<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Artwork\EpisodeCover;

/** Validates and stores the owner's logo. */
final class BrandingService
{
    public const MAX_BYTES = 2_000_000;
    public const KIND = 'brand_logo';

    public function __construct(private readonly SettingsService $settings, private readonly ArtifactStore $artifacts)
    {
    }

    public function logo(): ?array
    {
        $id = (int) (((array) $this->settings->get('programme'))['logo_id'] ?? 0);
        return $id > 0 ? $this->artifacts->find($id, [self::KIND]) : null;
    }

    public function logoBytes(): ?string
    {
        $logo = $this->logo();
        return $logo === null ? null : $this->artifacts->bytes((int) $logo['id'], [self::KIND]);
    }

    /** @throws \InvalidArgumentException */
    public function upload(array $file, int $userId, bool $requireUpload = true): int
    {
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw new \InvalidArgumentException('The logo must be 2 MB or smaller.');
        }
        $tmp = $file['tmp_name'] ?? null;
        if ($error !== UPLOAD_ERR_OK || !is_string($tmp) || !is_file($tmp) || ($requireUpload && !is_uploaded_file($tmp))) {
            throw new \InvalidArgumentException('Choose a logo file to upload.');
        }
        $size = (int) filesize($tmp);
        if ($size === 0 || $size > self::MAX_BYTES) {
            throw new \InvalidArgumentException('The logo must be 2 MB or smaller.');
        }
        $bytes = (string) file_get_contents($tmp);
        $info = EpisodeCover::inspect($bytes);
        if ($info === null) {
            throw new \InvalidArgumentException('Upload a PNG, JPEG or WebP image.');
        }
        if ($info['width'] < 64 || $info['height'] < 64 || $info['width'] > 4000 || $info['height'] > 4000) {
            throw new \InvalidArgumentException('The logo must be between 64 and 4000 pixels on each side.');
        }
        if (EpisodeCover::available()) {
            $img = @imagecreatefromstring($bytes);
            if ($img === false) {
                throw new \InvalidArgumentException('That image could not be read.');
            }
            $scale = min(1, 1200 / max($info['width'], $info['height']));
            $w = max(1, (int) round($info['width'] * $scale));
            $h = max(1, (int) round($info['height'] * $scale));
            $out = imagecreatetruecolor($w, $h);
            imagealphablending($out, false);
            imagesavealpha($out, true);
            imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
            imagecopyresampled($out, $img, 0, 0, 0, 0, $w, $h, $info['width'], $info['height']);
            ob_start();
            imagepng($out);
            $bytes = (string) ob_get_clean();
            imagedestroy($img);
            imagedestroy($out);
            $mime = 'image/png';
            $ext = 'png';
        } else {
            if ($info['mime'] === 'image/webp') {
                throw new \InvalidArgumentException('Upload a PNG or JPEG image.');
            }
            $mime = $info['mime'];
            $ext = $mime === 'image/png' ? 'png' : 'jpg';
            [$w, $h] = [$info['width'], $info['height']];
        }
        $id = $this->artifacts->put(self::KIND, $ext, $mime, $bytes, ['width' => $w, 'height' => $h]);
        $programme = (array) $this->settings->get('programme');
        $programme['logo_id'] = $id;
        $this->settings->put('programme', $programme, $userId);
        return $id;
    }

    public function remove(int $userId): void
    {
        $programme = (array) $this->settings->get('programme');
        unset($programme['logo_id']);
        $this->settings->put('programme', $programme, $userId);
    }
}
