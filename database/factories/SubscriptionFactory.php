<?php

namespace Database\Factories;

use App\Enums\CycleUnit;
use App\Enums\SubscriptionStatus;
use App\Models\Category;
use App\Models\Household;
use App\Models\Member;
use App\Models\Subscription;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Subscription>
 */
class SubscriptionFactory extends Factory
{
    /**
     * Start the price history with the price the Subscription has, as adding one does.
     */
    public function configure(): static
    {
        return $this->afterCreating(function (Subscription $subscription) {
            if (! $subscription->prices()->exists()) {
                $subscription->prices()->create([
                    'household_id' => $subscription->household_id,
                    'effective_from' => $subscription->cycle_start_date,
                    'price_minor' => $subscription->price_minor,
                    'currency' => $subscription->currency,
                ]);
            }
        });
    }

    /**
     * A free trial: its first payment is the day it ends, from which its cycle counts.
     */
    public function trial(string $endsOn, ?string $cancelBy = null, bool $converts = true): static
    {
        return $this->state(fn () => [
            'status' => SubscriptionStatus::Trial,
            'trial_ends_on' => $endsOn,
            'trial_cancel_by' => $cancelBy ?? $endsOn,
            'trial_converts' => $converts,
            'next_payment_date' => $endsOn,
            'cycle_start_date' => $endsOn,
        ]);
    }

    /**
     * Define the model's default state.
     *
     * The Holder and the Category belong to the same Household as the Subscription.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $date = fake()->dateTimeBetween('+1 day', '+25 days')->format('Y-m-d');

        return [
            'household_id' => Household::factory(),
            'holder_id' => fn (array $attributes) => Member::factory()->create(['household_id' => $attributes['household_id']])->id,
            'category_id' => fn (array $attributes) => Category::factory()->create(['household_id' => $attributes['household_id']])->id,
            'payment_method_id' => null,
            'name' => fake()->unique()->words(2, true),
            'notes' => null,
            'url' => null,
            'price_minor' => fake()->numberBetween(199, 4999),
            'currency' => 'EUR',
            'cycle_count' => 1,
            'cycle_unit' => CycleUnit::Month,
            'next_payment_date' => $date,
            'cycle_start_date' => $date,
            'renews_automatically' => true,
            'status' => SubscriptionStatus::Active,
        ];
    }
}
