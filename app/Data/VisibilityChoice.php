<?php

namespace App\Data;

use App\Enums\HouseholdRole;
use App\Enums\Visibility;

/**
 * Who may see a Subscription, as asked for: the choice, and for a Restricted one the Users and whole roles to share it with.
 *
 * The Users and roles only mean something when the choice is Restricted; any other choice drops them.
 */
final readonly class VisibilityChoice
{
    /**
     * @param  list<int>  $userIds
     * @param  list<HouseholdRole>  $roles
     */
    public function __construct(
        public Visibility $visibility,
        public array $userIds = [],
        public array $roles = [],
    ) {
        //
    }
}
