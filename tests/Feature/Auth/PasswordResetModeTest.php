<?php

namespace Tests\Feature\Auth;

use App\Enums\PasswordResetMode;
use App\Models\User;
use App\Support\PasswordResets;
use App\Support\PlatformSettings;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * An Instance Admin chooses how forgotten passwords are handled (ADR 0025): by email, or by asking the instance
 * operator. The choice shows on the public page, and in the second case nothing is sent and nothing is revealed.
 */
class PasswordResetModeTest extends TestCase
{
    use RefreshDatabase;

    private const OPERATOR_MESSAGE = 'This server does not send password reset emails.';

    public function test_while_email_works_and_nobody_chose_otherwise_a_reset_link_is_emailed_as_before(): void
    {
        Notification::fake();
        $this->emailIsSetUp();
        $user = User::factory()->create();

        $this->assertSame(PasswordResetMode::SelfService, app(PasswordResets::class)->mode());

        $this->get(route('password.request'))->assertOk()->assertSee(__('Email password reset link'))->assertDontSee(self::OPERATOR_MESSAGE);

        $this->post(route('password.email'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_an_instance_that_cannot_send_email_asks_the_operator_until_it_can(): void
    {
        // Nobody receives the emails of this instance, so the page does not promise one.
        $this->assertSame(PasswordResetMode::AdminAssisted, app(PasswordResets::class)->mode());

        $this->emailIsSetUp();

        $this->assertSame(PasswordResetMode::SelfService, app(PasswordResets::class)->mode());
    }

    public function test_the_admin_assisted_page_tells_people_to_ask_and_offers_no_form(): void
    {
        $this->emailIsSetUp();
        app(PlatformSettings::class)->setPasswordResetMode(PasswordResetMode::AdminAssisted);

        $this->get(route('password.request'))
            ->assertOk()
            ->assertSee(self::OPERATOR_MESSAGE)
            ->assertSee(__('Ask the person who runs it, the instance operator, for a reset link.'), false)
            ->assertDontSee('data-test="email-password-reset-link-button"', false)
            ->assertDontSee('name="email"', false);
    }

    public function test_the_admin_assisted_mode_sends_no_email_makes_no_token_and_answers_every_address_alike(): void
    {
        Notification::fake();
        $this->emailIsSetUp();
        app(PlatformSettings::class)->setPasswordResetMode(PasswordResetMode::AdminAssisted);
        $user = User::factory()->create(['email' => 'sanne@example.com']);

        $known = $this->post(route('password.email'), ['email' => $user->email]);
        $unknown = $this->post(route('password.email'), ['email' => 'nobody@example.com']);
        $malformed = $this->post(route('password.email'), ['email' => 'not an address']);
        $empty = $this->post(route('password.email'), []);

        foreach ([$known, $unknown, $malformed, $empty] as $response) {
            $response->assertRedirect(route('password.request'))->assertSessionHasNoErrors();
            $this->assertNull($response->getSession()->get('status'));
        }

        Notification::assertNothingSent();
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
    }

    public function test_a_saved_email_choice_does_not_count_while_nobody_receives_email(): void
    {
        Notification::fake();
        app(PlatformSettings::class)->setPasswordResetMode(PasswordResetMode::SelfService);
        $user = User::factory()->create();

        $this->get(route('password.request'))->assertSee(self::OPERATOR_MESSAGE);

        $this->post(route('password.email'), ['email' => $user->email])->assertRedirect(route('password.request'));

        Notification::assertNothingSent();
    }

    public function test_the_general_page_shows_and_saves_the_choice(): void
    {
        $this->emailIsSetUp();
        $this->actingAs(User::factory()->instanceAdmin()->create());
        $settings = app(PlatformSettings::class);

        $page = Livewire::test('pages::admin.general')->assertSet('passwordResetMode', 'self_service');

        $page->set('passwordResetMode', 'admin_assisted')->call('save')->assertHasNoErrors();

        $this->assertSame(PasswordResetMode::AdminAssisted, $settings->savedPasswordResetMode());
        $this->assertSame(PasswordResetMode::AdminAssisted, app(PasswordResets::class)->mode());

        Livewire::test('pages::admin.general')->assertSet('passwordResetMode', 'admin_assisted')
            ->set('passwordResetMode', 'self_service')->call('save')->assertHasNoErrors();

        $this->assertSame(PasswordResetMode::SelfService, app(PasswordResets::class)->mode());
    }

    public function test_email_cannot_be_chosen_while_nobody_would_receive_it(): void
    {
        $this->actingAs(User::factory()->instanceAdmin()->create());

        Livewire::test('pages::admin.general')
            ->assertSet('passwordResetMode', 'admin_assisted')
            ->assertSeeHtml('data-test="password-reset-mode"')
            ->assertSee(__('Email is not set up yet, so people cannot be emailed.'))
            ->set('passwordResetMode', 'self_service')
            ->call('save')
            ->assertHasErrors('passwordResetMode');

        $this->assertNull(app(PlatformSettings::class)->savedPasswordResetMode());
    }

    public function test_a_choice_nobody_made_is_not_saved_so_email_takes_over_once_it_is_set_up(): void
    {
        $this->actingAs(User::factory()->instanceAdmin()->create());

        // Saving something else on the page while email is not set up must not pin the instance to the operator.
        Livewire::test('pages::admin.general')->set('registrationOpen', true)->call('save')->assertHasNoErrors();

        $this->assertNull(app(PlatformSettings::class)->savedPasswordResetMode());

        $this->emailIsSetUp();

        $this->assertSame(PasswordResetMode::SelfService, app(PasswordResets::class)->mode());
    }

    public function test_an_unknown_mode_is_refused(): void
    {
        $this->emailIsSetUp();
        $this->actingAs(User::factory()->instanceAdmin()->create());

        Livewire::test('pages::admin.general')->set('passwordResetMode', 'nonsense')->call('save')->assertHasErrors('passwordResetMode');
    }
}
