<?php

namespace App\Export;

use App\Models\Household;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Who exports which Household, and how much of it.
 *
 * It can only be made through for(), which asks the policy, so no part ever runs for someone who may not export. Parts
 * that list Subscriptions, or anything that hangs off one (a price history, say), start from subscriptions(), the one
 * definition of what the requester may read (Subscription::scopeReadableBy), which applies Visibility (ADR 0029): a part
 * that starts here leaves out what the requester may not see, with no code of its own.
 */
final readonly class ExportContext
{
    private function __construct(
        public Household $household,
        public User $requester,
        public ExportScope $scope,
    ) {
        //
    }

    /**
     * Make the context, or refuse when the User may not export this much of the Household.
     *
     * @throws AuthorizationException
     */
    public static function for(Household $household, User $requester, ExportScope $scope): self
    {
        Gate::forUser($requester)->authorize($scope->ability(), $household);

        return new self($household, $requester, $scope);
    }

    /**
     * Get the Household's Subscriptions that go into the export, in a stable order.
     *
     * @return Builder<Subscription>
     */
    public function subscriptions(): Builder
    {
        return Subscription::query()
            ->where('household_id', $this->household->getKey())
            ->when($this->scope === ExportScope::Visible, fn (Builder $query) => $query->readableBy($this->requester, $this->household))
            ->orderBy('id');
    }
}
