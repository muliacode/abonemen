<?php

namespace App\Enums;

/**
 * How a number is written: which mark separates the decimals and which one groups the thousands.
 */
enum NumberFormat: string
{
    case CommaThenPoint = 'comma-point';
    case PointThenComma = 'point-comma';
    case SpaceThenComma = 'space-comma';

    /**
     * Get the format a language writes numbers in, which is what a User who never chose gets.
     */
    public static function forLanguage(string $locale): self
    {
        return match ($locale) {
            'nl', 'de', 'id' => self::PointThenComma,
            'fr' => self::SpaceThenComma,
            default => self::CommaThenPoint,
        };
    }

    /**
     * Get the mark between the whole part and the decimals.
     */
    public function decimalSeparator(): string
    {
        return match ($this) {
            self::CommaThenPoint => '.',
            self::PointThenComma, self::SpaceThenComma => ',',
        };
    }

    /**
     * Get the mark between groups of three digits. The space does not break across lines.
     */
    public function groupSeparator(): string
    {
        return match ($this) {
            self::CommaThenPoint => ',',
            self::PointThenComma => '.',
            self::SpaceThenComma => "\u{202F}",
        };
    }
}
