<?php

namespace App\Data;

use App\ValueObjects\Commitment;
use App\ValueObjects\Cycle;
use App\ValueObjects\Money;
use DateTimeImmutable;

/**
 * What a person fills in about a Subscription, checked and read into values.
 *
 * A null Commitment means no minimum term. A null Category means "none chosen": the Subscription goes to the Household's fallback Category.
 */
final readonly class SubscriptionDetails
{
    public function __construct(
        public string $name,
        public Money $price,
        public Cycle $cycle,
        public DateTimeImmutable $nextPaymentDate,
        public int $holderId,
        public ?int $categoryId = null,
        public ?int $paymentMethodId = null,
        public ?string $notes = null,
        public ?string $url = null,
        public bool $renewsAutomatically = true,
        public ?Commitment $commitment = null,
    ) {
        //
    }
}
