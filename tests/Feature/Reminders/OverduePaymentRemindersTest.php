<?php

namespace Tests\Feature\Reminders;

use App\Actions\Payments\ConfirmPayment;
use App\Actions\Reminders\SendReminders;
use App\Enums\Connection;
use App\Enums\HouseholdRole;
use App\Enums\PaymentStatus;
use App\Enums\ReminderKind;
use App\Enums\SubscriptionStatus;
use App\Models\Payment;
use App\Models\SentReminder;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;
use Tests\Concerns\BuildsPayments;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * Reminders about Payments nobody has confirmed (Recorded mode): one on the first overdue day, at most one more a week
 * later while it is still unconfirmed, then no more. They go through the same gate, audience and ledger as every Reminder.
 *
 * The clock is fixed to 10:00 on 10 March 2027 in Amsterdam and moved with `on()`. These tests send through a real mailer
 * whose transport only collects messages: Mail::fake() would skip the gate.
 */
class OverduePaymentRemindersTest extends TestCase
{
    use BuildsPayments, BuildsSubscriptions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => ['transport' => 'array', 'host' => 'smtp.home.example'],
        ]);
        Mail::forgetMailers();

        $this->makeHousehold();
        $this->household->update(['tracking_mode' => 'recorded', 'recorded_since' => '2027-01-01']);
        $this->on('2027-03-10');
    }

    private function on(string $day, string $time = '10:00'): void
    {
        $this->travelTo(CarbonImmutable::parse("{$day} {$time}", 'Europe/Amsterdam'));
    }

    private function switchEmailOn(): void
    {
        $connections = app(Connections::class);
        $connections->makeAvailable(Connection::Email);
        $connections->confirm(Connection::Email, $this->household, $this->owner);
    }

    /**
     * @param  array<string, mixed>  $subscription
     */
    private function overdue(string $day, array $subscription = [], ?Subscription $of = null): Payment
    {
        $of ??= $this->subscription(['name' => 'Netflix', 'price_minor' => 1299, 'currency' => 'EUR', ...$subscription]);

        return Payment::factory()->create(['subscription_id' => $of->id, 'due_on' => $day]);
    }

    private function send(): int
    {
        return app(SendReminders::class)->handle();
    }

    /**
     * @return list<Email>
     */
    private function delivered(): array
    {
        return Mail::mailer()->getSymfonyTransport()->messages()->map(fn ($message) => $message->getOriginalMessage())->all();
    }

    /**
     * @return list<string>
     */
    private function recipients(): array
    {
        $to = array_map(fn (Email $email) => $email->getTo()[0]->getAddress(), $this->delivered());
        sort($to);

        return $to;
    }

    /**
     * @return list<string>
     */
    private function addressesOf(User ...$users): array
    {
        $addresses = array_map(fn (User $user) => $user->email, $users);
        sort($addresses);

        return $addresses;
    }

    public function test_the_first_reminder_goes_out_on_the_first_overdue_day_to_every_owner_and_the_holder(): void
    {
        $this->switchEmailOn();
        $secondOwner = $this->userWith(HouseholdRole::Owner);
        $holder = $this->userWith(HouseholdRole::Editor);
        $bystander = $this->userWith(HouseholdRole::Editor);
        $subscription = $this->subscription(['name' => 'Netflix', 'price_minor' => 1299, 'currency' => 'EUR', 'holder_id' => $this->memberOf($holder)->id]);
        $this->overdue('2027-03-09', of: $subscription);

        $this->assertSame(3, $this->send());
        $this->assertSame($this->addressesOf($this->owner, $secondOwner, $holder), $this->recipients());
        $this->assertNotContains($bystander->email, $this->recipients());
    }

    public function test_it_asks_in_plain_words_with_the_name_the_amount_and_the_day_and_links_to_the_subscription(): void
    {
        $this->switchEmailOn();
        $subscription = $this->subscription(['name' => 'Netflix', 'price_minor' => 1299, 'currency' => 'EUR']);
        $this->overdue('2027-03-03', of: $subscription);
        $this->on('2027-03-04');

        $this->send();

        $email = $this->delivered()[0];
        $url = route('subscriptions.show', ['current_household' => $this->household->ulid, 'subscription' => $subscription->id]);

        $this->assertSame('Netflix: did the payment of 3 March 2027 go through?', $email->getSubject());

        foreach ([$email->getTextBody(), $email->getHtmlBody()] as $body) {
            $this->assertStringContainsString('Payment of 12.99 EUR for Netflix was due on 3 March. Did it go through?', $body);
            $this->assertStringContainsString('12.99 EUR', $body);
            $this->assertStringContainsString('Due on', $body);
            $this->assertStringContainsString('3 March 2027', $body);
            $this->assertStringContainsString($url, $body);
        }
    }

    public function test_a_payment_due_today_is_not_told(): void
    {
        $this->switchEmailOn();
        $this->overdue('2027-03-10');

        $this->assertSame(0, $this->send());
    }

    public function test_each_run_after_the_first_sends_nothing_more(): void
    {
        $this->switchEmailOn();
        $this->overdue('2027-03-09');

        $this->assertSame(1, $this->send());
        $this->assertSame(0, $this->send());
        $this->on('2027-03-10', '15:00');
        $this->assertSame(0, $this->send());
        $this->on('2027-03-14');
        $this->assertSame(0, $this->send());
        $this->assertCount(1, $this->delivered());
    }

    public function test_one_follow_up_goes_out_a_week_after_the_first_while_it_is_unconfirmed_and_then_nothing_more(): void
    {
        $this->switchEmailOn();
        $this->overdue('2027-03-03', ['name' => 'Netflix']);
        $this->on('2027-03-04');

        $this->assertSame(1, $this->send());

        $this->on('2027-03-10');
        $this->assertSame(0, $this->send(), 'A week later is the 11th: nothing before it.');

        $this->on('2027-03-11');
        $this->assertSame(1, $this->send());
        $this->assertSame('Netflix: the payment of 3 March 2027 is still not confirmed', $this->delivered()[1]->getSubject());
        $this->assertStringContainsString('Payment of 12.99 EUR for Netflix, due on 3 March 2027, is still not confirmed. Did it go through?', $this->delivered()[1]->getTextBody());

        $this->assertSame(0, $this->send());

        foreach (['2027-03-12', '2027-03-17', '2027-04-30'] as $day) {
            $this->on($day);
            $this->assertSame(0, $this->send(), "Nothing follows the follow-up ({$day}).");
        }

        $this->assertCount(2, $this->delivered());
        $this->assertSame(
            [[ReminderKind::PaymentOverdue, '2027-03-03'], [ReminderKind::PaymentOverdueAgain, '2027-03-03']],
            SentReminder::query()->orderBy('id')->get()->map(fn (SentReminder $row) => [$row->kind, $row->event_date->format('Y-m-d')])->all(),
        );
    }

    public function test_a_payment_confirmed_before_the_follow_up_gets_no_follow_up(): void
    {
        $this->switchEmailOn();
        $payment = $this->overdue('2027-03-03');
        $this->on('2027-03-04');
        $this->send();

        app(ConfirmPayment::class)->paid($payment);

        $this->on('2027-03-11');
        $this->assertSame(0, $this->send());

        $skipped = $this->overdue('2027-03-04');
        $this->on('2027-03-05');
        $this->send();
        app(ConfirmPayment::class)->skip($skipped);
        $this->on('2027-03-12');
        $this->assertSame(0, $this->send());
        $this->assertCount(2, $this->delivered());
    }

    public function test_a_payment_that_is_put_back_to_due_is_asked_about_again_only_as_far_as_the_week_allows(): void
    {
        $this->switchEmailOn();
        $payment = $this->overdue('2027-03-03');
        $this->on('2027-03-04');
        $this->send();

        app(ConfirmPayment::class)->paid($payment);
        app(ConfirmPayment::class)->reopen($payment);

        $this->on('2027-03-11');
        $this->assertSame(1, $this->send(), 'The first went out and it is still unconfirmed, so its one follow-up is due.');
        $this->assertSame(0, $this->send());
    }

    public function test_a_first_reminder_that_could_not_be_sent_is_tried_again_for_a_week_and_then_dropped(): void
    {
        $this->overdue('2027-03-03');
        $this->on('2027-03-04');
        $this->assertSame(0, $this->send(), 'Email is off.');

        $this->switchEmailOn();
        $this->on('2027-03-08');
        $this->assertSame(1, $this->send(), 'Email came on on the 5th day overdue: told then, not before.');

        $late = $this->overdue('2027-03-01');
        $this->on('2027-03-09');
        $this->assertSame(0, $this->send(), 'Eight days overdue and never told: the first is no longer sent.');
        $this->assertSame(PaymentStatus::Due, $late->fresh()->status);

        $this->on('2027-03-10');
        $this->assertSame(0, $this->send(), 'The follow-up is only for those who were sent the first.');
    }

    public function test_an_owner_who_is_new_to_the_household_is_not_given_a_follow_up_for_what_they_were_never_asked_about(): void
    {
        $this->switchEmailOn();
        $this->overdue('2027-03-03');
        $this->on('2027-03-04');
        $this->send();

        $newcomer = $this->userWith(HouseholdRole::Owner);

        $this->on('2027-03-11');
        $this->send();

        $this->assertSame($this->addressesOf($this->owner, $this->owner), $this->recipients());
        $this->assertNotContains($newcomer->email, $this->recipients());
    }

    public function test_nothing_is_sent_for_a_household_in_projected_mode(): void
    {
        $this->switchEmailOn();
        $this->overdue('2027-03-09');
        $this->household->update(['tracking_mode' => 'projected']);

        $this->assertSame(0, $this->send());
        $this->assertSame(0, SentReminder::count());
    }

    public function test_switching_back_to_projected_stops_the_reminders_for_what_is_still_overdue(): void
    {
        $this->switchEmailOn();
        $this->overdue('2027-03-03');
        $this->on('2027-03-04');
        $this->assertSame(1, $this->send());

        $this->backToProjected();
        $this->on('2027-03-11');
        $this->assertSame(0, $this->send(), 'The follow-up is not sent in Projected mode.');

        $this->household->fresh()->update(['tracking_mode' => 'recorded']);
        $this->assertSame(1, $this->send(), 'Back in Recorded mode, what is still unconfirmed and inside its week is asked about again.');
    }

    public function test_a_user_with_an_unverified_address_is_not_told(): void
    {
        $this->switchEmailOn();
        $unverified = $this->userWith(HouseholdRole::Owner);
        $unverified->forceFill(['email_verified_at' => null])->save();
        $this->overdue('2027-03-09');

        $this->assertSame(1, $this->send());
        $this->assertSame($this->addressesOf($this->owner), $this->recipients());
    }

    public function test_a_holder_is_told_only_about_their_own_subscriptions(): void
    {
        $this->switchEmailOn();
        $holder = $this->userWith(HouseholdRole::Viewer);
        $this->overdue('2027-03-09', ['name' => 'Held by the viewer', 'holder_id' => $this->memberOf($holder)->id]);
        $this->overdue('2027-03-09', ['name' => 'Held by the owner']);

        $this->send();

        $forHolder = array_values(array_filter($this->delivered(), fn (Email $email) => $email->getTo()[0]->getAddress() === $holder->email));

        $this->assertCount(1, $forHolder);
        $this->assertStringContainsString('Held by the viewer', $forHolder[0]->getSubject());
    }

    public function test_an_owner_who_also_holds_the_subscription_is_told_once(): void
    {
        $this->switchEmailOn();
        $this->overdue('2027-03-09');

        $this->assertSame(1, $this->send());
    }

    public function test_nothing_is_sent_until_the_connection_is_on_and_once_it_is_the_reminder_goes(): void
    {
        $this->overdue('2027-03-09');

        $this->assertSame(0, $this->send());
        $this->assertSame(0, SentReminder::count(), 'A held-back reminder gives its claim back.');

        $this->switchEmailOn();

        $this->assertSame(1, $this->send());
    }

    public function test_consent_withdrawn_stops_the_reminders(): void
    {
        $this->switchEmailOn();
        $this->overdue('2027-03-09');
        app(Connections::class)->disable(Connection::Email, $this->household);

        $this->assertSame(0, $this->send());
        $this->assertSame([], $this->delivered());
    }

    public function test_each_recipient_reads_it_in_their_own_language(): void
    {
        $this->switchEmailOn();
        $dutch = $this->userWith(HouseholdRole::Owner);
        $dutch->update(['locale' => 'nl']);
        $this->overdue('2027-03-09');

        $this->send();

        $emails = [];

        foreach ($this->delivered() as $email) {
            $emails[$email->getTo()[0]->getAddress()] = $email;
        }

        $this->assertSame('Netflix: did the payment of 9 March 2027 go through?', $emails[$this->owner->email]->getSubject());
        $this->assertStringContainsString('Payment of 12.99 EUR for Netflix was due on 9 March. Did it go through?', $emails[$this->owner->email]->getTextBody());
        $this->assertNotSame($emails[$this->owner->email]->getSubject(), $emails[$dutch->email]->getSubject());
        $this->assertStringNotContainsString('Did it go through?', $emails[$dutch->email]->getTextBody());
        $this->assertSame('en', app()->getLocale());
    }

    public function test_the_overdue_payment_of_an_ended_subscription_is_still_asked_about(): void
    {
        $this->switchEmailOn();
        $this->overdue('2027-03-09', ['status' => SubscriptionStatus::Ended]);

        $this->assertSame(1, $this->send());
    }

    public function test_an_overdue_payment_does_not_stop_the_subscriptions_deadline_reminder(): void
    {
        $this->switchEmailOn();
        $subscription = $this->subscription(['name' => 'Netflix', 'price_minor' => 1299, 'currency' => 'EUR', 'renews_automatically' => false, 'next_payment_date' => '2027-03-12']);
        $this->overdue('2027-03-09', of: $subscription);

        $this->assertSame(2, $this->send());
        $this->assertEqualsCanonicalizing(
            ['Netflix: did the payment of 9 March 2027 go through?', 'Netflix: renew by 12 March 2027'],
            array_map(fn (Email $email) => $email->getSubject(), $this->delivered()),
        );
    }

    public function test_a_payment_older_than_both_reminders_is_left_alone(): void
    {
        $this->switchEmailOn();
        $this->overdue('2027-02-20');

        $this->assertSame(0, $this->send());
    }

    public function test_each_overdue_payment_is_asked_about_on_its_own(): void
    {
        $this->switchEmailOn();
        $subscription = $this->subscription(['name' => 'Netflix', 'price_minor' => 1299, 'currency' => 'EUR']);
        $this->overdue('2027-03-08', of: $subscription);
        $this->overdue('2027-03-09', of: $subscription);

        $this->assertSame(2, $this->send());
        $this->assertSame(0, $this->send());
    }
}
