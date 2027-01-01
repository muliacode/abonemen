<?php

namespace Tests\Concerns;

use App\Enums\HouseholdRole;
use App\Enums\HouseholdVisibility;
use App\Enums\Visibility;
use App\Models\Household;
use App\Models\Subscription;
use App\Models\User;
use App\Models\VisibilityGrant;

/**
 * A Household with one Subscription for every kind of Visibility, and a person for every way of seeing (or not seeing) them.
 *
 * Needs BuildsSubscriptions.
 */
trait BuildsVisibility
{
    /** @var array<string, User> */
    private array $people = [];

    /** @var array<string, Subscription> */
    private array $subs = [];

    /**
     * An Owner (the Household's own), an Editor, a Contributor, a Viewer, a second Viewer who is shared with, and a Viewer
     * who holds the Subscription nobody else may see.
     */
    private function makeEveryone(): void
    {
        $this->people = [
            'owner' => $this->owner,
            'editor' => $this->userWith(HouseholdRole::Editor),
            'contributor' => $this->userWith(HouseholdRole::Contributor),
            'viewer' => $this->userWith(HouseholdRole::Viewer),
            'guest' => $this->userWith(HouseholdRole::Viewer),
            'holder' => $this->userWith(HouseholdRole::Viewer),
        ];
    }

    /**
     * One Subscription for each Visibility, named for it. The Household default is left as it is.
     */
    private function makeOneOfEach(): void
    {
        $this->subs = [
            'default' => $this->subscription(['name' => 'Follows the default', 'visibility' => Visibility::HouseholdDefault]),
            'everyone' => $this->subscription(['name' => 'Everyone sees', 'visibility' => Visibility::Everyone]),
            'restricted' => $this->subscription(['name' => 'Restricted alone', 'visibility' => Visibility::Restricted]),
            'shared-user' => $this->subscription(['name' => 'Restricted and shared with a person', 'visibility' => Visibility::Restricted]),
            'shared-role' => $this->subscription(['name' => 'Restricted and shared with a role', 'visibility' => Visibility::Restricted]),
            'held' => $this->subscription(['name' => 'Restricted but held', 'visibility' => Visibility::Restricted, 'holder_id' => $this->memberOf($this->people['holder'])->id]),
        ];

        $this->share($this->subs['shared-user'], user: $this->people['guest']);
        $this->share($this->subs['shared-role'], role: HouseholdRole::Contributor);
    }

    private function share(Subscription $subscription, ?User $user = null, ?HouseholdRole $role = null): void
    {
        VisibilityGrant::create([
            'household_id' => $subscription->household_id,
            'subscription_id' => $subscription->id,
            'user_id' => $user?->id,
            'role' => $role?->value,
        ]);
    }

    private function householdDefault(HouseholdVisibility $default, ?Household $household = null): void
    {
        ($household ?? $this->household)->update(['default_visibility' => $default]);
    }

    /**
     * The names of the Subscriptions the person may read, in a steady order.
     *
     * @return list<string>
     */
    private function readableNames(User $user, ?Household $household = null): array
    {
        $household ??= $this->household;

        return Subscription::query()->readableBy($user, $household)->orderBy('id')->get()->map->name->all();
    }
}
