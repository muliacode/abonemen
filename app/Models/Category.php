<?php

namespace App\Models;

use App\Casts\ProtectedAttribute;
use App\Concerns\HasWaitingProtectedValues;
use App\Contracts\HoldsWaitingProtectedValues;
use Database\Factories\CategoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The single group a Subscription belongs to, such as Streaming.
 *
 * The name is plain Household text, stored protected. Whatever language it was seeded in, it is never translated
 * again. The fallback Category is where Subscriptions without a Category go.
 *
 * @property int $id
 * @property int $household_id
 * @property string $name
 * @property bool $is_fallback
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Household $household
 */
#[Fillable(['household_id', 'name'])]
class Category extends Model implements HoldsWaitingProtectedValues
{
    /** @use HasFactory<CategoryFactory> */
    use HasFactory, HasWaitingProtectedValues;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'name' => ProtectedAttribute::class,
            'is_fallback' => 'boolean',
        ];
    }

    /**
     * Get the Household this Category belongs to.
     *
     * @return BelongsTo<Household, $this>
     */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }
}
