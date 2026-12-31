<?php

namespace App\Exceptions;

use App\Enums\LifecycleAction;
use App\Enums\SubscriptionStatus;
use RuntimeException;

/**
 * Raised when a Subscription is moved through its lifecycle in a way the rules do not allow. The message for the
 * person is plain and says what to do instead.
 */
final class LifecycleException extends RuntimeException
{
    public const NOT_ALLOWED = 'not-allowed';

    public const DATE_MISSING = 'date-missing';

    public const DATE_NOT_AFTER_TODAY = 'date-not-after-today';

    public const TOO_LATE_TO_UNDO = 'too-late-to-undo';

    public const DATE_NOT_AFTER_TRIAL_ENDS = 'date-not-after-trial-ends';

    public const TRIAL_STOPS_ANYWAY = 'trial-stops-anyway';

    private function __construct(
        string $message,
        public readonly string $reason,
        public readonly LifecycleAction $action,
        public readonly SubscriptionStatus $from,
    ) {
        parent::__construct($message);
    }

    public static function notAllowed(SubscriptionStatus $from, LifecycleAction $action): self
    {
        return new self("A {$from->value} Subscription cannot be moved by '{$action->value}'.", self::NOT_ALLOWED, $action, $from);
    }

    public static function dateMissing(SubscriptionStatus $from, LifecycleAction $action): self
    {
        return new self("'{$action->value}' needs a date.", self::DATE_MISSING, $action, $from);
    }

    public static function dateNotAfterToday(SubscriptionStatus $from, LifecycleAction $action): self
    {
        return new self("The date for '{$action->value}' must be after today.", self::DATE_NOT_AFTER_TODAY, $action, $from);
    }

    public static function tooLateToUndo(SubscriptionStatus $from, LifecycleAction $action): self
    {
        return new self('The "ends on" date has been reached, so the cancellation cannot be undone.', self::TOO_LATE_TO_UNDO, $action, $from);
    }

    public static function dateNotAfterTrialEnds(SubscriptionStatus $from, LifecycleAction $action): self
    {
        return new self("The date for '{$action->value}' must be after the trial ends.", self::DATE_NOT_AFTER_TRIAL_ENDS, $action, $from);
    }

    public static function trialStopsAnyway(SubscriptionStatus $from, LifecycleAction $action): self
    {
        return new self('This trial is set to stop when it ends, so there is nothing to cancel.', self::TRIAL_STOPS_ANYWAY, $action, $from);
    }

    /**
     * Whether the problem is the date the person gave, so that it can be shown beside the date.
     */
    public function isAboutTheDate(): bool
    {
        return in_array($this->reason, [self::DATE_MISSING, self::DATE_NOT_AFTER_TODAY, self::DATE_NOT_AFTER_TRIAL_ENDS], true);
    }

    /**
     * Say what went wrong, for the person who asked for it.
     */
    public function userMessage(): string
    {
        return match ($this->reason) {
            self::DATE_MISSING => $this->action === LifecycleAction::Pause
                ? __('Choose the day it should start again.')
                : __('Choose the day it ends.'),
            self::DATE_NOT_AFTER_TODAY => $this->action === LifecycleAction::Pause
                ? __('Choose a day after today to start again.')
                : __('Choose a day after today. To stop it today, use Mark as ended.'),
            self::DATE_NOT_AFTER_TRIAL_ENDS => __('Choose a day after the free period ends. It covers the first period you pay for.'),
            self::TRIAL_STOPS_ANYWAY => __('This trial already stops when it ends, so you will not be charged. There is nothing to cancel.'),
            self::TOO_LATE_TO_UNDO => __('Its end date has been reached, so the cancellation can no longer be undone.'),
            default => $this->notAllowedMessage(),
        };
    }

    private function notAllowedMessage(): string
    {
        if ($this->from === SubscriptionStatus::Ended) {
            return __('An ended Subscription is final. To start again, copy it as a new Subscription.');
        }

        return match ($this->action) {
            LifecycleAction::Activate => __('Only a trial can be marked as active.'),
            LifecycleAction::Pause => __('Only an active Subscription can be paused.'),
            LifecycleAction::Cancel => __('A Subscription that is already cancelled cannot be cancelled again.'),
            LifecycleAction::End => __('This Subscription has already ended.'),
            LifecycleAction::Resume => __('Only a paused Subscription can be resumed.'),
            LifecycleAction::UndoCancel => __('Only a cancelled Subscription can have its cancellation undone.'),
        };
    }
}
