<?php

namespace App\Enums;

/**
 * What a Reminder is about. The values are stored in `reminders_sent`, so they never change.
 *
 * Every kind but one is a "needs action" kind (NeedsActionKind), told ahead of time. The exception is an ordinary
 * payment of a Subscription that renews by itself, which "needs action" never lists because there is nothing to do,
 * but which a Reminder still announces. An overdue Payment is told at most twice, as two kinds: the first on its first
 * overdue day, and one follow-up a week later while it is still unconfirmed (ADR 0018). Being two kinds is what lets the
 * ledger's key, which holds the kind and the Payment's day, tell the two apart.
 */
enum ReminderKind: string
{
    case Payment = 'payment';
    case RenewBy = 'renew-by';
    case TrialCancelBy = 'trial-cancel-by';
    case CommitmentCancelBy = 'commitment-cancel-by';
    case TrialEnds = 'trial-ends';
    case Resumes = 'resumes';
    case PaymentOverdue = 'payment-overdue';
    case PaymentOverdueAgain = 'payment-overdue-again';

    /**
     * Whether the kind is about an overdue Payment, whose event date is the day the Payment was due.
     */
    public function isOverduePayment(): bool
    {
        return in_array($this, [self::PaymentOverdue, self::PaymentOverdueAgain], true);
    }

    /**
     * Get the kind a "needs action" kind is told as, or null when no Reminder is sent for it.
     *
     * A Cancelled Subscription about to end is on the list so it can still be undone; it is not an event the
     * Household is reminded of.
     */
    public static function fromNeedsAction(NeedsActionKind $kind): ?self
    {
        return match ($kind) {
            NeedsActionKind::TrialCancelBy => self::TrialCancelBy,
            NeedsActionKind::CommitmentCancelBy => self::CommitmentCancelBy,
            NeedsActionKind::TrialEnds => self::TrialEnds,
            NeedsActionKind::RenewBy => self::RenewBy,
            NeedsActionKind::Resumes => self::Resumes,
            NeedsActionKind::PaymentOverdue => self::PaymentOverdue,
            NeedsActionKind::Ends => null,
        };
    }

    /**
     * Get the "needs action" kind that says what to do about it, or null for a plain payment.
     */
    public function needsActionKind(): ?NeedsActionKind
    {
        return match ($this) {
            self::Payment => null,
            self::RenewBy => NeedsActionKind::RenewBy,
            self::TrialCancelBy => NeedsActionKind::TrialCancelBy,
            self::CommitmentCancelBy => NeedsActionKind::CommitmentCancelBy,
            self::TrialEnds => NeedsActionKind::TrialEnds,
            self::Resumes => NeedsActionKind::Resumes,
            self::PaymentOverdue, self::PaymentOverdueAgain => NeedsActionKind::PaymentOverdue,
        };
    }
}
