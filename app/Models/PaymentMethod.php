<?php

namespace App\Models;

use App\Casts\ProtectedAttribute;
use App\Concerns\HasWaitingProtectedValues;
use App\Contracts\HoldsWaitingProtectedValues;
use Database\Factories\PaymentMethodFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A Household-level label typed by the user, such as "Visa ending 42", that a Subscription is paid with.
 *
 * It is only a label (the column is called name, like a Category's, so the two lists share their code) and holds no
 * card or bank details. It is stored protected.
 *
 * @property int $id
 * @property int $household_id
 * @property string $name
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Household $household
 */
#[Fillable(['household_id', 'name'])]
class PaymentMethod extends Model implements HoldsWaitingProtectedValues
{
    /** @use HasFactory<PaymentMethodFactory> */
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
        ];
    }

    /**
     * Get the Household this Payment method belongs to.
     *
     * @return BelongsTo<Household, $this>
     */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }
}
