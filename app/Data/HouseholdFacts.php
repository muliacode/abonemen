<?php

namespace App\Data;

use Carbon\CarbonImmutable;

/**
 * The few things the Instance Admin may know about one Household: its name (as the Households list always showed), when it
 * was made, how many Users it has and roughly how much it stores (ADR 0003, ADR 0027).
 *
 * There is deliberately no count of its Subscriptions or Members here, and a test fails if one is added.
 */
readonly class HouseholdFacts
{
    /**
     * @param  int  $storageBytes  Rounded coarsely; 0 means "under the smallest size that is shown" (see ByteSize)
     */
    public function __construct(
        public int $id,
        public string $name,
        public CarbonImmutable $createdAt,
        public int $users,
        public int $storageBytes,
    ) {
        //
    }
}
