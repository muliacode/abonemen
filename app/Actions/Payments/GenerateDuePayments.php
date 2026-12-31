<?php

namespace App\Actions\Payments;

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\TrackingMode;
use App\Models\Household;
use App\Models\Payment;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * Makes the Due Payments of every Household in Recorded mode (ADR 0004, 0019): one for each day a Subscription is
 * charged, from the day the mode started up to today in the Household's own time zone.
 *
 * It is safe to run as often as you like, and to run late:
 * - A Payment is identified by its Subscription and its day, so running again stores nothing twice.
 * - Each Household remembers the last day it has finished (payments_through). A run starts the day after that and always
 *   looks at today again, so a run after downtime catches up on the days it missed, and a Subscription added today still
 *   gets today's Payment.
 * - A day is charged only if the Subscription is charged on it by the status it has now (Subscription::isChargedOn), so
 *   nothing is made for a Paused or Ended Subscription, and a Trial that starts billing gets its first Payment on the day
 *   its free period ends.
 * - A Subscription never gets a Payment for a day before it was added, so adding one in Recorded mode invents no history.
 *
 * Nothing protected is read: only dates, cycles and statuses, which are plain.
 */
class GenerateDuePayments
{
    /**
     * Make the Due Payments of every Household in Recorded mode.
     *
     * @return int How many Payments were made
     */
    public function handle(?DateTimeInterface $now = null): int
    {
        $made = 0;

        Household::query()
            ->where('tracking_mode', TrackingMode::Recorded)
            ->select('id')
            ->eachById(function (Household $household) use ($now, &$made) {
                $made += $this->forHousehold($household, $now);
            });

        return $made;
    }

    /**
     * Make the Due Payments of one Household, when it is in Recorded mode.
     *
     * @return int How many Payments were made
     */
    public function forHousehold(Household $household, ?DateTimeInterface $now = null): int
    {
        return DB::transaction(function () use ($household, $now) {
            // Two runs at once (the schedule and a switch of mode) take turns.
            $household = Household::whereKey($household->getKey())->lockForUpdate()->firstOrFail();

            if (! $household->isRecorded()) {
                return 0;
            }

            // Only the calendar day matters: every date here is a plain day at midnight, so that they compare as days.
            $today = CarbonImmutable::parse($household->today($now)->format('Y-m-d'));
            $from = $this->firstDay($household, $today);
            $made = 0;

            Subscription::query()
                ->where('household_id', $household->getKey())
                ->whereIn('status', [SubscriptionStatus::Trial, SubscriptionStatus::Active, SubscriptionStatus::Cancelled])
                ->eachById(function (Subscription $subscription) use ($household, $from, $today, &$made) {
                    $made += $this->forSubscription($household, $subscription, $from, $today);
                });

            // Everything before today is done. Today stays open, so that a Subscription added later today still gets its Payment.
            $yesterday = $today->subDay();

            if ($household->payments_through === null || $household->payments_through->format('Y-m-d') < $yesterday->format('Y-m-d')) {
                $household->update(['payments_through' => $yesterday]);
            }

            return $made;
        });
    }

    /**
     * Get the first day to look at: the day after the last one finished, never before the day Recorded mode started.
     */
    private function firstDay(Household $household, CarbonImmutable $today): CarbonImmutable
    {
        $since = $household->recorded_since === null ? $today : CarbonImmutable::parse($household->recorded_since->format('Y-m-d'));

        if ($household->payments_through === null) {
            return $since;
        }

        $next = CarbonImmutable::parse($household->payments_through->format('Y-m-d'))->addDay();

        return $next > $since ? $next : $since;
    }

    /**
     * Store the Payments of one Subscription that fall in the window.
     */
    private function forSubscription(Household $household, Subscription $subscription, CarbonImmutable $from, CarbonImmutable $today): int
    {
        // No history is invented: nothing is due from before the Subscription was added.
        $added = CarbonImmutable::parse($subscription->created_at->setTimezone($household->timezone)->format('Y-m-d'));
        $first = $added > $from ? $added : $from;

        $rows = [];

        foreach ($subscription->paymentDatesIn($first, $today) as $day) {
            if ($subscription->isChargedOn($day)) {
                $rows[] = [
                    'household_id' => $household->getKey(),
                    'subscription_id' => $subscription->getKey(),
                    'due_on' => $day->format('Y-m-d'),
                    'status' => PaymentStatus::Due->value,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
        }

        return $rows === [] ? 0 : Payment::query()->insertOrIgnore($rows);
    }
}
