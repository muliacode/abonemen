<?php

namespace App\Support;

use App\ValueObjects\Formats;

/**
 * Sizes that the Instance Admin sees, kept coarse on purpose (ADR 0027): a Household's exact size would say roughly how
 * many Subscriptions it holds. Below 100 KB nothing is told but that it is small, and above it only two significant figures.
 */
final class ByteSize
{
    /** A size under this is reported as 0: "under 100 KB". */
    public const FLOOR = 100 * 1024;

    /**
     * Round a size coarsely: 0 below the floor, else to two significant figures.
     */
    public static function coarse(int $bytes): int
    {
        if ($bytes < self::FLOOR) {
            return 0;
        }

        $step = 10 ** (strlen((string) $bytes) - 2);
        $rounded = (int) (round($bytes / $step) * $step);

        // Rounding can land a little under the floor: that is still "under", so the label and the figure agree.
        return $rounded < self::FLOOR ? 0 : $rounded;
    }

    /**
     * Write a coarse size, or say that this kind of database does not tell it.
     */
    public static function labelOrUnavailable(?int $bytes, Formats $formats): string
    {
        return $bytes === null ? __('Not available') : self::label($bytes, $formats);
    }

    /**
     * Write a coarse size in the reader's formats: "Under 100 KB", "480 KB", "2.4 MB".
     */
    public static function label(int $bytes, Formats $formats): string
    {
        if ($bytes < self::FLOOR) {
            return __('Under 100 KB');
        }

        foreach (['KB' => 1024, 'MB' => 1024 ** 2, 'GB' => 1024 ** 3, 'TB' => 1024 ** 4] as $unit => $size) {
            $value = $bytes / $size;

            if ($value < 1000 || $unit === 'TB') {
                return $formats->number($value, $value < 10 ? 1 : 0).' '.$unit;
            }
        }

        return '';
    }
}
