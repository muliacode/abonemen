<?php

namespace App\Models;

use App\Data\DueReminder;
use App\Enums\ReminderKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A Reminder that has gone out to one User, so that it never goes out again (ADR 0018).
 *
 * It holds ids, a kind and a date, never anything of the message.
 *
 * @property int $id
 * @property int $subscription_id
 * @property ReminderKind $kind
 * @property Carbon $event_date
 * @property int $user_id
 * @property Carbon $sent_at
 */
class SentReminder extends Model
{
    protected $table = 'reminders_sent';

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ReminderKind::class,
            'event_date' => 'date',
            'sent_at' => 'datetime',
        ];
    }

    /**
     * Claim a Reminder before sending it. Only one caller can: the one that gets true sends, however many runs overlap.
     */
    public static function claim(DueReminder $reminder): bool
    {
        return static::query()->insertOrIgnore([...self::identity($reminder), 'sent_at' => now()]) === 1;
    }

    /**
     * Give a claim back because nothing was sent, so that a later run tries again.
     */
    public static function release(DueReminder $reminder): void
    {
        static::query()->where(self::identity($reminder))->delete();
    }

    /**
     * The four columns that make a Reminder what it is, which are also the table's unique key.
     *
     * @return array{subscription_id: int|string, kind: string, event_date: string, user_id: int}
     */
    private static function identity(DueReminder $reminder): array
    {
        return [
            'subscription_id' => $reminder->subscription->getKey(),
            'kind' => $reminder->kind->value,
            'event_date' => $reminder->date->format('Y-m-d'),
            'user_id' => $reminder->userId,
        ];
    }

    /**
     * Get the keys of the Reminders sent for the Subscriptions about events from the day on.
     *
     * @param  array<int, int|string>  $subscriptionIds
     * @return list<string>
     */
    public static function keysFor(array $subscriptionIds, CarbonImmutable $from): array
    {
        $sent = static::query()
            ->whereIn('subscription_id', $subscriptionIds)
            ->whereDate('event_date', '>=', $from->format('Y-m-d'))
            ->get(['subscription_id', 'kind', 'event_date', 'user_id']);

        return array_values($sent
            ->map(fn (self $row) => DueReminder::keyOf($row->subscription_id, $row->kind, $row->event_date->format('Y-m-d'), $row->user_id))
            ->all());
    }
}
