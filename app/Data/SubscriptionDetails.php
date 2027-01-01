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
 * Trial details make it a Trial: its first payment is the day the free period ends, so that is its next payment date.
 * Tag names are the Tags it should carry, made when the Household has none by that name; null leaves its Tags as they are.
 * A Visibility choice is who may see it (ChangeVisibility); null leaves it as it is, and a new Subscription follows the Household's default.
 */
final readonly class SubscriptionDetails
{
    /**
     * @param  list<string>|null  $tagNames
     */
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
        public ?TrialDetails $trial = null,
        public ?array $tagNames = null,
        public ?VisibilityChoice $visibility = null,
    ) {
        //
    }
}
