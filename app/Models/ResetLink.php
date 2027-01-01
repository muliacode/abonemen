<?php

namespace App\Models;

use App\Enums\ResetLinkStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A single-use link an Instance Admin makes so that a User can choose a new password (ADR 0025), and the audit record
 * of it: who made it, for whom, when, and whether it was used. Only a hash of the token is stored.
 *
 * @property int $id
 * @property int|null $user_id
 * @property int|null $created_by_user_id
 * @property string $token_hash
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 * @property string|null $ended_reason
 * @property Carbon|null $created_at
 * @property-read User|null $user
 * @property-read User|null $createdBy
 */
#[Fillable(['user_id', 'created_by_user_id', 'token_hash', 'expires_at', 'used_at', 'ended_reason'])]
class ResetLink extends Model
{
    /** How long a link works. Short, because it is handed over in person or in a message, right away. */
    public const LIFETIME_MINUTES = 60;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Make the secret that goes in a link. Only its hash is ever stored.
     */
    public static function newToken(): string
    {
        return Str::random(48);
    }

    /**
     * Find the link a token belongs to, whatever state it is in.
     */
    public static function findByToken(string $token): ?self
    {
        return static::where('token_hash', static::hashToken($token))->first();
    }

    /**
     * Find the link a token belongs to, if it can still be used.
     */
    public static function findUsableByToken(string $token): ?self
    {
        $link = static::findByToken($token);

        return $link?->isUsable() ? $link : null;
    }

    /**
     * Stop every link of the User that was not used yet. Called when a newer one is made, and when the User's password or
     * email changes, so that a link never outlives the account state it was made for.
     */
    public static function endPendingFor(User $user, ResetLinkStatus $reason): void
    {
        static::where('user_id', $user->getKey())
            ->whereNull('used_at')
            ->whereNull('ended_reason')
            ->update(['ended_reason' => $reason->value, 'updated_at' => now()]);
    }

    /**
     * Whether the link can still be used: not used, not replaced or stopped, not expired, and its User still exists.
     */
    public function isUsable(): bool
    {
        return $this->status() === ResetLinkStatus::Waiting && $this->user_id !== null;
    }

    public function status(): ResetLinkStatus
    {
        return match (true) {
            $this->used_at !== null => ResetLinkStatus::Used,
            $this->ended_reason !== null => ResetLinkStatus::from($this->ended_reason),
            $this->expires_at->isPast() => ResetLinkStatus::Expired,
            default => ResetLinkStatus::Waiting,
        };
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
