<?php

namespace Tests\Feature\Localisation;

use App\Actions\Reminders\SendReminders;
use App\Data\NeedsActionItem;
use App\Enums\Connection;
use App\Enums\DateFormat;
use App\Enums\HouseholdRole;
use App\Enums\NeedsActionKind;
use App\Enums\NumberFormat;
use App\Enums\ReminderKind;
use App\Enums\TimeFormat;
use App\Enums\WeekStart;
use App\Mail\InvitationMail;
use App\Mail\ReminderMail;
use App\Models\User;
use App\Support\Connections;
use App\ValueObjects\Formats;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Symfony\Component\Mime\Email;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * Money and dates read in the person's own formats on every screen and in every email, and in no export: a file is for
 * other programs and keeps ISO dates and plain decimals whoever downloads it.
 */
class FormatsEverywhereTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->travelTo(CarbonImmutable::parse('2027-03-10 10:00', 'Europe/Amsterdam'));
    }

    private function netflix(): void
    {
        $this->subscription([
            'name' => 'Netflix',
            'price_minor' => 123456,
            'currency' => 'EUR',
            'next_payment_date' => '2027-03-12',
            'cycle_start_date' => '2027-01-12',
        ]);
    }

    public function test_the_subscription_list_and_page_read_in_the_users_formats(): void
    {
        $this->netflix();
        $this->owner->update(['number_format' => 'comma-point', 'date_format' => 'mdy']);

        $this->actingAs($this->owner)->get(route('subscriptions.index', $this->household))
            ->assertOk()
            ->assertSee('1,234.56 EUR')
            ->assertSee('March 12, 2027')
            ->assertDontSee('12 March 2027');
    }

    public function test_the_same_subscription_reads_differently_for_someone_else(): void
    {
        $this->netflix();
        $this->owner->update(['number_format' => 'comma-point', 'date_format' => 'mdy']);
        $other = $this->userWith(HouseholdRole::Owner);
        $other->update(['number_format' => 'point-comma', 'date_format' => 'ymd']);

        $this->actingAs($other)->get(route('subscriptions.index', $this->household))
            ->assertOk()
            ->assertSee('1.234,56 EUR')
            ->assertSee('2027-03-12');
    }

    public function test_a_user_who_chose_nothing_reads_as_their_language_does(): void
    {
        $this->netflix();
        $this->owner->update(['locale' => 'nl']);

        $this->actingAs($this->owner)->get(route('subscriptions.index', $this->household))
            ->assertOk()
            ->assertSee('1.234,56 EUR')
            ->assertSee('12 maart 2027');
    }

    public function test_the_dashboard_reads_in_the_users_formats(): void
    {
        $this->netflix();
        $this->owner->update(['number_format' => 'space-comma', 'date_format' => 'dmy-numeric']);

        Livewire::actingAs($this->owner)->test('pages::dashboard', ['current_household' => $this->household])
            ->assertSee("1\u{202F}234,56 EUR")
            ->assertSee('from 01/03 to 31/03/2027')
            ->assertSee('31/03/2027');
    }

    public function test_a_reminder_reads_in_the_formats_of_its_recipient_not_of_whoever_sends_it(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'array', 'host' => 'smtp.home.example']]);
        Mail::forgetMailers();
        $connections = app(Connections::class);
        $connections->makeAvailable(Connection::Email);
        $connections->confirm(Connection::Email, $this->household, $this->owner);

        $this->netflix();
        $this->owner->update(['number_format' => 'comma-point', 'date_format' => 'ymd']);
        $dutch = $this->userWith(HouseholdRole::Owner);
        $dutch->update(['locale' => 'nl']);
        $custom = $this->userWith(HouseholdRole::Owner);
        $custom->update(['locale' => 'nl', 'number_format' => 'comma-point', 'date_format' => 'mdy']);

        // The command runs with nobody signed in and in the instance's language.
        $this->assertSame(3, app(SendReminders::class)->handle());

        $emails = [];

        foreach (Mail::mailer()->getSymfonyTransport()->messages() as $message) {
            /** @var Email $email */
            $email = $message->getOriginalMessage();
            $emails[$email->getTo()[0]->getAddress()] = $email;
        }

        $this->assertSame('Netflix: payment on 2027-03-12', $emails[$this->owner->email]->getSubject());
        $this->assertStringContainsString('1,234.56 EUR', $emails[$this->owner->email]->getTextBody());
        $this->assertStringContainsString('2027-03-12', $emails[$this->owner->email]->getHtmlBody());

        $this->assertSame('Netflix: betaling op 12 maart 2027', $emails[$dutch->email]->getSubject());
        $this->assertStringContainsString('1.234,56 EUR', $emails[$dutch->email]->getTextBody());

        $this->assertSame('Netflix: betaling op maart 12, 2027', $emails[$custom->email]->getSubject());
        $this->assertStringContainsString('1,234.56 EUR', $emails[$custom->email]->getTextBody());
    }

    public function test_an_export_is_the_same_whatever_formats_the_downloader_reads_in(): void
    {
        $this->netflix();
        $this->owner->update(['locale' => 'nl', 'number_format' => 'point-comma', 'date_format' => 'mdy-numeric', 'time_format' => '12h']);

        $json = $this->actingAs($this->owner)
            ->get(route('households.export.download', [$this->household, 'json']).'?scope=visible')
            ->assertOk()->streamedContent();
        $subscription = json_decode($json, true, flags: JSON_THROW_ON_ERROR)['subscriptions'][0];

        $this->assertSame('1234.56', $subscription['price']);
        $this->assertSame('2027-03-12', $subscription['next_payment_date']);
        $this->assertStringContainsString('"exported_at"', $json);
        $this->assertMatchesRegularExpression('/"exported_at": ?"\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z"/', $json);
    }

    public function test_an_invitation_reads_its_last_day_in_the_formats_of_whoever_reads_it(): void
    {
        $this->netflix();
        $user = User::factory()->create(['date_format' => 'ymd']);

        $invite = $this->household->invites()->create([
            'email' => 'friend@example.test',
            'token_hash' => hash('sha256', 'a-token'),
            'role' => HouseholdRole::Viewer,
            'expires_at' => CarbonImmutable::parse('2027-03-20 12:00', 'UTC'),
        ]);

        $this->assertSame('20 March 2027', $invite->fresh()->lastDay());

        $this->actingAs($user);
        $this->assertSame('2027-03-20', $invite->fresh()->lastDay());

        // An email goes to someone with no account: it reads in the language's own habits, not the sender's choices.
        $this->assertStringContainsString('20 March 2027', (new InvitationMail($invite->fresh(), 'https://example.test/invite'))->render());
    }

    public function test_an_overdue_payment_says_its_amount_and_day_in_the_formats_it_was_given(): void
    {
        $this->netflix();
        $subscription = $this->household->subscriptions()->firstOrFail();
        $formats = new Formats('en', NumberFormat::PointThenComma, DateFormat::YearMonthDay, WeekStart::Monday, TimeFormat::TwentyFourHour);
        $day = CarbonImmutable::parse('2027-03-03');

        $item = new NeedsActionItem(NeedsActionKind::PaymentOverdue, $subscription, $day, CarbonImmutable::parse('2027-03-10'), [], $formats);

        $this->assertSame('Payment of 1.234,56 EUR for Netflix was due on 03-03. Did it go through?', $item->reason());

        $mail = new ReminderMail($this->household, $subscription, ReminderKind::PaymentOverdueAgain, $day, CarbonImmutable::parse('2027-03-10'), $formats);
        $this->assertStringContainsString('Payment of 1.234,56 EUR for Netflix, due on 2027-03-03, is still not confirmed.', $mail->render());
    }
}
