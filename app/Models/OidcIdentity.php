<?php

namespace App\Models;

use App\Support\KeyRing;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The link between a User and the person the OIDC provider knows them as: the provider's stable subject, kept only as a keyed
 * fingerprint (ADR 0028). Signing in finds the User by it, so that a changed email address at the provider cannot move the
 * sign-in to another account.
 *
 * @property int $id
 * @property int $user_id
 * @property string $provider_index
 * @property string $subject_index
 * @property Carbon|null $last_used_at
 * @property-read User $user
 */
#[Fillable(['user_id', 'provider_index', 'subject_index', 'last_used_at'])]
class OidcIdentity extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['last_used_at' => 'datetime'];
    }

    /**
     * The fingerprint of the provider (its issuer address).
     */
    public static function providerIndex(string $issuer): string
    {
        return hash_hmac('sha256', 'oidc-provider|'.$issuer, app(KeyRing::class)->blindIndexKey());
    }

    /**
     * The fingerprint of a person at a provider. The provider is part of it, because subjects are only unique per provider.
     */
    public static function subjectIndex(string $issuer, string $subject): string
    {
        return hash_hmac('sha256', 'oidc-subject|'.$issuer."\n".$subject, app(KeyRing::class)->blindIndexKey());
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
