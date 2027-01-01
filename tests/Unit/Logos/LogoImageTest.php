<?php

namespace Tests\Unit\Logos;

use App\Exceptions\LogoException;
use App\Support\Logos\LogoImage;
use Tests\Concerns\MakesPictures;
use Tests\TestCase;

/**
 * A logo is never what was sent: it is a new small PNG drawn from it, and a picture that is not plainly a PNG, JPEG or
 * WebP of a sensible size is refused.
 */
class LogoImageTest extends TestCase
{
    use MakesPictures;

    public function test_a_png_a_jpeg_and_a_webp_each_become_a_128_pixel_square_png(): void
    {
        foreach ([$this->png(), $this->jpeg(300, 300), $this->webp(40, 40)] as $picture) {
            $logo = LogoImage::make($picture);

            $this->assertSame([128, 128, IMAGETYPE_PNG], $this->describe($logo));
        }
    }

    public function test_a_wide_picture_keeps_its_shape_in_the_middle_of_a_transparent_square(): void
    {
        $logo = imagecreatefromstring(LogoImage::make($this->png(256, 64)));

        // The picture is 128 by 32 in the middle; above it and below it the square is see-through.
        $this->assertSame(127, (imagecolorat($logo, 64, 2) >> 24) & 0x7F);
        $this->assertSame(0, (imagecolorat($logo, 64, 64) >> 24) & 0x7F);
        $this->assertSame(127, (imagecolorat($logo, 64, 125) >> 24) & 0x7F);
    }

    public function test_transparency_is_kept(): void
    {
        $logo = imagecreatefromstring(LogoImage::make($this->png(64, 64, transparent: true)));

        $this->assertSame(127, (imagecolorat($logo, 64, 64) >> 24) & 0x7F);
    }

    public function test_nothing_but_the_picture_survives(): void
    {
        $script = '<script>alert(1)</script><?php system("id"); ?>';

        foreach ([
            $this->png().$script,
            $this->jpeg()."\xFF\xFE\x00\x30".$script,
            $this->png().$this->png(),
        ] as $picture) {
            $logo = LogoImage::make($picture);

            $this->assertStringNotContainsString('<script', $logo);
            $this->assertStringNotContainsString('system(', $logo);
            $this->assertSame([128, 128, IMAGETYPE_PNG], $this->describe($logo));
            // A single image: the file ends where the PNG ends.
            $this->assertStringEndsWith("IEND\xAE\x42\x60\x82", $logo);
        }
    }

    public function test_metadata_is_dropped(): void
    {
        $comment = 'secret-gps-position';
        $jpeg = $this->jpeg();
        // A comment segment (COM) right after the start of the image.
        $tagged = substr($jpeg, 0, 2)."\xFF\xFE".pack('n', strlen($comment) + 2).$comment.substr($jpeg, 2);

        $this->assertStringContainsString($comment, $tagged);
        $this->assertStringNotContainsString($comment, LogoImage::make($tagged));
    }

    public function test_svg_is_refused(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>alert(1)</script><rect width="10" height="10"/></svg>';

        $this->expectException(LogoException::class);

        LogoImage::make($svg);
    }

    public function test_other_kinds_of_file_are_refused_whatever_they_claim_to_be(): void
    {
        foreach (['just some text', '<html><body>hello</body></html>', "GIF89a\x01\x00\x01\x00", '%PDF-1.4 fake', random_bytes(200), ''] as $file) {
            try {
                LogoImage::make($file);
                $this->fail('A file that is not a PNG, JPEG or WebP was accepted.');
            } catch (LogoException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_picture_with_too_many_bytes_is_refused(): void
    {
        $this->expectException(LogoException::class);

        LogoImage::make($this->png().str_repeat('0', LogoImage::MAX_BYTES));
    }

    public function test_a_small_file_that_unpacks_to_a_huge_image_is_refused_before_it_is_decoded(): void
    {
        $bomb = $this->png(LogoImage::MAX_SIDE + 1, 8);

        $this->assertLessThan(LogoImage::MAX_BYTES, strlen($bomb));

        $this->expectException(LogoException::class);

        LogoImage::make($bomb);
    }

    public function test_a_header_that_claims_a_huge_image_is_refused_without_decoding_it(): void
    {
        // The header of a 60000 by 60000 PNG: it would need 14 GB. Only the header is read, so this fails fast.
        $png = $this->png(8, 8);
        $forged = substr($png, 0, 16).pack('N', 60000).pack('N', 60000).substr($png, 24);

        $this->expectException(LogoException::class);

        LogoImage::make($forged);
    }

    public function test_a_picture_that_cannot_be_decoded_is_refused(): void
    {
        $png = $this->png();
        $truncated = substr($png, 0, 40);

        $this->expectException(LogoException::class);

        LogoImage::make($truncated);
    }
}
