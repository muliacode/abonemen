<?php

namespace Tests\Concerns;

use App\Actions\Payments\ChangeTrackingMode;
use App\Enums\TrackingMode;
use App\Models\Payment;
use Illuminate\Support\Facades\Artisan;

/**
 * A Household that records its payments, and the scheduled command that makes its Due Payments, for tests about Recorded mode.
 * Use it together with BuildsSubscriptions.
 */
trait BuildsPayments
{
    /**
     * Switch the Household to Recorded on the day the clock shows now.
     */
    private function record(): void
    {
        app(ChangeTrackingMode::class)->handle($this->household, TrackingMode::Recorded);
    }

    private function backToProjected(): void
    {
        app(ChangeTrackingMode::class)->handle($this->household->fresh(), TrackingMode::Projected);
    }

    /**
     * Run the scheduled command at a moment.
     */
    private function generateAt(string $moment): void
    {
        $this->travelTo($moment);

        Artisan::call('payments:generate-due');
    }

    /**
     * The days of the Household's Payments, as "Y-m-d", oldest first, optionally of one Subscription.
     *
     * @return list<string>
     */
    private function paymentDays(?int $subscriptionId = null): array
    {
        return Payment::query()
            ->when($subscriptionId !== null, fn ($query) => $query->where('subscription_id', $subscriptionId))
            ->orderBy('due_on')
            ->get()
            ->map(fn (Payment $payment) => $payment->due_on->format('Y-m-d'))
            ->all();
    }
}
