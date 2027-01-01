<?php

namespace App\Actions\Reminders;

use App\Data\DueReminder;
use App\Enums\Connection;
use App\Enums\SubscriptionStatus;
use App\Mail\ReminderMail;
use App\Models\Household;
use App\Models\HouseholdConnection;
use App\Models\SentReminder;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Connections;
use App\Support\ReminderAudience;
use App\Support\Reminders;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Sends the Reminders that are due, to whoever is due them, once (ADR 0018). The decision is `Reminders::due()`; this
 * only gathers what it needs, sends, and records.
 *
 * An overdue Payment is asked about once on its first overdue day and once more a week later (ADR 0018); both are claimed
 * like any other Reminder, under their own kinds.
 *
 * Households are taken in turn, each on its own calendar day, and only those whose email Connection is on and whose
 * consent is current: that is asked again by the mail itself at the moment of sending (ADR 0007), so a Household that
 * switched email off a moment ago is skipped by whichever check sees it first.
 *
 * A Reminder is claimed in `reminders_sent` before it is sent, and the claim is given back when nothing was sent (the
 * gate was closed, or the mail server failed), so a run that overlaps another, or a repeat, can never send one twice,
 * and a failure is tried again on the next run for as long as the event is ahead.
 *
 * Mail is sent straight away and never queued, like an invitation: a queued message would sit in the jobs table, and a
 * failed one in the failed-jobs table, with the name and price of a Subscription in them. Nothing of a message is
 * logged. A failure is logged as its kind alone, with the ids needed to find it.
 */
class SendReminders
{
    /**
     * The first hour of a Household's day in which Reminders are sent, so that nobody is woken at midnight by an email
     * for something that is days away.
     */
    public const FROM_HOUR = 8;

    public function __construct(private Reminders $reminders, private ReminderAudience $audience, private Connections $connections)
    {
        //
    }

    /**
     * Send what is due now to every Household that may be sent it.
     *
     * @return int how many Reminders were sent
     */
    public function handle(?DateTimeInterface $now = null): int
    {
        $sent = 0;

        $ids = HouseholdConnection::where('connection', Connection::Email)->pluck('household_id');

        Household::whereIn('id', $ids)->each(function (Household $household) use ($now, &$sent) {
            $sent += $this->sendFor($household, $now);
        });

        return $sent;
    }

    /**
     * Send what is due now for one Household, when its own day has reached the sending hour and its email Connection allows it.
     */
    public function sendFor(Household $household, ?DateTimeInterface $now = null): int
    {
        $today = $household->today($now);
        $local = ($now ? CarbonImmutable::instance($now) : CarbonImmutable::now())->setTimezone($household->timezone);

        if ($local->hour < self::FROM_HOUR || ! $this->connections->allows(Connection::Email, $household)) {
            return 0;
        }

        $subscriptions = $household->subscriptions()
            ->whereIn('status', [SubscriptionStatus::Trial, SubscriptionStatus::Active, SubscriptionStatus::Paused, SubscriptionStatus::Cancelled])
            ->with('prices')
            ->get();

        // Only a Household that records its payments has overdue ones to ask about, and one that went back to Projected
        // stops being asked (ADR 0019), so its Reminders stop. Payments older than a Reminder can still be due are left out.
        $overdue = $household->isRecorded()
            ? $household->payments()->overdueOn($today)->whereDate('due_on', '>=', $today->subDays(Reminders::OVERDUE_HORIZON)->format('Y-m-d'))->with('subscription.prices')->get()
            : collect();

        $due = $this->reminders->due(
            $subscriptions,
            $this->audience->of($household),
            $today,
            $household->reminderLeadDays(),
            SentReminder::keysFor([...$subscriptions->modelKeys(), ...$overdue->pluck('subscription_id')->unique()->all()], $today->subDays(Reminders::OVERDUE_HORIZON)),
            $overdue,
        );

        $sent = 0;
        $users = User::whereIn('id', array_unique(array_map(fn (DueReminder $reminder) => $reminder->userId, $due)))->get()->keyBy('id');

        // Whoever is told must be someone who may see the Subscription (ADR 0002, 0029): a Reminder is a way to read it. Today's
        // recipients (Owners, and a Holder) always may, so this holds when Follows and other audiences are added.
        $readable = [];
        $subscriptionIds = array_values(array_unique(array_map(fn (DueReminder $reminder) => $reminder->subscription->getKey(), $due)));

        foreach ($due as $reminder) {
            $user = $users->get($reminder->userId);

            if ($user === null) {
                continue;
            }

            $readable[$user->getKey()] ??= array_flip(Subscription::query()->readableBy($user, $household)->whereKey($subscriptionIds)->pluck('id')->all());

            if (isset($readable[$user->getKey()][$reminder->subscription->getKey()]) && $this->send($household, $reminder, $user)) {
                $sent++;
            }
        }

        return $sent;
    }

    private function send(Household $household, DueReminder $reminder, User $user): bool
    {
        if (! SentReminder::claim($reminder)) {
            return false;
        }

        try {
            // A real send returns the sent message. HouseholdMail returns null when the Connection's gate is closed, so
            // null means nothing left (a faked mailer returns null too: test through a real mailer, as the tests here do).
            $delivered = Mail::to($user)->send(new ReminderMail($household, $reminder->subscription, $reminder->kind, $reminder->date, $reminder->today, $user->formats())) !== null;
        } catch (Throwable $exception) {
            $delivered = false;

            // The transport's own message can carry an address or the server's details, so only the kind of failure is logged.
            Log::warning('Reminder could not be sent.', [
                'household_id' => $household->id,
                'subscription_id' => $reminder->subscription->getKey(),
                'exception' => $exception::class,
            ]);
        }

        if (! $delivered) {
            SentReminder::release($reminder);
        }

        return $delivered;
    }
}
