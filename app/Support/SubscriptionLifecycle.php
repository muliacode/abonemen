<?php

namespace App\Support;

use App\Enums\LifecycleAction;
use App\Enums\SubscriptionStatus;
use App\Exceptions\LifecycleException;
use App\Models\Household;
use App\Models\Subscription;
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
 * - Trials (#15): its rules for a Trial go in refusal(), its automatic moves are more rows in AUTOMATIC.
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
        'trial' => [LifecycleAction::Activate, LifecycleAction::Cancel, LifecycleAction::End],
        'active' => [LifecycleAction::Pause, LifecycleAction::Cancel, LifecycleAction::End],
        'paused' => [LifecycleAction::Resume, LifecycleAction::Cancel, LifecycleAction::End],
        'cancelled' => [LifecycleAction::UndoCancel, LifecycleAction::End],
    ];

    /**
     * The moves that happen by themselves when a date has come, in the Household's time zone: from which status, by
     * which date column, doing what.
     *
     * @var list<array{SubscriptionStatus, string, LifecycleAction}>
     */
    private const AUTOMATIC = [
        [SubscriptionStatus::Paused, 'resume_on', LifecycleAction::Resume],
        [SubscriptionStatus::Cancelled, 'ends_on', LifecycleAction::End],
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
     * the fee is never added to a total.
     *
     * The screen shows these above the button that confirms it.
     *
     * @return list<string>
     */
    public function warnings(Subscription $subscription, LifecycleAction $action, ?DateTimeInterface $date = null): array
    {
        if ($action !== LifecycleAction::Cancel || ($commitment = $subscription->commitment()) === null) {
            return [];
        }

        $endsOn = $date ?? $this->suggestedDate($subscription, $action);

        if ($endsOn === null || ! $commitment->containsEnd(new DateTimeImmutable($endsOn->format('Y-m-d')))) {
            return [];
        }

        $fee = $subscription->expectedEarlyCancellationFee($endsOn);
        $avoidedBy = CarbonImmutable::instance($commitment->endsOn)->isoFormat('D MMMM YYYY');

        if ($fee === null) {
            // A share of payments in more than one currency cannot be added up, so no amount is promised.
            return [__('Cancelling now may cost a share of the payments that remain in the minimum term. Ending on :date avoids it.', ['date' => $avoidedBy])];
        }

        if ($fee->minor === 0) {
            return [];
        }

        return [__('Cancelling now may cost about :fee. Ending on :date avoids it.', ['fee' => $fee->format(app()->getLocale()), 'date' => $avoidedBy])];
    }

    /**
     * Get the date to offer when the move asks for one, or null when it asks for none.
     *
     * Pausing offers a month from today. Cancelling offers the next payment date, the end of what has been paid, or
     * tomorrow when that date is not ahead. When the fee is every payment that remains in a Commitment, it offers the
     * commitment end date instead, which is the cheapest day to end on.
     */
    public function suggestedDate(Subscription $subscription, LifecycleAction $action, ?CarbonImmutable $today = null): ?CarbonImmutable
    {
        $today ??= $this->todayIn($subscription->household);
        $tomorrow = $today->addDay();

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

            foreach (self::AUTOMATIC as [$status, $column, $action]) {
                Subscription::query()
                    ->where('household_id', $household->id)
                    ->where('status', $status)
                    ->whereDate($column, '<=', $today->format('Y-m-d'))
                    ->eachById(function (Subscription $subscription) use ($action, $column, $today, &$moved) {
                        $moved += $this->move($subscription, $action, null, $today, $column);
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

        // A cancellation can be undone only until the day it ends on.
        if ($action === LifecycleAction::UndoCancel && ($subscription->ends_on === null || $subscription->ends_on->format('Y-m-d') <= $today->format('Y-m-d'))) {
            return LifecycleException::tooLateToUndo($from, $action);
        }

        if ($checkDate && $action->asksForDate()) {
            if ($date === null) {
                return LifecycleException::dateMissing($from, $action);
            }

            if ($date->format('Y-m-d') <= $today->format('Y-m-d')) {
                return LifecycleException::dateNotAfterToday($from, $action);
            }
        }

        return null;
    }

    /**
     * Change the stored Subscription for the move, only if it still has the status it was read with.
     *
     * An automatic move also names the date column that made it due, and only goes ahead while that date has still
     * come: someone may have set a new resume date in the meantime.
     *
     * @return int 1 when it moved, 0 when it had already changed
     */
    private function move(Subscription $subscription, LifecycleAction $action, ?string $date, CarbonImmutable $today, ?string $dueColumn = null): int
    {
        return Subscription::query()
            ->whereKey($subscription->getKey())
            ->where('status', $subscription->status)
            ->when($dueColumn, fn ($query, $column) => $query->whereDate($column, '<=', $today->format('Y-m-d')))
            ->update([
                'status' => $action->target()->value,
                ...$this->changes($subscription, $action, $date, $today),
            ]);
    }

    /**
     * The columns the move sets besides the status. Each date belongs to one status and is cleared when it is left.
     *
     * @return array<string, string|null>
     */
    private function changes(Subscription $subscription, LifecycleAction $action, ?string $date, CarbonImmutable $today): array
    {
        $day = $today->format('Y-m-d');

        return match ($action) {
            LifecycleAction::Pause => ['resume_on' => $date],
            LifecycleAction::Cancel => ['ends_on' => $date, 'resume_on' => null],
            // The day it ended: its "ends on" date, or today when it was ended early or by hand.
            LifecycleAction::End => [
                'resume_on' => null,
                'ends_on' => $subscription->ends_on !== null && $subscription->ends_on->format('Y-m-d') <= $day ? $subscription->ends_on->format('Y-m-d') : $day,
            ],
            LifecycleAction::Activate, LifecycleAction::Resume => ['resume_on' => null, 'next_payment_date' => $this->nextPaymentDate($subscription, $today)],
            LifecycleAction::UndoCancel => ['ends_on' => null, 'next_payment_date' => $this->nextPaymentDate($subscription, $today)],
        };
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
