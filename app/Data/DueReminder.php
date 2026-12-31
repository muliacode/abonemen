<?php

namespace App\Data;

use App\Enums\ReminderKind;
use App\Models\Subscription;
use Carbon\CarbonImmutable;

/**
 * One Reminder that should go out now: the Subscription, what it is about, the day that event falls on, and the one
 * User it is for.
 *
 * The same event for two Users is two of these. `key()` is what makes one Reminder different from another; it is also
 * what `reminders_sent` records, so a Reminder that was sent is never due again.
 */
readonly class DueReminder
{
    public function __construct(
        public ReminderKind $kind,
        public Subscription $subscription,
        public CarbonImmutable $date,
        public CarbonImmutable $today,
        public int $userId,
    ) {
        //
    }

    public function key(): string
    {
        return self::keyOf($this->subscription->getKey(), $this->kind, $this->date, $this->userId);
    }

    public static function keyOf(int $subscriptionId, ReminderKind $kind, CarbonImmutable|string $date, int $userId): string
    {
        return implode('|', [$subscriptionId, $kind->value, $date instanceof CarbonImmutable ? $date->format('Y-m-d') : $date, $userId]);
    }
}
