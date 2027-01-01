<?php

namespace Tests\Feature\Logos;

use App\Actions\Households\AddUserToHousehold;
use App\Enums\Connection;
use App\Enums\ConnectionState;
use App\Enums\HouseholdRole;
use App\Models\Household;
use App\Models\HouseholdConnection;
use App\Models\User;
use App\Support\Connections;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Fetching a website's icon is a Connection that carries Household data: the Instance Admin makes it available (off by
 * default), an Owner switches it on after reading the Disclosure, and the consent expires when the Disclosure changes.
 * It reuses the gate of email (ADR 0007), so these tests hold it to the same rules.
 */
class WebsiteIconConnectionTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->household = Household::factory()->withUser($this->owner, HouseholdRole::Owner)->create();
    }

    private function page(?User $as = null): Testable
    {
        return Livewire::actingAs($as ?? $this->owner)->test('pages::households.connections', ['household' => $this->household]);
    }

    private function admin(): Testable
    {
        return Livewire::actingAs(User::factory()->instanceAdmin()->create())->test('pages::admin.connections');
    }

    public function test_it_is_off_until_the_instance_admin_makes_it_available(): void
    {
        $connections = app(Connections::class);

        $this->assertFalse($connections->isAvailable(Connection::WebsiteIcon));
        $this->assertSame(ConnectionState::Unavailable, $connections->stateFor(Connection::WebsiteIcon, $this->household));
        $this->assertFalse($connections->allows(Connection::WebsiteIcon, $this->household));

        $this->page()
            ->assertSet('iconState', ConnectionState::Unavailable)
            ->assertSee(__('Your Instance Admin has not made website icons available.'))
            ->set('iconConfirmed', true)
            ->call('enableIcon')
            ->assertSet('iconState', ConnectionState::Unavailable);

        $this->assertSame(0, HouseholdConnection::count());
    }

    public function test_the_admin_making_it_available_is_not_enough(): void
    {
        $this->admin()->assertSet('iconAvailable', false)->call('makeIconAvailable')->assertSet('iconAvailable', true);

        $this->assertTrue(app(Connections::class)->isAvailable(Connection::WebsiteIcon));
        $this->assertFalse(app(Connections::class)->allows(Connection::WebsiteIcon, $this->household));
        $this->assertSame(ConnectionState::Off, app(Connections::class)->stateFor(Connection::WebsiteIcon, $this->household));
    }

    public function test_the_admin_making_it_available_does_not_make_email_available(): void
    {
        $this->admin()->call('makeIconAvailable');

        $this->assertFalse(app(Connections::class)->isAvailable(Connection::Email));
    }

    public function test_the_owner_reads_plainly_that_the_address_is_sent_to_that_site_before_switching_it_on(): void
    {
        app(Connections::class)->makeAvailable(Connection::WebsiteIcon);

        $this->page()
            ->assertSet('iconState', ConnectionState::Off)
            ->assertSeeHtml('data-test="disclosure-website-icon"')
            ->assertSee(__('The web address of a Subscription goes to that website. Only the site is asked, not the page, and nothing else is sent: no name, no price, no notes, no cookies and no login. The website also sees the internet address of this server.'));
    }

    public function test_it_is_not_switched_on_without_the_confirmation(): void
    {
        app(Connections::class)->makeAvailable(Connection::WebsiteIcon);

        $this->page()
            ->call('enableIcon')
            ->assertHasErrors('iconConfirmed')
            ->assertSet('iconState', ConnectionState::Off);

        $this->assertSame(0, HouseholdConnection::count());
    }

    public function test_the_two_forms_do_not_speak_for_each_other(): void
    {
        app(Connections::class)->makeAvailable(Connection::WebsiteIcon);

        $html = $this->page()->call('enableIcon')->html();

        $this->assertStringContainsString('iconConfirmed', $html);
        $this->assertSame(1, substr_count($html, 'data-error-summary'), 'Only the form that failed announces a problem.');
    }

    public function test_with_the_confirmation_it_is_on_and_what_was_confirmed_is_recorded(): void
    {
        app(Connections::class)->makeAvailable(Connection::WebsiteIcon);

        $this->page()
            ->set('iconConfirmed', true)
            ->call('enableIcon')
            ->assertHasNoErrors()
            ->assertSet('iconState', ConnectionState::On)
            ->assertSet('iconSwitchedOn', true)
            ->assertSee(__('Saved.'));

        $consent = HouseholdConnection::sole();
        $this->assertSame(Connection::WebsiteIcon, $consent->connection);
        $this->assertSame($this->owner->id, $consent->enabled_by_user_id);
        $this->assertSame(Connection::WebsiteIcon->disclosureVersion(), $consent->confirmed_version);
        $this->assertTrue(app(Connections::class)->allows(Connection::WebsiteIcon, $this->household));
    }

    public function test_only_an_owner_switches_it_on(): void
    {
        app(Connections::class)->makeAvailable(Connection::WebsiteIcon);

        foreach ([HouseholdRole::Editor, HouseholdRole::Viewer] as $role) {
            $member = User::factory()->create();
            app(AddUserToHousehold::class)->handle($this->household, $member, $role);

            $this->page($member)->assertForbidden();
        }
    }

    public function test_switching_it_on_leaves_email_as_it_was_and_the_other_way_round(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.home.example']);
        app(Connections::class)->makeAvailable(Connection::Email);
        app(Connections::class)->makeAvailable(Connection::WebsiteIcon);

        $this->page()->set('iconConfirmed', true)->call('enableIcon');

        $this->assertTrue(app(Connections::class)->allows(Connection::WebsiteIcon, $this->household));
        $this->assertFalse(app(Connections::class)->allows(Connection::Email, $this->household));

        $this->page()->set('confirmed', true)->call('enable');

        $this->assertTrue(app(Connections::class)->allows(Connection::Email, $this->household));

        $this->page()->call('disableIcon');

        $this->assertTrue(app(Connections::class)->allows(Connection::Email, $this->household));
        $this->assertFalse(app(Connections::class)->allows(Connection::WebsiteIcon, $this->household));
    }

    public function test_the_owner_can_switch_it_off_even_after_the_admin_withdraws_it(): void
    {
        app(Connections::class)->makeAvailable(Connection::WebsiteIcon);
        $this->page()->set('iconConfirmed', true)->call('enableIcon');

        app(Connections::class)->makeUnavailable(Connection::WebsiteIcon);

        $this->assertFalse(app(Connections::class)->allows(Connection::WebsiteIcon, $this->household));

        $this->page()
            ->assertSet('iconState', ConnectionState::Unavailable)
            ->assertSet('iconSwitchedOn', true)
            ->call('disableIcon')
            ->assertSet('iconSwitchedOn', false);

        $this->assertSame(0, HouseholdConnection::count());
    }

    public function test_the_choices_made_are_kept_when_the_admin_withdraws_and_restores_it(): void
    {
        app(Connections::class)->makeAvailable(Connection::WebsiteIcon);
        $this->page()->set('iconConfirmed', true)->call('enableIcon');

        app(Connections::class)->makeUnavailable(Connection::WebsiteIcon);
        app(Connections::class)->makeAvailable(Connection::WebsiteIcon);

        $this->assertTrue(app(Connections::class)->allows(Connection::WebsiteIcon, $this->household));
    }

    public function test_consent_to_an_older_disclosure_ends_until_the_owner_confirms_again(): void
    {
        app(Connections::class)->makeAvailable(Connection::WebsiteIcon);
        $this->page()->set('iconConfirmed', true)->call('enableIcon');

        // A release changed what is sent: the version the Owner confirmed is now an old one.
        HouseholdConnection::query()->update(['confirmed_version' => Connection::WebsiteIcon->disclosureVersion() - 1]);

        $this->assertFalse(app(Connections::class)->allows(Connection::WebsiteIcon, $this->household));

        $page = $this->page()
            ->assertSet('iconState', ConnectionState::ConfirmAgain)
            ->assertSee(__('Website icons are paused until you confirm again. What is sent has changed since you confirmed.'));

        $page->call('enableIcon')->assertHasErrors('iconConfirmed');
        $page->set('iconConfirmed', true)->call('enableIcon')->assertSet('iconState', ConnectionState::On);

        $this->assertTrue(app(Connections::class)->allows(Connection::WebsiteIcon, $this->household));
    }

    public function test_a_different_mail_server_does_not_pause_it_because_it_does_not_use_one(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.home.example']);
        app(Connections::class)->makeAvailable(Connection::WebsiteIcon);
        $this->page()->set('iconConfirmed', true)->call('enableIcon');

        config(['mail.mailers.smtp.host' => 'smtp.elsewhere.example']);

        $this->assertTrue(app(Connections::class)->allows(Connection::WebsiteIcon, $this->household));

        config(['mail.default' => 'log']);

        $this->assertTrue(app(Connections::class)->allows(Connection::WebsiteIcon, $this->household), 'No mail is needed to fetch an icon.');
    }

    public function test_the_admin_counts_households_and_never_sees_which(): void
    {
        app(Connections::class)->makeAvailable(Connection::WebsiteIcon);

        $second = Household::factory()->withUser(User::factory()->create(), HouseholdRole::Owner)->create();
        app(Connections::class)->confirm(Connection::WebsiteIcon, $this->household, $this->owner);
        app(Connections::class)->confirm(Connection::WebsiteIcon, $second, $this->owner);
        HouseholdConnection::where('household_id', $second->id)->update(['confirmed_version' => 0]);

        $admin = $this->admin()
            ->assertSet('iconHouseholdsOn', 1)
            ->assertSet('iconHouseholdsWaiting', 1)
            ->assertSee(__('Website icons'));

        $this->assertStringNotContainsString($this->household->name, $admin->html());
    }

    public function test_the_admin_can_withdraw_it_again(): void
    {
        $this->admin()->call('makeIconAvailable')->call('makeIconUnavailable')->assertSet('iconAvailable', false);

        $this->assertFalse(app(Connections::class)->isAvailable(Connection::WebsiteIcon));
    }

    public function test_the_admin_page_keeps_email_and_website_icons_apart(): void
    {
        $this->admin()
            ->assertSeeHtml('data-test="connection-email"')
            ->assertSeeHtml('data-test="connection-website-icon"')
            ->assertSeeHtml('data-test="website-icon-state"');
    }

    public function test_switching_it_on_or_off_is_logged_with_who_and_where_but_never_with_content(): void
    {
        app(Connections::class)->makeAvailable(Connection::WebsiteIcon);
        Log::spy();

        $this->page()->set('iconConfirmed', true)->call('enableIcon')->call('disableIcon');

        foreach (['enabled', 'disabled'] as $action) {
            Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context) => $message === 'Household connection changed.'
                && $context === [
                    'household_id' => $this->household->id,
                    'connection' => 'website-icon',
                    'action' => $action,
                    'user_id' => $this->owner->id,
                ])->once();
        }
    }
}
