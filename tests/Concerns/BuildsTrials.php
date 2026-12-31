<?php

namespace Tests\Concerns;

use App\Models\Subscription;

/**
 * Free trials for tests, in the Household that BuildsSubscriptions makes.
 */
trait BuildsTrials
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    private function trial(string $endsOn, ?string $cancelBy = null, bool $converts = true, array $attributes = []): Subscription
    {
        $attributes['holder_id'] ??= $this->memberOf($this->owner)->id;
        $attributes['category_id'] ??= $this->household->fallbackCategory()->id;

        return Subscription::factory()->trial($endsOn, $cancelBy, $converts)->create(['household_id' => $this->household->id, ...$attributes]);
    }
}
