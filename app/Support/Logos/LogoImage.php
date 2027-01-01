<?php

namespace App\Support\Logos;

use App\Exceptions\LogoException;
use GdImage;

/**
 * Makes a logo out of a picture nobody vouches for: an upload, or what a website answered.
 *
 * The picture is never stored or served as it came. It is checked by what it really is (not by its name or the type it
 * claims), refused when it is large in bytes or in pixels (a small file can unpack to a huge image), decoded, drawn
 * onto a new transparent square and written as a fresh PNG. Everything that was in the original and is not the picture
 * itself, such as metadata, a comment, an appended script or a second image, does not survive. Only PNG, JPEG and WebP
 * are accepted: SVG can carry script and is refused (ADR 0024).
 */
final class LogoImage
{
    /** The most bytes a picture may have, as sent. */
    public const MAX_BYTES = 512 * 1024;

    /** The most pixels a picture may have along one side; with it, the most it can need in memory is about 16 MB. */
    public const MAX_SIDE = 2048;

    /** The side of the square logo that is stored. */
    public const SIZE = 128;

    /**
     * Get the logo's PNG bytes made from a picture.
     *
     * @throws LogoException
     */
    public static function make(string $picture): string
    {
        if (strlen($picture) > self::MAX_BYTES) {
            throw LogoException::tooLarge();
        }

        // Reads only the header, so that a picture that would unpack to gigabytes is refused before it is decoded.
        $info = @getimagesizefromstring($picture);

        if ($info === false || ! in_array($info[2], self::types(), true)) {
            throw LogoException::unsupported();
        }

        [$width, $height] = $info;

        if ($width < 1 || $height < 1 || $width > self::MAX_SIDE || $height > self::MAX_SIDE) {
            throw LogoException::tooManyPixels();
        }

        $source = self::decode($picture);

        try {
            return self::square($source, $width, $height);
        } finally {
            unset($source);
        }
    }

    /**
     * @return list<int>
     */
    private static function types(): array
    {
        $types = [IMAGETYPE_PNG, IMAGETYPE_JPEG];

        // Not every build of GD reads WebP.
        if (function_exists('imagecreatefromwebp')) {
            $types[] = IMAGETYPE_WEBP;
        }

        return $types;
    }

    /**
     * @throws LogoException
     */
    private static function decode(string $picture): GdImage
    {
        // A damaged picture makes GD warn; here that is simply "could not be read".
        set_error_handler(fn () => true);

        try {
            $image = imagecreatefromstring($picture);
        } finally {
            restore_error_handler();
        }

        if (! $image instanceof GdImage) {
            throw LogoException::unreadable();
        }

        return $image;
    }

    /**
     * Draw the picture, as large as it fits, in the middle of a transparent square, and write that as a PNG.
     *
     * @throws LogoException
     */
    private static function square(GdImage $source, int $width, int $height): string
    {
        $side = self::SIZE;
        $scale = min($side / $width, $side / $height);
        $drawnWidth = max(1, (int) round($width * $scale));
        $drawnHeight = max(1, (int) round($height * $scale));

        $canvas = imagecreatetruecolor($side, $side);

        if ($canvas === false) {
            throw LogoException::unreadable();
        }

        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefill($canvas, 0, 0, (int) imagecolorallocatealpha($canvas, 0, 0, 0, 127));

        imagecopyresampled(
            $canvas, $source,
            intdiv($side - $drawnWidth, 2), intdiv($side - $drawnHeight, 2), 0, 0,
            $drawnWidth, $drawnHeight, $width, $height,
        );

        ob_start();
        $written = imagepng($canvas, null, 9);
        $png = (string) ob_get_clean();

        if (! $written || $png === '') {
            throw LogoException::unreadable();
        }

        return $png;
    }
}
