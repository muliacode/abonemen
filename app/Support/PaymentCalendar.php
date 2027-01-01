<?php

namespace App\Support;

use App\Data\CalendarDay;
use App\Data\CalendarMarker;
use App\Data\CalendarMonth;
use App\Data\CalendarPayment;
use App\Enums\CalendarMarkerKind;
use App\Enums\PaymentStatus;
use App\Enums\WeekStart;
use App\Models\Payment;
use App\Models\Subscription;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;

/**
 * What the month calendar shows: for each day of a month, the payments that fall on it and a few quiet notes (ADR 0031).
 *
 * Like SubscriptionTotals it takes what the person may read (Subscriptions with their prices, and the stored Payments of the
 * month) and the Household's own "today", and never touches the clock or the database, so any month can be asked about and
 * a page cannot show more than it was handed.
 *
 * Where a payment falls is Subscription::paymentDatesIn, filtered by Subscription::countsAsCostOn, the same days the
 * dashboard's "Due this month" adds up (except in Recorded mode, below). Amounts are never converted.
 *
 * Stored Payments (Recorded mode) win over the calculation: on a day a Payment is stored for, the calendar shows it with its
 * state (Due, Paid with the amount really charged, or Skipped). In a Household that records its payments, the days from
 * the switch up to today are told by the stored Payments alone, so a day nothing was stored for shows no payment instead of
 * one that was never made. Every other day, including the whole future, is calculated from the cycle.
 */
class PaymentCalendar
{
    /**
     * @param  iterable<Subscription>  $subscriptions  With their prices loaded
     * @param  iterable<Payment>  $payments  The stored Payments due in the month, of those Subscriptions
     * @param  CarbonImmutable  $month  Any day of the month to show
     * @param  CarbonImmutable  $today  The calendar day in the Household's time zone
     * @param  CarbonImmutable|null  $recordedSince  The day the Household switched to Recorded mode, or null when it does not record
     */
    public function month(iterable $subscriptions, iterable $payments, CarbonImmutable $month, CarbonImmutable $today, WeekStart $weekStart, ?CarbonImmutable $recordedSince = null): CalendarMonth
    {
        // Every date here is a plain day at midnight in one time zone, so that days compare as days.
        $first = self::day($month)->startOfMonth();
        $last = $first->endOfMonth()->startOfDay();
        $today = self::day($today);
        $recordedSince = $recordedSince === null ? null : self::day($recordedSince);

        $byId = [];

        foreach ($subscriptions as $subscription) {
            $byId[$subscription->id] = $subscription;
        }

        $paymentsByDay = [];
        $markersByDay = [];
        $stored = [];

        foreach ($payments as $payment) {
            $subscription = $byId[$payment->subscription_id] ?? null;

            if ($subscription === null) {
                continue;
            }

            $date = self::day($payment->due_on);
            $stored[$subscription->id.'|'.$date->format('Y-m-d')] = true;
            $paymentsByDay[$date->format('Y-m-d')][] = $this->stored($payment, $subscription, $date, $today);
        }

        foreach ($byId as $subscription) {
            foreach ($subscription->paymentDatesIn($first, $last) as $date) {
                $key = $date->format('Y-m-d');

                if (isset($stored[$subscription->id.'|'.$key])) {
                    continue;
                }

                // A Household that records its payments knows its own past: no Payment stored means none was made.
                if ($recordedSince !== null && $date >= $recordedSince && $date <= $today) {
                    continue;
                }

                if ($subscription->countsAsCostOn($date)) {
                    $paymentsByDay[$key][] = new CalendarPayment($subscription, $date, $subscription->priceOn($date));
                }
            }

            foreach ($this->markersOf($subscription, $first, $last, $today) as $marker) {
                $markersByDay[$marker->date->format('Y-m-d')][] = $marker;
            }
        }

        $weeks = [];
        $offset = ($first->dayOfWeek - $weekStart->dayNumber() + 7) % 7;
        $day = $first->subDays($offset);
        $end = $last->addDays(6 - (($last->dayOfWeek - $weekStart->dayNumber() + 7) % 7));

        while ($day <= $end) {
            $week = [];

            for ($i = 0; $i < 7; $i++) {
                $key = $day->format('Y-m-d');
                $inMonth = $day >= $first && $day <= $last;

                $week[] = new CalendarDay(
                    $day,
                    $inMonth,
                    $key === $today->format('Y-m-d'),
                    $inMonth ? self::sorted($paymentsByDay[$key] ?? []) : [],
                    $inMonth ? self::sorted($markersByDay[$key] ?? []) : [],
                );

                $day = $day->addDay();
            }

            $weeks[] = $week;
        }

        return new CalendarMonth($first, $weeks);
    }

    /**
     * Get a stored Payment as it shows on the calendar: a Paid one for what was really charged, a Due one for the price valid
     * on its day, a Skipped one for nothing.
     */
    private function stored(Payment $payment, Subscription $subscription, CarbonImmutable $date, CarbonImmutable $today): CalendarPayment
    {
        $amount = match ($payment->status) {
            PaymentStatus::Paid => Money::ofMinor((int) $payment->amount_minor, (string) $payment->currency),
            PaymentStatus::Due => $subscription->priceOn($date),
            PaymentStatus::Skipped => null,
        };

        return new CalendarPayment($subscription, $date, $amount, $payment->status, $payment->status === PaymentStatus::Due && $date < $today);
    }

    /**
     * Get the notes that fall in the month: a Trial that starts billing, and the last day to cancel (a Trial's cancel-by date or
     * the end of a minimum term) while it is still ahead, so never one that has passed. Subscription::cancelByDates is the one
     * place that says which are.
     *
     * @return list<CalendarMarker>
     */
    private function markersOf(Subscription $subscription, CarbonImmutable $first, CarbonImmutable $last, CarbonImmutable $today): array
    {
        $markers = [];

        if ($subscription->willConvert()) {
            $startsOn = self::day($subscription->trial_ends_on);

            if ($startsOn >= $first && $startsOn <= $last) {
                $markers[] = new CalendarMarker($subscription, $startsOn, CalendarMarkerKind::TrialStartsBilling, $subscription->firstPaidPrice());
            }
        }

        foreach ($subscription->cancelByDates($today) as $reason => $date) {
            $date = self::day($date);

            if ($date <= $last) {
                $markers[] = new CalendarMarker($subscription, $date, $reason === 'trial' ? CalendarMarkerKind::TrialCancelBy : CalendarMarkerKind::MinimumTermEnds);
            }
        }

        return $markers;
    }

    /**
     * Put what falls on a day in order: by Subscription name, ignoring case.
     *
     * @template T of CalendarPayment|CalendarMarker
     *
     * @param  list<T>  $entries
     * @return list<T>
     */
    private static function sorted(array $entries): array
    {
        usort($entries, fn ($a, $b) => mb_strtolower($a->subscription->name) <=> mb_strtolower($b->subscription->name));

        return $entries;
    }

    private static function day(\DateTimeInterface $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date->format('Y-m-d'));
    }
}
