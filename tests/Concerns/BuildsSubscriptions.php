<?php

namespace Tests\Concerns;

use App\Actions\Households\AddUserToHousehold;
use App\Actions\Households\SeedCategories;
use App\Enums\HouseholdRole;
use App\Models\Household;
use App\Models\Member;
use App\Models\Subscription;
use App\Models\User;

/**
 * A Household with an Owner, and people with other roles in it, for tests about Subscriptions.
 */
trait BuildsSubscriptions
{
    private Household $household;

    private User $owner;

    private function makeHousehold(): void
    {
        $this->household = Household::factory()->create(['main_currency' => 'EUR', 'timezone' => 'Europe/Amsterdam']);
        app(SeedCategories::class)->handle($this->household, 'en');
        $this->owner = $this->userWith(HouseholdRole::Owner);
    }

    private function userWith(HouseholdRole $role, ?Household $household = null): User
    {
        $household ??= $this->household;
        $user = User::factory()->create();
        app(AddUserToHousehold::class)->handle($household, $user, $role);
        $user->switchHousehold($household);

        return $user->fresh();
    }

    private function memberOf(User $user, ?Household $household = null): Member
    {
        return $user->members()->where('household_id', ($household ?? $this->household)->id)->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function subscription(array $attributes = [], ?Household $household = null): Subscription
    {
        $household ??= $this->household;

        $attributes['holder_id'] ??= $this->memberOf($this->owner, $household)->id;
        $attributes['category_id'] ??= $household->fallbackCategory()->id;

        return Subscription::factory()->create(['household_id' => $household->id, ...$attributes]);
    }
}
