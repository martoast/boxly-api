<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * The copies of a box photo to look at. The original is never touched.
 *
 * Every photo gets a JPEG (display): upright, at most 3000 px and 4.8 MB (WhatsApp takes 5), and without the original's EXIF, which says
 * where it was taken: the customer only ever gets this one. HEIC: only Safari shows it. Production (ubuntu 22.04 + php8.3-imagick from the
 * Dockerfile, checked in that same image 2026-12-29) has ImageMagick 6.9.11 with libheif 1.12 and libde265: it reads HEIC; GD does not.
 * A file it cannot read is kept without copies, or with the JPEG the phone sent along.
 */
class BoxPhotoImages
{
    private const THUMB = 480;
    private const DISPLAY = 3000;
    public const MAX_BYTES = 4_800_000;

    /** What the file really is, by its first bytes (its name and the browser's type are not to be trusted); 'video', or null = not a photo we take. */
    public static function mime(string $file): ?string
    {
        $h = (string) file_get_contents($file, false, null, 0, 64);
        if (str_starts_with($h, "\xFF\xD8\xFF")) return 'image/jpeg';
        if (str_starts_with($h, "\x89PNG\r\n\x1A\n")) return 'image/png';
        if (str_starts_with($h, 'RIFF') && substr($h, 8, 4) === 'WEBP') return 'image/webp';
        if (substr($h, 4, 4) === 'ftyp') {
            $brands = str_split(substr($h, 8, max(0, min(unpack('N', $h)[1], 64) - 8)), 4);
            if (array_intersect($brands, ['heic', 'heix', 'heim', 'heis', 'hevc', 'hevx'])) return 'image/heic';
            if (array_intersect($brands, ['avif', 'avis', 'mif1', 'msf1'])) return null; // a picture, of a kind we do not take

            return 'video';
        }
        if (substr($h, 0, 4) === "\x1A\x45\xDF\xA3") { // webm / mkv
            return 'video';
        }

        return null;
    }

    /**
     * @param string|null $preview a JPEG of the same photo made by the phone: used only when this server cannot read the original
     * @return array{width: ?int, height: ?int, thumb: ?string, display: ?string} thumb and display are JPEG bytes
     */
    public function copies(string $file, string $mime, ?string $preview = null): array
    {
        [$width, $height] = $mime === 'image/heic' ? [null, null] : (@getimagesize($file) ?: [null, null]);
        $out = ['width' => $width, 'height' => $height, 'thumb' => null, 'display' => null];
        $made = $this->draw($file, $mime);
        if (! $made && $preview) {
            $made = $this->draw($preview, 'image/jpeg') ?? (filesize($preview) <= self::MAX_BYTES && ($clean = self::withoutExif(file_get_contents($preview))) ? ['display' => $clean] : null);
            unset($made['width'], $made['height']); // the phone's copy may be smaller than the photo
        }

        return array_merge($out, $made ?? []);
    }

    /** Saves a file of a photo, always private: only the signed links open it. False when it was not saved. */
    public static function put(string $path, $contents, string $mime): bool
    {
        try {
            return (bool) Storage::disk('spaces')->put($path, $contents, ['visibility' => 'private', 'ContentType' => $mime]);
        } catch (\Throwable $e) {
            Log::channel('stderr')->error('box photo: not stored', ['path' => $path, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /** The same JPEG without what it says about where, when and with what it was taken; its colours stay. Null when it cannot be read. */
    public static function withoutExif(string $jpeg): ?string
    {
        $out = substr($jpeg, 0, 2);
        for ($at = 2; $at + 4 <= strlen($jpeg); $at += $size) {
            if ($jpeg[$at] !== "\xFF") return null;
            $kind = ord($jpeg[$at + 1]);
            if ($kind === 0xDA) return $out . substr($jpeg, $at); // the picture itself
            $size = 2 + unpack('n', $jpeg, $at + 2)[1];
            $colours = $kind === 0xEE || ($kind === 0xE2 && substr($jpeg, $at + 4, 12) === "ICC_PROFILE\0");
            if ($colours || ! (($kind >= 0xE1 && $kind <= 0xEF) || $kind === 0xFE)) $out .= substr($jpeg, $at, $size);
        }

        return null;
    }

    private function draw(string $file, string $mime): ?array
    {
        if (! extension_loaded('imagick')) {
            return null;
        }
        try {
            $im = new \Imagick();
            $im->pingImage(($format = substr($mime, 6)) . ":{$file}[0]");
            [$width, $height] = [$im->getImageWidth(), $im->getImageHeight()];
            $im->clear();
            // a very big JPEG is decoded at half its size already: faster, and it still has more than what is kept
            if ($mime === 'image/jpeg' && max($width, $height) >= 2 * self::DISPLAY) $im->setOption('jpeg:size', self::DISPLAY . 'x' . self::DISPLAY);
            $im->readImage("{$format}:{$file}[0]");
            if ($mime === 'image/heic') {
                // libheif already turned it upright; its EXIF still says "rotate", so auto-orient would turn it twice
                $im->setImageOrientation(\Imagick::ORIENTATION_TOPLEFT);
                [$width, $height] = [$im->getImageWidth(), $im->getImageHeight()];
            } else {
                if ($im->getImageOrientation() >= \Imagick::ORIENTATION_LEFTTOP) [$width, $height] = [$height, $width];
                $im->autoOrient();
            }
            $icc = $im->getImageProfiles('icc')['icc'] ?? null; // iPhone colours (Display P3) look dull without it
            $im->stripImage();
            if ($icc) $im->profileImage('icc', $icc);
            $im->setImageBackgroundColor('white');
            $im->setImageAlphaChannel(\Imagick::ALPHACHANNEL_REMOVE);
            $im->setImageFormat('jpeg');
            if (max($im->getImageWidth(), $im->getImageHeight()) > self::DISPLAY) $im->resizeImage(self::DISPLAY, self::DISPLAY, \Imagick::FILTER_TRIANGLE, 1, true);
            foreach ([88, 75, 60, 40] as $quality) {
                $im->setImageCompressionQuality($quality);
                $display = $im->getImageBlob();
                if (strlen($display) <= self::MAX_BYTES) break;
            }
            if (max($im->getImageWidth(), $im->getImageHeight()) > self::THUMB) $im->thumbnailImage(self::THUMB, self::THUMB, true);
            $im->setImageCompressionQuality(80);
            $thumb = $im->getImageBlob();
            $im->clear();

            return ['width' => $width, 'height' => $height, 'thumb' => $thumb, 'display' => $display];
        } catch (\Throwable $e) {
            Log::channel('stderr')->warning('box photo: no copies', ['mime' => $mime, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
