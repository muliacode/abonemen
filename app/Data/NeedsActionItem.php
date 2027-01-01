<?php

namespace App\Data;

use App\Enums\NeedsActionKind;
use App\Models\Payment;
use App\Models\Subscription;
use App\ValueObjects\Formats;
use Carbon\CarbonImmutable;
use DateTimeImmutable;

/**
 * One thing a Subscription asks of the Household, on one day: the Subscription, what it is about (kind), the day it falls
 * on and the day it is seen from.
 *
 * The date is the day to act by or the day the change happens: the cancel-by date, the day a free period ends, the "renew
 * by" date, the resume date, the day a cancelled Subscription ends, or, for an overdue Payment, the day the oldest one that
 * nobody has confirmed was due. `days()` counts from today to it, and is negative only for a "renew by" date or an overdue
 * Payment that has passed. `reason()` says it in plain words, in the language in effect when it is called, so the same item
 * reads right on a screen and in a Reminder to someone with another language.
 *
 * An overdue-Payment item stands for all of a Subscription's overdue Payments at once (`payments`, oldest first), so that
 * the list says one line per Subscription however many are late. In a Reminder it is made for one Payment's day and holds
 * none, which reads as that single Payment.
 *
 * Dates are written in the formats it was given, or else in those of whoever the app is being shown to.
 */
readonly class NeedsActionItem
{
    public function __construct(
        public NeedsActionKind $kind,
        public Subscription $subscription,
        public CarbonImmutable $date,
        public CarbonImmutable $today,
        /** @var list<Payment> The overdue Payments an overdue-Payment item stands for, oldest first */
        public array $payments = [],
        public ?Formats $formats = null,
    ) {
        //
    }

    /**
     * Get the whole days from today to the date: 0 is today, 1 tomorrow, and a date that has passed is negative.
     */
    public function days(): int
    {
        return self::daysBetween($this->today, $this->date);
    }

    /**
     * Whether the date has passed. Only a "renew by" date and an overdue Payment can: the other dates move by themselves
     * on their day.
     */
    public function isOverdue(): bool
    {
        return $this->days() < 0;
    }

    /**
     * Say in a sentence or two what is going on and what to do, in the current language.
     */
    public function reason(): string
    {
        $subscription = $this->subscription;

        return match ($this->kind) {
            NeedsActionKind::TrialCancelBy => __('Free trial ends :when. Cancel by :date to avoid being charged.', [
                'when' => self::relative(self::daysBetween($this->today, $subscription->trial_ends_on)),
                'date' => $this->dayWords(),
            ]),
            NeedsActionKind::CommitmentCancelBy => __('Minimum term ends :when. Cancel by :date to avoid being charged for the next period.', [
                'when' => self::relative($this->days()),
                'date' => $this->dayWords(),
            ]),
            NeedsActionKind::TrialEnds => $this->trialEnds(),
            NeedsActionKind::RenewBy => $this->isOverdue()
                ? __('The day to renew by, :date, has passed. Renew it and set the new date, or end it if you are done with it.', ['date' => $this->longDate()])
                : __('Renew by :date. It does not renew by itself.', ['date' => $this->dayWords()]),
            NeedsActionKind::Resumes => __('Starts again :when. It counts as a cost again from then.', ['when' => $this->whenAndDate()]),
            NeedsActionKind::Ends => __('Ends :when. You can still change your mind before then.', ['when' => $this->whenAndDate()]),
            NeedsActionKind::PaymentOverdue => $this->paymentOverdue(),
        };
    }

    /**
     * Ask whether a payment went through, as one question about one Payment or about all of a Subscription's late ones.
     */
    private function paymentOverdue(): string
    {
        $subscription = $this->subscription;

        if (count($this->payments) > 1) {
            return __(':count payments of :name are overdue, the oldest was due on :date. Did they go through?', [
                'count' => count($this->payments),
                'name' => $subscription->name,
                'date' => $this->longDate(),
            ]);
        }

        return __('Payment of :amount for :name was due on :date. Did it go through?', [
            'amount' => $subscription->priceOn($this->date)->format($this->formats ?? Formats::current()),
            'name' => $subscription->name,
            'date' => $this->longDate(),
        ]);
    }

    private function trialEnds(): string
    {
        $subscription = $this->subscription;
        $when = self::relative($this->days());

        return match (true) {
            $subscription->ends_on !== null => __('Free trial ends :when. You cancelled it, so it ends on :date.', ['when' => $when, 'date' => $this->longDate($subscription->ends_on)]),
            ! $subscription->trial_converts => __('Free trial ends :when. It stops by itself, so you will not be charged.', ['when' => $when]),
            default => __('Free trial ends :when. The last day to cancel for free has passed, so you will be charged then.', ['when' => $when]),
        };
    }

    /**
     * "today", "tomorrow", or the date.
     */
    private function dayWords(): string
    {
        return match ($this->days()) {
            0 => __('today'),
            1 => __('tomorrow'),
            default => $this->longDate(),
        };
    }

    /**
     * "today", "tomorrow", or "in 3 days, on 12 March".
     */
    private function whenAndDate(): string
    {
        return $this->days() <= 1
            ? self::relative($this->days())
            : __(':when, on :date', ['when' => self::relative($this->days()), 'date' => $this->longDate()]);
    }

    /**
     * "today", "tomorrow", "in 3 days" or "2 days ago".
     */
    private static function relative(int $days): string
    {
        return match (true) {
            $days === 0 => __('today'),
            $days === 1 => __('tomorrow'),
            $days > 1 => trans_choice('in :count day|in :count days', $days),
            default => trans_choice(':count day ago|:count days ago', -$days),
        };
    }

    /**
     * The date, with the year only when it is not this year.
     */
    private function longDate(?CarbonImmutable $date = null): string
    {
        $date ??= $this->date;

        return ($this->formats ?? Formats::current())->date($date, withYear: $date->year !== $this->today->year);
    }

    public static function daysBetween(CarbonImmutable $from, CarbonImmutable $to): int
    {
        $difference = (new DateTimeImmutable($from->format('Y-m-d')))->diff(new DateTimeImmutable($to->format('Y-m-d')));

        return $difference->invert ? -$difference->days : $difference->days;
    }
}
