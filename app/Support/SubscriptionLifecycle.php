<?php

namespace App\Support;

use App\Enums\LifecycleAction;
use App\Enums\SubscriptionStatus;
use App\Exceptions\LifecycleException;
use App\Models\Household;
use App\Models\Subscription;
use App\ValueObjects\Formats;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * The lifecycle of a Subscription: the one place that knows which moves between statuses are allowed, what each move
 * asks for and does, and which moves happen by themselves when a date comes.
 *
 *     Trial     -> Active, Cancelled, Ended
 *     Active    -> Paused, Cancelled, Ended
 *     Paused    -> Active, Cancelled, Ended
 *     Cancelled -> Active (only before its "ends on" date), Ended
 *     Ended     -> nothing
 *
 * Callers never decide any of this. A screen asks what is possible (available), shows what a move would warn about
 * (warnings), suggests a date (suggestedDate) and makes the move (apply), which checks everything again under a lock.
 * The scheduled command calls applyDue.
 *
 * Where the tickets that build on this one plug in:
 * - Trials (#15, ADR 0015): its rules for a Trial are in refusal(), its automatic moves are rows in AUTOMATIC. A
 *   cancelled Trial stays a Trial until its end date, so that it never counts as a cost before it has to.
 * - Commitments (#17): the expected early-cancellation fee is a line in warnings() for the Cancel action, and the
 *   commitment end date is what suggestedDate() offers when the fee is every remaining payment.
 *
 * Only plain columns (status, dates, cycle) are read or written here, never a protected value, so the scheduled run
 * needs no Household key.
 */
class SubscriptionLifecycle
{
    /**
     * What can be done from each status, before dates are looked at. A status that is missing can do nothing.
     *
     * @var array<string, list<LifecycleAction>>
     */
    private const MOVES = [
        'trial' => [LifecycleAction::Activate, LifecycleAction::Cancel, LifecycleAction::UndoCancel, LifecycleAction::End],
        'active' => [LifecycleAction::Pause, LifecycleAction::Cancel, LifecycleAction::End],
        'paused' => [LifecycleAction::Resume, LifecycleAction::Cancel, LifecycleAction::End],
        'cancelled' => [LifecycleAction::UndoCancel, LifecycleAction::End],
    ];

    /**
     * The moves that happen by themselves when a date has come, in the Household's time zone: from which status, by
     * which date column, doing what, and what else must hold (column, operator, value). They run in this order, so a
     * Trial that was cancelled late and is found long after its end date becomes Cancelled and then Ended in one run.
     *
     * A Trial moves on its end date, as it was set: starting billing makes it Active, stopping makes it Ended, and one
     * that was cancelled after its cancel-by date (its "ends on" date is set) becomes Cancelled.
     *
     * @var list<array{SubscriptionStatus, string, LifecycleAction, list<array{string, string, mixed}>}>
     */
    private const AUTOMATIC = [
        [SubscriptionStatus::Trial, 'trial_ends_on', LifecycleAction::Activate, [['trial_converts', '=', true], ['ends_on', '=', null]]],
        [SubscriptionStatus::Trial, 'trial_ends_on', LifecycleAction::Cancel, [['trial_converts', '=', true], ['ends_on', '!=', null]]],
        [SubscriptionStatus::Trial, 'trial_ends_on', LifecycleAction::End, [['trial_converts', '=', false]]],
        [SubscriptionStatus::Paused, 'resume_on', LifecycleAction::Resume, []],
        [SubscriptionStatus::Cancelled, 'ends_on', LifecycleAction::End, []],
    ];

    /**
     * What can be done from the status, whatever the dates say.
     *
     * @return list<LifecycleAction>
     */
    public function possibleFrom(SubscriptionStatus $from): array
    {
        return self::MOVES[$from->value] ?? [];
    }

    /**
     * Whether a Subscription may go from one status to another, whatever the dates say.
     */
    public function canMove(SubscriptionStatus $from, SubscriptionStatus $to): bool
    {
        foreach ($this->possibleFrom($from) as $action) {
            if ($action->target() === $to) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get what can be done to the Subscription right now, in the order the buttons are shown.
     *
     * @return list<LifecycleAction>
     */
    public function available(Subscription $subscription, ?CarbonImmutable $today = null): array
    {
        $today ??= $this->todayIn($subscription->household);

        return array_values(array_filter(
            $this->possibleFrom($subscription->status),
            fn (LifecycleAction $action) => $this->refusal($subscription, $action, null, $today, checkDate: false) === null,
        ));
    }

    /**
     * Refuse the move, with a plain message, when it is not allowed right now.
     *
     * @throws LifecycleException
     */
    public function check(Subscription $subscription, LifecycleAction $action, ?DateTimeInterface $date = null, ?CarbonImmutable $today = null): void
    {
        $today ??= $this->todayIn($subscription->household);

        if ($refusal = $this->refusal($subscription, $action, $date, $today)) {
            throw $refusal;
        }
    }

    /**
     * Get what the person should read before making the move, such as what it would cost.
     *
     * Cancelling inside a Commitment says what it is expected to cost and which date avoids it. That is information only:
     * the fee is never added to a total. Cancelling a Trial too late says what the first payment is.
     *
     * The screen shows these above the button that confirms it.
     *
     * @return list<string>
     */
    public function warnings(Subscription $subscription, LifecycleAction $action, ?DateTimeInterface $date = null): array
    {
        return [
            ...$this->trialWarnings($subscription, $action),
            ...$this->commitmentWarnings($subscription, $action, $date),
        ];
    }

    /**
     * Whether the move asks the person for a date. Cancelling a Trial in time asks for none: it simply stops on the day
     * its free period ends.
     */
    public function asksForDate(Subscription $subscription, LifecycleAction $action, ?CarbonImmutable $today = null): bool
    {
        return $action->asksForDate() && ! $this->cancelsTrialInTime($subscription, $action, $today);
    }

    /**
     * Whether the move cancels a Trial on or before its cancel-by date, so that it ends with its free period and costs
     * nothing. The Household's own day decides.
     */
    public function cancelsTrialInTime(Subscription $subscription, LifecycleAction $action, ?CarbonImmutable $today = null): bool
    {
        if ($action !== LifecycleAction::Cancel || ! $subscription->hasTrialTerms() || ! $subscription->trial_converts || $subscription->ends_on !== null) {
            return false;
        }

        $today ??= $this->todayIn($subscription->household);

        return $subscription->trial_cancel_by === null || $subscription->trial_cancel_by->format('Y-m-d') >= $today->format('Y-m-d');
    }

    /**
     * The lines about what cancelling inside a Commitment is expected to cost.
     *
     * @return list<string>
     */
    private function commitmentWarnings(Subscription $subscription, LifecycleAction $action, ?DateTimeInterface $date): array
    {
        if ($action !== LifecycleAction::Cancel || ($commitment = $subscription->commitment()) === null) {
            return [];
        }

        $endsOn = $date ?? $this->suggestedDate($subscription, $action);

        if ($endsOn === null || ! $commitment->containsEnd(new DateTimeImmutable($endsOn->format('Y-m-d')))) {
            return [];
        }

        $fee = $subscription->expectedEarlyCancellationFee($endsOn);
        $formats = Formats::current();
        $avoidedBy = $formats->date($commitment->endsOn);

        if ($fee === null) {
            // A share of payments in more than one currency cannot be added up, so no amount is promised.
            return [__('Cancelling now may cost a share of the payments that remain in the minimum term. Ending on :date avoids it.', ['date' => $avoidedBy])];
        }

        if ($fee->minor === 0) {
            return [];
        }

        return [__('Cancelling now may cost about :fee. Ending on :date avoids it.', ['fee' => $fee->format($formats), 'date' => $avoidedBy])];
    }

    /**
     * Get the date to offer when the move asks for one, or null when it asks for none.
     *
     * Pausing offers a month from today. Cancelling offers the next payment date, the end of what has been paid, or
     * tomorrow when that date is not ahead. When the fee is every payment that remains in a Commitment, it offers the
     * commitment end date instead, which is the cheapest day to end on. Cancelling a Trial too late offers the end of its
     * first paid period, and cancelling it in time offers nothing.
     */
    public function suggestedDate(Subscription $subscription, LifecycleAction $action, ?CarbonImmutable $today = null): ?CarbonImmutable
    {
        $today ??= $this->todayIn($subscription->household);
        $tomorrow = $today->addDay();

        if ($subscription->hasTrialTerms() && $action === LifecycleAction::Cancel) {
            return $this->cancelsTrialInTime($subscription, $action, $today) ? null : $this->firstPaidPeriodEnd($subscription);
        }

        return match ($action) {
            LifecycleAction::Pause => $today->addMonthNoOverflow(),
            LifecycleAction::Cancel => $this->commitmentEndToAvoidFee($subscription, $today)
                ?? ($subscription->next_payment_date->format('Y-m-d') > $today->format('Y-m-d')
                    ? CarbonImmutable::parse($subscription->next_payment_date->format('Y-m-d'))
                    : $tomorrow),
            default => null,
        };
    }

    /**
     * Make the move, after checking it again against what is stored now.
     *
     * Pausing needs the day to resume on, cancelling the day it ends on; the other moves take no date.
     * Going back to Active brings the next payment date up to date, so that it is not left in the past.
     *
     * @throws LifecycleException
     */
    public function apply(Subscription $subscription, LifecycleAction $action, ?DateTimeInterface $date = null): Subscription
    {
        return DB::transaction(function () use ($subscription, $action, $date) {
            // What is stored now decides, not what the page showed: someone else may have moved it in the meantime.
            $current = Subscription::query()->whereKey($subscription->getKey())->lockForUpdate()->with('household')->firstOrFail();
            $today = $this->todayIn($current->household);

            $this->check($current, $action, $date, $today);

            if ($this->move($current, $action, $date?->format('Y-m-d'), $today) === 0) {
                throw LifecycleException::notAllowed($current->status, $action);
            }

            return $current->refresh();
        });
    }

    /**
     * Make every move whose date has come, on each Household's own calendar day: a Paused Subscription whose resume
     * date has come goes back to Active, a Cancelled one whose "ends on" date has come becomes Ended.
     *
     * Safe to run as often as wanted: a Subscription is only moved from the status it still has, so a second run, or a
     * person acting at the same moment, changes nothing twice.
     *
     * @return int How many Subscriptions were moved
     */
    public function applyDue(?DateTimeInterface $now = null): int
    {
        $moved = 0;

        Household::query()->select(['id', 'timezone'])->each(function (Household $household) use ($now, &$moved) {
            $today = $this->todayIn($household, $now);

            foreach (self::AUTOMATIC as [$status, $column, $action, $conditions]) {
                Subscription::query()
                    ->where('household_id', $household->id)
                    ->where('status', $status)
                    ->where($conditions)
                    ->whereDate($column, '<=', $today->format('Y-m-d'))
                    ->eachById(function (Subscription $subscription) use ($action, $column, $conditions, $today, &$moved) {
                        $moved += $this->move($subscription, $action, null, $today, $column, $conditions);
                    });
            }
        });

        return $moved;
    }

    /**
     * The commitment end date, when the fee is every payment that remains and the Commitment is still ahead: ending then
     * costs nothing, while any earlier day costs the whole fee.
     */
    private function commitmentEndToAvoidFee(Subscription $subscription, CarbonImmutable $today): ?CarbonImmutable
    {
        $commitment = $subscription->commitment();

        if ($commitment === null || ! $commitment->fee->isAllRemainingPayments() || $commitment->endsOn->format('Y-m-d') <= $today->format('Y-m-d')) {
            return null;
        }

        return CarbonImmutable::parse($commitment->endsOn->format('Y-m-d'));
    }

    /**
     * Why the move is not allowed right now, or null when it is.
     */
    private function refusal(Subscription $subscription, LifecycleAction $action, ?DateTimeInterface $date, CarbonImmutable $today, bool $checkDate = true): ?LifecycleException
    {
        $from = $subscription->status;

        if (! in_array($action, $this->possibleFrom($from), true)) {
            return LifecycleException::notAllowed($from, $action);
        }

        if ($subscription->hasTrialTerms() && $refusal = $this->trialRefusal($subscription, $action)) {
            return $refusal;
        }

        // A cancellation can be undone only until the day it ends on.
        if ($action === LifecycleAction::UndoCancel && ($subscription->ends_on === null || $subscription->ends_on->format('Y-m-d') <= $today->format('Y-m-d'))) {
            return LifecycleException::tooLateToUndo($from, $action);
        }

        if ($checkDate && $this->asksForDate($subscription, $action, $today)) {
            if ($date === null) {
                return LifecycleException::dateMissing($from, $action);
            }

            if ($date->format('Y-m-d') <= $today->format('Y-m-d')) {
                return LifecycleException::dateNotAfterToday($from, $action);
            }

            // The first paid period comes after the free one: a Trial cancelled too late cannot end before it has begun.
            if ($subscription->hasTrialTerms() && $date->format('Y-m-d') <= $subscription->trial_ends_on->format('Y-m-d')) {
                return LifecycleException::dateNotAfterTrialEnds($from, $action);
            }
        }

        return null;
    }

    /**
     * Why a Trial cannot make the move, whatever the dates say, or null.
     *
     * A Trial that is set to just stop has nothing to cancel, and one cancelled after its cancel-by date cannot be
     * cancelled twice. Only a cancellation that is waiting for the end of the free period can be undone.
     */
    private function trialRefusal(Subscription $subscription, LifecycleAction $action): ?LifecycleException
    {
        $from = $subscription->status;

        return match ($action) {
            LifecycleAction::Cancel => match (true) {
                ! $subscription->trial_converts => LifecycleException::trialStopsAnyway($from, $action),
                $subscription->ends_on !== null => LifecycleException::notAllowed($from, $action),
                default => null,
            },
            LifecycleAction::UndoCancel => $subscription->ends_on === null ? LifecycleException::notAllowed($from, $action) : null,
            default => null,
        };
    }

    /**
     * What a Trial cancelled too late still costs, as a line for the person to read before confirming.
     *
     * @return list<string>
     */
    private function trialWarnings(Subscription $subscription, LifecycleAction $action): array
    {
        if (! $subscription->hasTrialTerms() || $action !== LifecycleAction::Cancel || $this->cancelsTrialInTime($subscription, $action)) {
            return [];
        }

        $price = $subscription->firstPaidPrice();

        if ($price === null) {
            return [];
        }

        $formats = Formats::current();

        return [__('The last day to cancel for free was :cancelBy, so the first payment of :price is still charged on :date.', [
            'cancelBy' => $subscription->trial_cancel_by === null ? null : $formats->date($subscription->trial_cancel_by),
            'price' => $price->format($formats),
            'date' => $formats->date($subscription->trial_ends_on),
        ])];
    }

    /**
     * The day the first paid period of a Trial is over, which is also the first day it no longer counts: one cycle after
     * the free period ends.
     */
    private function firstPaidPeriodEnd(Subscription $subscription): CarbonImmutable
    {
        return CarbonImmutable::parse($subscription->cycle()->dateOf(new DateTimeImmutable($subscription->trial_ends_on->format('Y-m-d')), 1)->format('Y-m-d'));
    }

    /**
     * Change the stored Subscription for the move, only if it still has the status it was read with.
     *
     * An automatic move also names the date column that made it due and what else made it the right move, and only goes
     * ahead while they still hold: someone may have set a new resume date, or changed what a Trial does, in the meantime.
     *
     * @param  list<array{string, string, mixed}>  $conditions
     * @return int 1 when it moved, 0 when it had already changed
     */
    private function move(Subscription $subscription, LifecycleAction $action, ?string $date, CarbonImmutable $today, ?string $dueColumn = null, array $conditions = []): int
    {
        return Subscription::query()
            ->whereKey($subscription->getKey())
            ->where('status', $subscription->status)
            ->where($conditions)
            ->when($dueColumn, fn ($query, $column) => $query->whereDate($column, '<=', $today->format('Y-m-d')))
            ->update([
                'status' => $this->statusAfter($subscription, $action, $dueColumn !== null)->value,
                ...$this->changes($subscription, $action, $date, $today, $dueColumn !== null),
            ]);
    }

    /**
     * The status the move leads to. A Trial that a person cancels (or whose cancellation they undo) stays a Trial until
     * its free period is over: it is not a cost yet, and on that day the scheduled move makes it Cancelled or Ended
     * (ADR 0015).
     */
    private function statusAfter(Subscription $subscription, LifecycleAction $action, bool $automatic): SubscriptionStatus
    {
        if (! $automatic && $subscription->hasTrialTerms() && ($action === LifecycleAction::Cancel || $action === LifecycleAction::UndoCancel)) {
            return SubscriptionStatus::Trial;
        }

        return $action->target();
    }

    /**
     * The columns the move sets besides the status. Each date belongs to one status and is cleared when it is left.
     *
     * A Trial a person cancels in time is set to just stop at the end of its free period; one cancelled too late keeps
     * its "ends on" date, which was derived from the first paid period and may have been edited, until the Trial
     * becomes Cancelled on its end date, when that date simply stays.
     *
     * @return array<string, string|bool|null>
     */
    private function changes(Subscription $subscription, LifecycleAction $action, ?string $date, CarbonImmutable $today, bool $automatic): array
    {
        $day = $today->format('Y-m-d');
        $trial = ! $automatic && $subscription->hasTrialTerms();

        return match (true) {
            $action === LifecycleAction::Cancel && $trial && $this->cancelsTrialInTime($subscription, $action, $today) => ['trial_converts' => false],
            $action === LifecycleAction::Cancel && $trial => ['ends_on' => $date],
            $action === LifecycleAction::UndoCancel && $trial => ['ends_on' => null],
            $action === LifecycleAction::Cancel && $automatic => ['resume_on' => null],
            $action === LifecycleAction::Cancel => ['ends_on' => $date, 'resume_on' => null],
            $action === LifecycleAction::Pause => ['resume_on' => $date],
            $action === LifecycleAction::End => ['resume_on' => null, 'ends_on' => $this->endedOn($subscription, $day)],
            $action === LifecycleAction::UndoCancel => ['ends_on' => null, 'next_payment_date' => $this->nextPaymentDate($subscription, $today)],
            // A Trial made active by hand is no longer waiting to be cancelled.
            $action === LifecycleAction::Activate => ['resume_on' => null, 'ends_on' => null, 'next_payment_date' => $this->nextPaymentDate($subscription, $today)],
            default => ['resume_on' => null, 'next_payment_date' => $this->nextPaymentDate($subscription, $today)],
        };
    }

    /**
     * The day it ended: its "ends on" date, the day its free period ended when a Trial just stopped, or today when it
     * was ended early or by hand.
     */
    private function endedOn(Subscription $subscription, string $day): string
    {
        foreach ([$subscription->ends_on, $subscription->hasTrialTerms() ? $subscription->trial_ends_on : null] as $date) {
            if ($date !== null && $date->format('Y-m-d') <= $day) {
                return $date->format('Y-m-d');
            }
        }

        return $day;
    }

    /**
     * The next payment date once it pays again: the one it has, or the next one on its cycle if that has passed.
     *
     * A Subscription that is renewed by hand keeps its date, which is the day it must be renewed by.
     */
    private function nextPaymentDate(Subscription $subscription, CarbonImmutable $today): string
    {
        $date = $subscription->next_payment_date->format('Y-m-d');

        if (! $subscription->renews_automatically || $date >= $today->format('Y-m-d')) {
            return $date;
        }

        return $subscription->cycle()->firstOnOrAfter($subscription->cycle_start_date, new DateTimeImmutable($today->format('Y-m-d')))->format('Y-m-d');
    }

    /**
     * Get today in the Household's own time zone.
     */
    private function todayIn(Household $household, ?DateTimeInterface $now = null): CarbonImmutable
    {
        return ($now ? CarbonImmutable::instance($now) : CarbonImmutable::now())->setTimezone($household->timezone)->startOfDay();
    }
}
