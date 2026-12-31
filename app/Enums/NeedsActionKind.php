<?php

namespace App\Enums;

/**
 * What a "needs action" item is about. The cases are in the order they win a tie on the same day: what costs money if
 * missed comes first.
 *
 * Reminders (#20) map these onto their own events: a cancel-by deadline, a trial ending, a resumption, an upcoming
 * "renew by", an overdue Payment (Recorded mode, ADR 0017).
 */
enum NeedsActionKind: string
{
    case TrialCancelBy = 'trial-cancel-by';
    case CommitmentCancelBy = 'commitment-cancel-by';
    case TrialEnds = 'trial-ends';
    case RenewBy = 'renew-by';
    case Ends = 'ends';
    case Resumes = 'resumes';
    case PaymentOverdue = 'payment-overdue';

    /**
     * Whether the date is the last day to cancel without being charged for the next period.
     */
    public function isCancelBy(): bool
    {
        return in_array($this, [self::TrialCancelBy, self::CommitmentCancelBy], true);
    }

    /**
     * Get where the kind stands among those that fall on the same day: lower comes first.
     */
    public function rank(): int
    {
        return match ($this) {
            self::TrialCancelBy => 0,
            self::CommitmentCancelBy => 1,
            self::TrialEnds => 2,
            self::RenewBy => 3,
            self::Ends => 4,
            self::Resumes => 5,
            self::PaymentOverdue => 6,
        };
    }
}
