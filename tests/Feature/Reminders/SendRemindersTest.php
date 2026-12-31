<?php

namespace Tests\Feature\Reminders;

use App\Actions\Households\AddUserToHousehold;
use App\Actions\Reminders\SendReminders;
use App\Enums\Connection;
use App\Enums\HouseholdRole;
use App\Enums\ReminderKind;
use App\Enums\SubscriptionStatus;
use App\Mail\ReminderMail;
use App\Models\Household;
use App\Models\Member;
use App\Models\SentReminder;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Connections;
use App\Support\NeedsAction;
use App\Support\ReminderAudience;
use App\Support\Reminders;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * Reminders are sent by `reminders:send`, once each, and only while the Household's email Connection is on at both
 * levels. The clock is fixed: it is 10:00 on 10 March 2027 in Amsterdam, and the Household's lead time is 3 days.
 *
 * These tests send through a real mailer whose transport only collects messages: Mail::fake() would skip the gate.
 */
class SendRemindersTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => ['transport' => 'array', 'host' => 'smtp.home.example'],
        ]);
        Mail::forgetMailers();

        $this->makeHousehold();
        $this->travelTo(CarbonImmutable::parse('2027-03-10 10:00', 'Europe/Amsterdam'));
    }

    private function switchEmailOn(?Household $household = null): void
    {
        $connections = app(Connections::class);
        $connections->makeAvailable(Connection::Email);
        $connections->confirm(Connection::Email, $household ?? $this->household, $this->owner);
    }

    /**
     * A Subscription that is paid on the day, at the price given, held by the Owner unless said otherwise.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function paidOn(string $date, array $attributes = []): Subscription
    {
        return $this->subscription([
            'name' => 'Netflix',
            'price_minor' => 1299,
            'currency' => 'EUR',
            'next_payment_date' => $date,
            'cycle_start_date' => '2027-01-'.substr($date, -2),
            ...$attributes,
        ]);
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
     * @return list<string> The addresses the delivered emails went to, sorted.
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

    public function test_nothing_is_sent_until_the_connection_is_on(): void
    {
        $this->paidOn('2027-03-11');

        $this->assertSame(0, $this->send());
        $this->assertSame([], $this->delivered());
        $this->assertSame(0, SentReminder::count());
    }

    public function test_nothing_is_sent_when_the_instance_admin_has_made_email_available_but_the_owner_has_not_switched_it_on(): void
    {
        app(Connections::class)->makeAvailable(Connection::Email);
        $this->paidOn('2027-03-11');

        $this->assertSame(0, $this->send());
        $this->assertSame([], $this->delivered());
    }

    public function test_nothing_is_sent_when_the_owner_switched_it_on_but_the_instance_admin_has_withdrawn_it(): void
    {
        $this->switchEmailOn();
        app(Connections::class)->makeUnavailable(Connection::Email);
        $this->paidOn('2027-03-11');

        $this->assertSame(0, $this->send());
        $this->assertSame([], $this->delivered());
        $this->assertSame(0, SentReminder::count());
    }

    public function test_nothing_is_sent_after_the_owner_switches_it_off(): void
    {
        $this->switchEmailOn();
        app(Connections::class)->disable(Connection::Email, $this->household);
        $this->paidOn('2027-03-11');

        $this->assertSame(0, $this->send());
        $this->assertSame([], $this->delivered());
    }

    public function test_nothing_is_sent_while_consent_is_stale_because_mail_points_at_a_new_server(): void
    {
        $this->switchEmailOn();
        config(['mail.mailers.smtp.host' => 'smtp.elsewhere.example']);
        $this->paidOn('2027-03-11');

        $this->assertSame(0, $this->send());
        $this->assertSame([], $this->delivered());
    }

    public function test_a_reminder_queued_before_consent_was_withdrawn_is_not_sent(): void
    {
        $this->switchEmailOn();
        $subscription = $this->paidOn('2027-03-11');
        Queue::fake();

        Mail::to($this->owner)->queue(new ReminderMail($this->household, $subscription, ReminderKind::Payment, $subscription->next_payment_date->toImmutable(), CarbonImmutable::parse('2027-03-10')));
        app(Connections::class)->disable(Connection::Email, $this->household);

        Queue::pushed(SendQueuedMailable::class)->first()->handle(app('mail.manager'));

        $this->assertSame([], $this->delivered());
    }

    public function test_consent_withdrawn_between_the_check_and_the_send_sends_nothing_and_records_nothing(): void
    {
        $this->switchEmailOn();
        $this->paidOn('2027-03-11');

        // The command's own check passes, then the mail asks again as it leaves, and consent is gone by then.
        $this->partialMock(Connections::class, fn ($mock) => $mock->shouldReceive('allows')->andReturn(true, false, false));

        $this->assertSame(0, $this->send());
        $this->assertSame([], $this->delivered());
        $this->assertSame(0, SentReminder::count(), 'A Reminder that did not leave must be sent when the connection is back.');
    }

    public function test_a_reminder_held_back_by_the_gate_is_sent_once_the_connection_is_back(): void
    {
        $this->paidOn('2027-03-11');

        $this->assertSame(0, $this->send());

        $this->switchEmailOn();

        $this->assertSame(1, $this->send());
        $this->assertSame($this->addressesOf($this->owner), $this->recipients());
    }

    public function test_one_household_with_email_on_does_not_send_for_another_with_it_off(): void
    {
        $other = Household::factory()->create(['timezone' => 'Europe/Amsterdam']);
        $this->switchEmailOn();
        $this->paidOn('2027-03-11');

        $otherOwner = User::factory()->create();
        app(AddUserToHousehold::class)->handle($other, $otherOwner, HouseholdRole::Owner);
        $this->subscription(['name' => 'Spotify', 'holder_id' => $this->memberOf($otherOwner, $other)->id, 'next_payment_date' => '2027-03-11', 'cycle_start_date' => '2027-02-11', 'price_minor' => 999], $other);

        $this->assertSame(1, $this->send());
        $this->assertSame($this->addressesOf($this->owner), $this->recipients());
    }

    public function test_every_owner_and_the_holder_are_told_and_nobody_else(): void
    {
        $this->switchEmailOn();
        $secondOwner = $this->userWith(HouseholdRole::Owner);
        $holder = $this->userWith(HouseholdRole::Editor);
        $bystander = $this->userWith(HouseholdRole::Editor);
        $this->paidOn('2027-03-11', ['holder_id' => $this->memberOf($holder)->id]);

        $this->assertSame(3, $this->send());
        $this->assertSame($this->addressesOf($this->owner, $secondOwner, $holder), $this->recipients());
        $this->assertNotContains($bystander->email, $this->recipients());
    }

    public function test_a_holder_without_an_owner_role_is_told_only_about_what_they_hold(): void
    {
        $this->switchEmailOn();
        $holder = $this->userWith(HouseholdRole::Viewer);
        $this->paidOn('2027-03-11', ['name' => 'Held by the viewer', 'holder_id' => $this->memberOf($holder)->id]);
        $this->paidOn('2027-03-12', ['name' => 'Held by the owner']);

        $this->send();

        $forHolder = array_values(array_filter($this->delivered(), fn (Email $email) => $email->getTo()[0]->getAddress() === $holder->email));

        $this->assertCount(1, $forHolder);
        $this->assertStringContainsString('Held by the viewer', $forHolder[0]->getSubject());
    }

    public function test_a_user_who_has_not_verified_their_email_is_not_sent_anything(): void
    {
        $this->switchEmailOn();
        $unverified = $this->userWith(HouseholdRole::Owner);
        $unverified->forceFill(['email_verified_at' => null])->save();
        $this->paidOn('2027-03-11');

        $this->assertSame(1, $this->send());
        $this->assertSame($this->addressesOf($this->owner), $this->recipients());
    }

    public function test_an_owner_who_also_holds_the_subscription_is_told_once(): void
    {
        $this->switchEmailOn();
        $this->paidOn('2027-03-11', ['holder_id' => $this->memberOf($this->owner)->id]);

        $this->assertSame(1, $this->send());
    }

    public function test_a_holder_who_is_not_a_user_leaves_the_owners_to_be_told(): void
    {
        $this->switchEmailOn();
        $guest = Member::factory()->create(['household_id' => $this->household->id, 'user_id' => null]);
        $this->paidOn('2027-03-11', ['holder_id' => $guest->id]);

        $this->assertSame(1, $this->send());
        $this->assertSame($this->addressesOf($this->owner), $this->recipients());
    }

    public function test_running_the_command_twice_sends_each_reminder_once(): void
    {
        $this->switchEmailOn();
        $this->userWith(HouseholdRole::Owner);
        $this->paidOn('2027-03-11');

        $this->assertSame(0, Artisan::call('reminders:send'));
        $this->assertCount(2, $this->delivered());

        Artisan::call('reminders:send');
        $this->travelTo(CarbonImmutable::parse('2027-03-10 18:00', 'Europe/Amsterdam'));
        Artisan::call('reminders:send');

        $this->assertCount(2, $this->delivered());
        $this->assertSame(2, SentReminder::count());
    }

    public function test_two_runs_at_once_cannot_both_send_a_reminder(): void
    {
        $this->switchEmailOn();
        $this->paidOn('2027-03-11');

        // The other run claims it between this one deciding and sending.
        $reminder = (new Reminders(new NeedsAction))->due(
            $this->household->subscriptions()->get(),
            app(ReminderAudience::class)->of($this->household),
            $this->household->today(),
            3,
        )[0];
        $this->assertTrue(SentReminder::claim($reminder));

        $this->assertSame(0, $this->send());
        $this->assertSame([], $this->delivered());
    }

    public function test_editing_the_lead_time_never_sends_a_reminder_again(): void
    {
        $this->switchEmailOn();
        $this->paidOn('2027-03-12');

        $this->send();
        $this->assertCount(1, $this->delivered());

        foreach ([7, 1, 14, 3] as $days) {
            $this->household->update(['reminder_lead_days' => $days]);
            $this->send();
        }

        $this->assertCount(1, $this->delivered());
    }

    public function test_a_longer_lead_time_brings_a_reminder_earlier(): void
    {
        $this->switchEmailOn();
        $this->paidOn('2027-03-15');

        $this->assertSame(0, $this->send());

        $this->household->update(['reminder_lead_days' => 7]);

        $this->assertSame(1, $this->send());
    }

    public function test_a_payment_that_moves_to_a_new_date_is_a_new_reminder(): void
    {
        $this->switchEmailOn();
        $subscription = $this->paidOn('2027-03-11');
        $this->send();

        $this->travelTo(CarbonImmutable::parse('2027-04-09 10:00', 'Europe/Amsterdam'));
        $subscription->update(['next_payment_date' => '2027-04-11']);
        $this->send();

        $this->assertCount(2, $this->delivered());
    }

    public function test_nothing_is_sent_for_ended_subscriptions_or_dates_that_have_passed(): void
    {
        $this->switchEmailOn();
        $this->paidOn('2027-03-11', ['status' => SubscriptionStatus::Ended, 'ends_on' => '2027-03-01']);
        $this->paidOn('2027-03-09');
        $this->paidOn('2027-03-05', ['renews_automatically' => false]);
        $this->paidOn('2027-03-11', ['status' => SubscriptionStatus::Cancelled, 'ends_on' => '2027-03-12']);

        $this->assertSame(0, $this->send());
    }

    public function test_only_the_days_inside_the_lead_time_are_sent(): void
    {
        $this->switchEmailOn();
        $this->paidOn('2027-03-13', ['name' => 'In reach']);
        $this->paidOn('2027-03-14', ['name' => 'Out of reach']);

        $this->send();

        $this->assertCount(1, $this->delivered());
        $this->assertStringContainsString('In reach', $this->delivered()[0]->getSubject());
    }

    public function test_reminders_are_not_sent_before_the_households_morning(): void
    {
        $this->switchEmailOn();
        $this->paidOn('2027-03-11');

        $this->travelTo(CarbonImmutable::parse('2027-03-10 07:59', 'Europe/Amsterdam'));
        $this->assertSame(0, $this->send());

        $this->travelTo(CarbonImmutable::parse('2027-03-10 08:00', 'Europe/Amsterdam'));
        $this->assertSame(1, $this->send());
    }

    public function test_each_household_is_judged_on_its_own_day_and_hour(): void
    {
        $this->household->update(['timezone' => 'Asia/Jakarta']);
        $this->switchEmailOn();
        $this->paidOn('2027-03-13');

        // 20:30 in Amsterdam is already 02:30 the next morning in Jakarta: too early there.
        $this->travelTo(CarbonImmutable::parse('2027-03-10 20:30', 'Europe/Amsterdam'));
        $this->assertSame(0, $this->send());

        // Four hours later (08:30 in Jakarta on the 11th) the payment on the 13th is two days off.
        $this->travelTo(CarbonImmutable::parse('2027-03-11 02:30', 'Europe/Amsterdam'));
        $this->assertSame(1, $this->send());
    }

    public function test_the_reminder_names_the_subscription_the_amount_and_the_date_and_links_to_it(): void
    {
        $this->switchEmailOn();
        $subscription = $this->paidOn('2027-03-12');

        $this->send();

        $email = $this->delivered()[0];
        $url = route('subscriptions.show', ['current_household' => $this->household->ulid, 'subscription' => $subscription->id]);

        $this->assertSame('Netflix: payment on 12 March 2027', $email->getSubject());

        foreach ([$email->getTextBody(), $email->getHtmlBody()] as $body) {
            $this->assertStringContainsString('Netflix', $body);
            $this->assertStringContainsString('12.99 EUR', $body);
            $this->assertStringContainsString('12 March 2027', $body);
            $this->assertStringContainsString($url, $body);
        }
    }

    public function test_the_amount_is_the_price_valid_on_the_day_of_the_payment(): void
    {
        $this->switchEmailOn();
        $subscription = $this->paidOn('2027-03-12');
        $subscription->prices()->create(['household_id' => $this->household->id, 'effective_from' => '2027-03-11', 'price_minor' => 1599, 'currency' => 'EUR']);

        $this->send();

        $this->assertStringContainsString('15.99 EUR', $this->delivered()[0]->getTextBody());
        $this->assertStringNotContainsString('12.99', $this->delivered()[0]->getTextBody());
    }

    public function test_a_subscription_that_does_not_renew_by_itself_says_renew_by_and_not_payment_on(): void
    {
        $this->switchEmailOn();
        $this->paidOn('2027-03-12', ['renews_automatically' => false]);

        $this->send();

        $email = $this->delivered()[0];

        $this->assertSame('Netflix: renew by 12 March 2027', $email->getSubject());

        foreach ([$email->getTextBody(), $email->getHtmlBody()] as $body) {
            $this->assertStringContainsStringIgnoringCase('renew by', $body);
            $this->assertStringNotContainsStringIgnoringCase('payment on', $body);
            $this->assertStringNotContainsString('00:00:00', $body, 'The date must be written for a person.');
        }

        $this->assertStringContainsString('Renew by: 12 March 2027', $email->getTextBody());
        $this->assertMatchesRegularExpression('#Renew by</th>\s*<td>12 March 2027</td>#', $email->getHtmlBody());
    }

    public function test_cancel_by_deadlines_trial_ends_and_resumptions_are_each_reminded_once(): void
    {
        $this->switchEmailOn();
        Subscription::factory()->trial('2027-03-12', '2027-03-11')->create(['household_id' => $this->household->id, 'holder_id' => $this->memberOf($this->owner)->id, 'category_id' => $this->household->fallbackCategory()->id, 'name' => 'Trial cancel', 'price_minor' => 500]);
        Subscription::factory()->trial('2027-03-11', '2027-03-08')->create(['household_id' => $this->household->id, 'holder_id' => $this->memberOf($this->owner)->id, 'category_id' => $this->household->fallbackCategory()->id, 'name' => 'Trial ends', 'price_minor' => 700]);
        $this->paidOn('2027-04-20', ['name' => 'Commitment', 'commitment_ends_on' => '2027-03-13']);
        $this->paidOn('2027-04-20', ['name' => 'Back soon', 'status' => SubscriptionStatus::Paused, 'resume_on' => '2027-03-11']);

        $this->send();
        $this->send();

        $subjects = array_map(fn (Email $email) => $email->getSubject(), $this->delivered());
        sort($subjects);

        $this->assertSame([
            'Back soon: starts again on 11 March 2027',
            'Commitment: cancel by 13 March 2027',
            'Trial cancel: cancel by 11 March 2027',
            'Trial ends: free trial ends on 11 March 2027',
        ], $subjects);
    }

    public function test_a_trial_that_will_not_be_charged_shows_no_amount(): void
    {
        $this->switchEmailOn();
        Subscription::factory()->trial('2027-03-12', converts: false)->create(['household_id' => $this->household->id, 'holder_id' => $this->memberOf($this->owner)->id, 'category_id' => $this->household->fallbackCategory()->id, 'name' => 'Free for now', 'price_minor' => 500]);

        $this->send();

        $this->assertCount(1, $this->delivered());
        $this->assertStringNotContainsString('5.00', $this->delivered()[0]->getTextBody());
        $this->assertStringContainsString('you will not be charged', $this->delivered()[0]->getTextBody());
    }

    public function test_each_recipient_reads_it_in_their_own_language(): void
    {
        $this->switchEmailOn();
        $dutch = $this->userWith(HouseholdRole::Owner);
        $dutch->update(['locale' => 'nl']);
        $french = $this->userWith(HouseholdRole::Owner);
        $french->update(['locale' => 'fr']);
        $this->paidOn('2027-03-12');

        $this->send();

        $subjects = [];

        foreach ($this->delivered() as $email) {
            $subjects[$email->getTo()[0]->getAddress()] = $email->getSubject();
        }

        $this->assertSame('Netflix: betaling op 12 maart 2027', $subjects[$dutch->email]);
        $this->assertSame('Netflix : paiement le 12 mars 2027', $subjects[$french->email]);
        $this->assertSame('Netflix: payment on 12 March 2027', $subjects[$this->owner->email]);
        $this->assertSame('en', app()->getLocale(), 'Sending must leave the current language as it was.');
    }

    public function test_a_reminder_has_text_and_simple_html_and_nothing_that_phones_home(): void
    {
        $this->switchEmailOn();
        $this->paidOn('2027-03-12');

        $this->send();

        $email = $this->delivered()[0];
        $html = $email->getHtmlBody();

        $this->assertNotEmpty($email->getTextBody());
        $this->assertNotEmpty($html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<link', $html);
        $this->assertSame([], array_filter($email->getAttachments()));

        // The only address in it is the app's own, in the link to the Subscription.
        preg_match_all('#https?://[^\s"\'<>]+#', $html.$email->getTextBody(), $matches);
        foreach ($matches[0] as $url) {
            $this->assertStringStartsWith(rtrim(config('app.url'), '/'), $url);
        }
    }

    public function test_a_subscription_name_with_markup_is_escaped_in_the_html(): void
    {
        $this->switchEmailOn();
        $this->paidOn('2027-03-12', ['name' => '<b>Bold</b> & co']);

        $this->send();

        $this->assertStringContainsString('&lt;b&gt;Bold&lt;/b&gt; &amp; co', $this->delivered()[0]->getHtmlBody());
        $this->assertStringContainsString('<b>Bold</b> & co', $this->delivered()[0]->getTextBody());
    }

    public function test_nothing_goes_through_the_queue_so_no_message_waits_in_a_table(): void
    {
        $this->switchEmailOn();
        $this->paidOn('2027-03-11');
        Queue::fake();

        $this->send();

        Queue::assertNothingPushed();
        $this->assertCount(1, $this->delivered());
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_a_mail_server_that_fails_is_retried_later_and_logs_no_message(): void
    {
        $this->switchEmailOn();
        $this->paidOn('2027-03-11', ['name' => 'Very Private Service']);

        Mail::extend('refusing', fn () => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                throw new TransportException('Server smtp.home.example refused '.$message->getEnvelope()->getRecipients()[0]->getAddress().' for Very Private Service');
            }

            public function __toString(): string
            {
                return 'refusing';
            }
        });
        config(['mail.mailers.smtp' => ['transport' => 'refusing', 'host' => 'smtp.home.example']]);
        Mail::forgetMailers();
        Log::spy();

        $this->assertSame(0, $this->send());
        $this->assertSame(0, SentReminder::count(), 'A Reminder that was not sent must be tried again.');

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $message === 'Reminder could not be sent.'
            && $context['household_id'] === $this->household->id
            && ! str_contains(json_encode($context), $this->owner->email)
            && ! str_contains(json_encode($context), 'Very Private Service'));

        config(['mail.mailers.smtp' => ['transport' => 'array', 'host' => 'smtp.home.example']]);
        Mail::forgetMailers();

        $this->assertSame(1, $this->send());
    }

    public function test_the_ledger_holds_ids_a_kind_and_a_date_and_nothing_readable(): void
    {
        $this->switchEmailOn();
        $subscription = $this->paidOn('2027-03-11', ['name' => 'Very Private Service']);

        $this->send();

        $row = (array) DB::table('reminders_sent')->first();

        $this->assertSame(['id', 'subscription_id', 'kind', 'event_date', 'user_id', 'sent_at'], array_keys($row));
        $this->assertSame($subscription->id, $row['subscription_id']);
        $this->assertSame('payment', $row['kind']);
        $this->assertStringStartsWith('2027-03-11', $row['event_date']);
        $this->assertStringNotContainsString('Very Private Service', json_encode($row));
    }

    public function test_deleting_a_subscription_takes_its_ledger_rows_with_it(): void
    {
        $this->switchEmailOn();
        $subscription = $this->paidOn('2027-03-11');
        $this->send();

        $subscription->delete();

        $this->assertSame(0, SentReminder::count());
    }

    public function test_the_command_is_scheduled_hourly_without_overlapping(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains($event->command, 'reminders:send'));

        $this->assertNotNull($event, 'reminders:send must be on the schedule.');
        $this->assertSame('0 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }

    public function test_the_command_reports_how_many_it_sent(): void
    {
        $this->switchEmailOn();
        $this->paidOn('2027-03-11');

        $this->artisan('reminders:send')->expectsOutputToContain('Sent 1 Reminder(s).')->assertExitCode(0);
    }
}
