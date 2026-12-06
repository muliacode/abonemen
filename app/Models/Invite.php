<?php

namespace App\Models;

use App\Casts\ProtectedAttribute;
use App\Concerns\HasWaitingProtectedValues;
use App\Contracts\HoldsWaitingProtectedValues;
use App\Enums\HouseholdRole;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An Owner's invitation of one email address to a Household, as a single-use link.
 *
 * @property int $id
 * @property int $household_id
 * @property string $email
 * @property string $token_hash
 * @property HouseholdRole $role
 * @property int|null $member_id
 * @property int|null $invited_by_member_id
 * @property Carbon $expires_at
 * @property Carbon|null $accepted_at
 * @property Carbon|null $revoked_at
 * @property-read Household $household
 * @property-read Member|null $member
 * @property-read Member|null $invitedBy
 */
#[Fillable(['household_id', 'email', 'token_hash', 'role', 'member_id', 'invited_by_member_id', 'expires_at', 'accepted_at', 'revoked_at'])]
class Invite extends Model implements HoldsWaitingProtectedValues
{
    use HasWaitingProtectedValues;

    /** How long an Invite can be accepted. */
    public const LIFETIME_DAYS = 7;

    /** How long an Invite that is no longer pending is kept, so that its link is still refused as unusable. */
    public const KEEP_DAYS = 30;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email' => ProtectedAttribute::class,
            'role' => HouseholdRole::class,
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Find the Invite a link's token belongs to, whatever state it is in.
     */
    public static function findByToken(string $token): ?self
    {
        return static::where('token_hash', static::hashToken($token))->first();
    }

    /**
     * The Invites that can still be accepted.
     *
     * @param  Builder<Invite>  $query
     */
    public function scopePending(Builder $query): void
    {
        $query->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now());
    }

    /**
     * Whether the link can still be used: not accepted, not revoked and not expired.
     */
    public function isPending(): bool
    {
        return $this->accepted_at === null && $this->revoked_at === null && $this->expires_at->isFuture();
    }

    /**
     * @return BelongsTo<Household, $this>
     */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    /**
     * The unlinked Member the person becomes, or none when they become a new one.
     *
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /**
     * @return BelongsTo<Member, $this>
     */
    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'invited_by_member_id');
    }
}
