<?php

namespace Tests\Concerns;

use GdImage;

/**
 * Real pictures made on the spot, for tests about logos.
 */
trait MakesPictures
{
    private function canvas(int $width, int $height, int $red = 200, int $green = 30, int $blue = 30, bool $transparent = false): GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, $red, $green, $blue, $transparent ? 127 : 0));

        return $image;
    }

    private function png(int $width = 64, int $height = 64, bool $transparent = false): string
    {
        ob_start();
        imagepng($this->canvas($width, $height, transparent: $transparent));

        return (string) ob_get_clean();
    }

    private function jpeg(int $width = 64, int $height = 64): string
    {
        ob_start();
        imagejpeg($this->canvas($width, $height));

        return (string) ob_get_clean();
    }

    private function webp(int $width = 64, int $height = 64): string
    {
        ob_start();
        imagewebp($this->canvas($width, $height));

        return (string) ob_get_clean();
    }

    /**
     * The size and type of what was made, as getimagesizefromstring reads them.
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private function describe(string $picture): array
    {
        $info = getimagesizefromstring($picture);

        return [$info[0], $info[1], $info[2]];
    }
}
