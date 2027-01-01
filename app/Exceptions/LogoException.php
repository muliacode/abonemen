<?php

namespace App\Exceptions;

use App\Support\Logos\LogoImage;
use RuntimeException;

/**
 * Raised when a picture cannot become a logo. The message is plain words for the person who chose it.
 */
final class LogoException extends RuntimeException
{
    public static function tooLarge(): self
    {
        return new self(__('That picture is too large. A logo can be up to :size KB.', ['size' => LogoImage::MAX_BYTES / 1024]));
    }

    public static function unsupported(): self
    {
        return new self(__('Choose a PNG, JPEG or WebP picture.'));
    }

    public static function tooManyPixels(): self
    {
        return new self(__('That picture is too big. Choose one up to :pixels pixels wide and high.', ['pixels' => LogoImage::MAX_SIDE]));
    }

    public static function unreadable(): self
    {
        return new self(__('That picture could not be read. Try another one.'));
    }
}
