<?php

namespace App\Models;

use App\Casts\ProtectedAttribute;
use App\Concerns\HasWaitingProtectedValues;
use App\Contracts\HoldsWaitingProtectedValues;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The logo of a Subscription: one small PNG that the application made itself from an upload or from a website's icon.
 *
 * The picture is stored protected with the Household's key, as text (base64), so it is never a file on disk and a raw
 * database dump shows nothing of it. Read it through bytes(); it is served only by the logo route, which checks that the
 * requester may read the Subscription.
 *
 * @property int $id
 * @property int $household_id
 * @property int $subscription_id
 * @property string $image
 * @property string $source
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Subscription $subscription
 */
#[Fillable(['household_id', 'subscription_id', 'image', 'source'])]
class SubscriptionLogo extends Model implements HoldsWaitingProtectedValues
{
    use HasWaitingProtectedValues;

    public const UPLOAD = 'upload';

    public const WEBSITE = 'website';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'image' => ProtectedAttribute::class,
        ];
    }

    /**
     * Get the PNG itself.
     */
    public function bytes(): string
    {
        return (string) base64_decode($this->image, true);
    }

    /**
     * @return BelongsTo<Subscription, $this>
     */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }
}
