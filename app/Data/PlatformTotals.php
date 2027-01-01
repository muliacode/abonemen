<?php

namespace App\Data;

use Carbon\CarbonImmutable;

/**
 * What the platform holds as a whole, for the Instance Admin's Platform health page (ADR 0027).
 *
 * Only platform-wide figures, and nothing that names or describes a Household. The Subscription total is withheld while
 * there are too few Households for it to be anything but one Household's own count: then it is a range instead.
 * Sizes are already rounded coarsely. A failed job is a count and a moment; never its payload or its error, which can
 * hold a Household's data.
 */
readonly class PlatformTotals
{
    /**
     * @param  int|null  $subscriptions  The exact total, or null while it is given as a range
     * @param  array{0: int, 1: int|null}|null  $subscriptionsRange  From and to (null: no upper end), when the total is withheld
     * @param  int|null  $databaseBytes  Null when this kind of database cannot tell its size
     * @param  int|null  $failedJobs  Null when failed jobs are not kept in the database
     */
    public function __construct(
        public int $households,
        public int $users,
        public ?int $subscriptions,
        public ?array $subscriptionsRange,
        public ?int $databaseBytes,
        public int $pictureBytes,
        public ?int $failedJobs,
        public ?CarbonImmutable $lastFailedAt,
    ) {
        //
    }
}
