<?php

namespace App\Enums;

/**
 * What a period of the statistics is made of: prices and cycles (calculated), the Payments a Household stored and
 * confirmed (recorded), or both in one period (ADR 0004, 0032).
 */
enum StatisticsBasis: string
{
    case Calculated = 'calculated';
    case Recorded = 'recorded';
    case Mixed = 'mixed';

    /**
     * Get the plain words for the basis, as they are said in a table.
     */
    public function label(): string
    {
        return match ($this) {
            self::Calculated => __('Calculated'),
            self::Recorded => __('Recorded'),
            self::Mixed => __('Recorded and calculated'),
        };
    }

    /**
     * Get the basis of a period that holds days of each kind, or of neither (calculated, the plain default).
     */
    public static function of(bool $hasRecorded, bool $hasCalculated): self
    {
        return match (true) {
            $hasRecorded && $hasCalculated => self::Mixed,
            $hasRecorded => self::Recorded,
            default => self::Calculated,
        };
    }

    /**
     * Get the basis of several periods taken together.
     *
     * @param  iterable<self>  $bases
     */
    public static function combine(iterable $bases): self
    {
        $recorded = false;
        $calculated = false;

        foreach ($bases as $basis) {
            $recorded = $recorded || $basis !== self::Calculated;
            $calculated = $calculated || $basis !== self::Recorded;
        }

        return self::of($recorded, $calculated);
    }
}
