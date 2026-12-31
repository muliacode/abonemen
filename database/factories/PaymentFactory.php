<?php

namespace Database\Factories;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\Subscription;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    /**
     * Define the model's default state: a Due Payment of a Subscription of the same Household.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'subscription_id' => Subscription::factory(),
            'household_id' => fn (array $attributes) => Subscription::query()->whereKey($attributes['subscription_id'])->value('household_id'),
            'due_on' => fake()->dateTimeBetween('-10 days', '+10 days')->format('Y-m-d'),
            'status' => PaymentStatus::Due,
        ];
    }

    /**
     * A Payment confirmed as Paid with the given amount in minor units.
     */
    public function paid(int $minor, string $currency = 'EUR'): static
    {
        return $this->state(fn () => ['status' => PaymentStatus::Paid, 'amount_minor' => $minor, 'currency' => $currency, 'settled_at' => now()]);
    }

    /**
     * A Payment that was Skipped.
     */
    public function skipped(): static
    {
        return $this->state(fn () => ['status' => PaymentStatus::Skipped, 'settled_at' => now()]);
    }
}
