<?php

namespace App\Data;

/**
 * What one Category, Member or Payment method cost over a window, or the few left over when the list is cut short.
 */
readonly class CostGroup
{
    public function __construct(
        public string $label,
        public CostTally $cost,
        public bool $isRest = false,
    ) {
        //
    }
}
