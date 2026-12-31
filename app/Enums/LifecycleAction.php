<?php

namespace App\Enums;

/**
 * One thing a person can do to move a Subscription through its lifecycle by hand. Each one has the plain word for its
 * button and the status it leads to; which of them are allowed from which status is decided in one place only
 * (App\Support\SubscriptionLifecycle).
 */
enum LifecycleAction: string
{
    case Activate = 'activate';
    case Pause = 'pause';
    case Cancel = 'cancel';
    case End = 'end';
    case Resume = 'resume';
    case UndoCancel = 'undo-cancel';

    /**
     * Get the status it leads to.
     */
    public function target(): SubscriptionStatus
    {
        return match ($this) {
            self::Activate, self::Resume, self::UndoCancel => SubscriptionStatus::Active,
            self::Pause => SubscriptionStatus::Paused,
            self::Cancel => SubscriptionStatus::Cancelled,
            self::End => SubscriptionStatus::Ended,
        };
    }

    /**
     * Get the words on its button.
     */
    public function label(): string
    {
        return match ($this) {
            self::Activate => __('Mark as active'),
            self::Pause => __('Pause'),
            self::Cancel => __('Cancel Subscription'),
            self::End => __('Mark as ended'),
            self::Resume => __('Resume'),
            self::UndoCancel => __('Undo cancel'),
        };
    }

    /**
     * Whether it needs a date from the person: the day to resume on, or the day it ends on.
     */
    public function asksForDate(): bool
    {
        return $this === self::Pause || $this === self::Cancel;
    }

    /**
     * Whether it is final, so that the person is asked to confirm it first.
     */
    public function isFinal(): bool
    {
        return $this === self::End;
    }
}
