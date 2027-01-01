<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One extra person, or one whole role, a Restricted Subscription is shared with. Exactly one of the User and the role is set.
 *
 * The role is the name of a default role, so a Member who later gets that role sees the Subscription, and one who loses it does not.
 *
 * @property int $id
 * @property int $household_id
 * @property int $subscription_id
 * @property int|null $user_id
 * @property string|null $role
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['household_id', 'subscription_id', 'user_id', 'role'])]
class VisibilityGrant extends Model
{
    protected $table = 'subscription_visibility_grants';

    /**
     * Get the Subscription it shares.
     *
     * @return BelongsTo<Subscription, $this>
     */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }
}
