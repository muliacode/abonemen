<?php

namespace Tests\Feature\Accessibility;

use App\Actions\Households\CreatedInvite;
use App\Actions\Households\CreateInvite;
use App\Actions\Instance\CreateResetLink;
use App\Enums\Connection;
use App\Enums\HouseholdRole;
use App\Models\PaymentMethod;
use App\Models\Tag;
use App\Models\User;
use App\Support\Connections;
use App\Support\PendingRecoveryKey;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Features;
use Livewire\Livewire;
use Tests\Concerns\RendersPages;
use Tests\TestCase;

/**
 * A form that fails to submit says so once, in a summary that links to each invalid field,
 * and every invalid field also shows its own message.
 */
class ErrorSummaryTest extends TestCase
{
    use RefreshDatabase;
    use RendersPages;

    public function test_a_failed_login_lists_each_invalid_field_in_a_summary(): void
    {
        $response = $this->from(route('login'))->followingRedirects()
            ->post(route('login.store'), ['email' => '', 'password' => '']);

        $this->assertSummaryLinksToInvalidFields($this->parse($response->getContent()), ['email', 'password']);
    }

    public function test_a_failed_livewire_form_lists_each_invalid_field_in_a_summary(): void
    {
        $this->actingAs(User::factory()->withHousehold()->create());

        $html = Livewire::test('pages::settings.profile')
            ->set('name', '')
            ->set('email', 'not-an-email')
            ->call('updateProfileInformation')
            ->html();

        $this->assertSummaryLinksToInvalidFields($this->parse($html), ['name', 'email']);
    }

    public function test_a_failed_budget_form_lists_each_invalid_field_in_a_summary(): void
    {
        $user = User::factory()->withHousehold()->create();

        $html = Livewire::actingAs($user)->test('pages::households.budgets', ['household' => $user->currentHousehold])
            ->set('target', 'household')
            ->set('amount', '')
            ->call('add')
            ->html();

        $this->assertSummaryLinksToInvalidFields($this->parse($html), ['amount'], 'budget-');
    }

    public function test_a_failed_lifecycle_dialog_lists_the_date_in_a_summary(): void
    {
        $user = User::factory()->withHousehold()->create();
        $subscription = $this->subscriptionOf($user);

        $html = Livewire::actingAs($user)->test('pages::subscriptions.show', ['current_household' => $user->currentHousehold, 'subscription' => $subscription->id])
            ->call('start', 'pause')
            ->set('date', '')
            ->call('confirm')
            ->html();

        $this->assertSummaryLinksToInvalidFields($this->parse($html), ['date'], 'lifecycle-');
    }

    public function test_a_failed_logo_upload_lists_the_picture_in_a_summary(): void
    {
        $user = User::factory()->withHousehold()->create();
        $household = $user->currentHousehold;
        $subscription = $this->subscriptionOf($user);

        $response = $this->actingAs($user)->from(route('subscriptions.show', [$household, $subscription->id]))->followingRedirects()
            ->post(route('subscriptions.logo.store', [$household, $subscription->id]), []);

        $this->assertSummaryLinksToInvalidFields($this->parse($response->getContent()), ['logo']);
    }

    public function test_a_failed_registration_lists_each_invalid_field_in_a_summary(): void
    {
        $this->openRegistration();

        $response = $this->from(route('register'))->followingRedirects()
            ->post(route('register.store'), ['name' => '', 'email' => 'not-an-email', 'password' => 'x', 'password_confirmation' => 'y']);

        $this->assertSummaryLinksToInvalidFields($this->parse($response->getContent()), ['name', 'email', 'password']);
    }

    public function test_a_failed_password_reset_request_lists_the_invalid_field_in_a_summary(): void
    {
        $this->emailIsSetUp();

        $response = $this->from(route('password.request'))->followingRedirects()
            ->post(route('password.email'), ['email' => '']);

        $this->assertSummaryLinksToInvalidFields($this->parse($response->getContent()), ['email']);
    }

    public function test_a_failed_reset_link_password_lists_the_invalid_field_in_a_summary(): void
    {
        $created = app(CreateResetLink::class)->handle(User::factory()->instanceAdmin()->create(), User::factory()->create());
        $address = route('reset-link.show', $created->token);

        $response = $this->from($address)->followingRedirects()
            ->post(route('reset-link.update', $created->token), ['password' => '', 'password_confirmation' => '']);

        $this->assertSummaryLinksToInvalidFields($this->parse($response->getContent()), ['password']);
    }

    public function test_a_failed_new_password_lists_each_invalid_field_in_a_summary(): void
    {
        $response = $this->from(route('password.reset', ['token' => 'a-token']))->followingRedirects()
            ->post(route('password.update'), ['token' => 'a-token', 'email' => '', 'password' => '', 'password_confirmation' => '']);

        $this->assertSummaryLinksToInvalidFields($this->parse($response->getContent()), ['email', 'password']);
    }

    public function test_a_failed_password_confirmation_lists_the_invalid_field_in_a_summary(): void
    {
        $this->actingAs(User::factory()->withHousehold()->create());

        $response = $this->from(route('password.confirm'))->followingRedirects()
            ->post(route('password.confirm.store'), ['password' => 'wrong']);

        $this->assertSummaryLinksToInvalidFields($this->parse($response->getContent()), ['password']);
    }

    public function test_a_failed_recovery_code_lists_the_invalid_field_in_a_summary(): void
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        $user = User::factory()->withTwoFactor()->create();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);

        $response = $this->from(route('two-factor.login'))->followingRedirects()
            ->post(route('two-factor.login.store'), ['recovery_code' => 'not-a-recovery-code']);

        $this->assertSummaryLinksToInvalidFields($this->parse($response->getContent()), ['recovery_code']);
    }

    public function test_a_failed_password_change_lists_each_invalid_field_in_a_summary(): void
    {
        $this->actingAs(User::factory()->withHousehold()->create())->withSession(['auth.password_confirmed_at' => time()]);

        $html = Livewire::test('pages::settings.security')
            ->set('current_password', 'wrong')
            ->set('password', 'x')
            ->call('updatePassword')
            ->html();

        $this->assertSummaryLinksToInvalidFields($this->parse($html), ['current_password', 'password']);
    }

    public function test_a_failed_household_settings_form_lists_each_invalid_field_in_a_summary(): void
    {
        $user = User::factory()->withHousehold()->create();
        $this->actingAs($user);

        $html = Livewire::test('pages::households.edit', ['household' => $user->currentHousehold])
            ->set('name', '')
            ->set('mainCurrency', 'nope')
            ->call('updateHousehold')
            ->html();

        $this->assertSummaryLinksToInvalidFields($this->parse($html), ['name', 'mainCurrency']);
    }

    public function test_a_failed_new_household_lists_each_invalid_field_in_a_summary(): void
    {
        $this->actingAs(User::factory()->withHousehold()->create());

        $html = Livewire::test('create-household-modal')
            ->set('name', '')
            ->call('createHousehold')
            ->html();

        $this->assertSummaryLinksToInvalidFields($this->parse($html), ['name'], 'create-household-');
    }

    public function test_a_failed_account_deletion_lists_the_invalid_field_in_a_summary(): void
    {
        $this->actingAs(User::factory()->withHousehold()->create());

        $html = Livewire::test('pages::settings.delete-user-modal')
            ->set('password', 'wrong')
            ->call('deleteUser')
            ->html();

        $this->assertSummaryLinksToInvalidFields($this->parse($html), ['password'], 'delete-user-');
    }

    public function test_a_failed_setup_lists_each_invalid_field_in_a_summary(): void
    {
        config(['abonemen.setup_token' => 'the-setup-token']);

        $response = $this->from(route('setup'))->followingRedirects()
            ->post(route('setup.store'), ['token' => 'the-setup-token', 'name' => '', 'email' => 'not-an-email', 'password' => 'x', 'password_confirmation' => 'y']);

        $this->assertSummaryLinksToInvalidFields($this->parse($response->getContent()), ['name', 'email', 'password']);
    }

    public function test_a_wrong_setup_token_is_named_in_the_summary(): void
    {
        config(['abonemen.setup_token' => 'the-setup-token']);

        $response = $this->from(route('setup'))->followingRedirects()
            ->post(route('setup.store'), ['token' => 'not-it', 'name' => 'Ada', 'email' => 'ada@example.com', 'password' => 'a-good-password-1', 'password_confirmation' => 'a-good-password-1']);

        $this->assertSummaryLinksToInvalidFields($this->parse($response->getContent()), ['token']);
    }

    public function test_a_failed_general_form_lists_each_invalid_field_in_a_summary(): void
    {
        $this->actingAs(User::factory()->instanceAdmin()->create());

        $html = Livewire::test('pages::admin.general')
            ->set('language', 'xx')
            ->set('currency', 'ZZZ')
            ->set('timezone', 'Mars/Olympus')
            ->call('save')
            ->html();

        $this->assertSummaryLinksToInvalidFields($this->parse($html), ['language', 'currency', 'timezone']);
    }

    public function test_dropping_the_second_factor_without_the_password_is_named_in_the_summary(): void
    {
        $this->actingAs(User::factory()->instanceAdmin()->create());

        $html = Livewire::test('pages::admin.general')
            ->set('requireSecondFactor', false)
            ->call('save')
            ->html();

        $this->assertSummaryLinksToInvalidFields($this->parse($html), ['password']);
    }

    public function test_a_failed_email_form_lists_each_invalid_field_in_a_summary(): void
    {
        $this->actingAs(User::factory()->instanceAdmin()->create());

        $html = Livewire::test('pages::admin.email')
            ->set('fromAddress', 'not-an-email')
            ->set('host', '')
            ->call('save')
            ->html();

        $this->assertSummaryLinksToInvalidFields($this->parse($html), ['fromAddress', 'host']);
    }

    public function test_a_failed_new_user_lists_each_invalid_field_in_a_summary(): void
    {
        $this->actingAs(User::factory()->instanceAdmin()->create());

        $html = Livewire::test('pages::admin.users')
            ->set('newName', '')
            ->set('newEmail', 'not-an-email')
            ->call('createUser')
            ->html();

        $this->assertSummaryLinksToInvalidFields($this->parse($html), ['newName', 'newEmail']);
    }

    public function test_the_last_instance_admin_refused_deleting_their_account_is_told_in_the_summary(): void
    {
        $this->actingAs(User::factory()->instanceAdmin()->create());

        $html = Livewire::test('pages::settings.delete-user-modal')
            ->set('password', 'password')
            ->call('deleteUser')
            ->html();

        $this->assertSummaryLinksToInvalidFields($this->parse($html), ['password'], 'delete-user-');
    }

    public function test_a_failed_recovery_key_confirmation_lists_each_group_in_a_summary(): void
    {
        $admin = User::factory()->instanceAdmin()->withHousehold()->create();

        $component = Livewire::actingAs($admin)->test('recovery-key-steps')->call('start')->call('saved');

        $positions = app(PendingRecoveryKey::class)->positions();

        $html = $component->set('groups', array_fill_keys($positions, 'ZZZZ'))->call('confirm')->html();

        $this->assertSummaryLinksToInvalidFields($this->parse($html), array_map(fn (int $position) => "groups.{$position}", $positions));
    }

    /**
     * The summary names the problem, has one link per invalid field, and each link lands on that field.
     * The field repeats its own message, which the summary's link repeats word for word.
     *
     * @param  list<string>  $fields
     * @param  string  $prefix  Forms that share a page with another form prefix their field ids.
     */
    private function assertSummaryLinksToInvalidFields(DOMXPath $page, array $fields, string $prefix = ''): void
    {
        $summary = $page->query('//*[@data-error-summary][@aria-labelledby="'.$prefix.'error-summary-heading"]');

        $this->assertCount(1, $summary, 'A failed form has exactly one error summary.');
        $this->assertSame(
            array_map(fn (string $field) => '#'.$prefix.$field, $fields),
            array_map(fn (DOMElement $link) => $link->getAttribute('href'), iterator_to_array($page->query('.//a[starts-with(@href, "#")]', $summary->item(0)))),
            'The links point at the invalid fields, in order.',
        );
        $this->assertNotSame('', trim($page->query('.//h2', $summary->item(0))->item(0)?->textContent ?? ''), 'The summary has a heading.');

        $links = $page->query('.//a[starts-with(@href, "#")]', $summary->item(0));

        $this->assertCount(count($fields), $links, 'One link per invalid field.');

        foreach ($links as $link) {
            $target = $page->query('//*[@id="'.substr($link->getAttribute('href'), 1).'"]')->item(0);

            $this->assertInstanceOf(DOMElement::class, $target, 'The link lands on a field.');
            $this->assertTrue($target->hasAttribute('data-flux-control'), 'The link lands on the control itself.');

            $error = $page->query('./ancestor::ui-field[1]//*[@data-flux-error]', $target)->item(0);

            $this->assertInstanceOf(DOMElement::class, $error, 'The field shows its own message.');
            $this->assertSame(trim($link->textContent), trim($error->textContent));
            $this->assertNotSame('', $error->getAttribute('id'), 'The message can be referred to by the field.');
            $this->assertFalse($error->hasAttribute('role'), 'The summary announces the problem, not each message.');
        }
    }

    public function test_switching_email_on_without_the_confirmation_names_the_checkbox_in_the_summary(): void
    {
        $owner = User::factory()->withHousehold()->create();
        $this->actingAs($owner);

        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.home.example']);
        app(Connections::class)->makeAvailable(Connection::Email);

        $html = Livewire::test('pages::households.connections', ['household' => $owner->currentHousehold])
            ->call('enable')
            ->html();

        $this->assertSummaryLinksToInvalidFields($this->parse($html), ['confirmed']);
    }

    public function test_adding_a_category_without_a_name_names_the_name_field_in_the_summary(): void
    {
        $editor = User::factory()->withHousehold()->create();

        $html = Livewire::actingAs($editor)->test('household-list', ['household' => $editor->currentHousehold, 'kind' => 'category'])
            ->call('add')
            ->html();

        $this->assertSummaryLinksToInvalidFields($this->parse($html), ['newName'], 'category-');
    }

    public function test_renaming_a_payment_method_to_a_card_number_names_the_field_in_the_summary(): void
    {
        $editor = User::factory()->withHousehold()->create();
        $method = PaymentMethod::factory()->for($editor->currentHousehold)->create();

        $html = Livewire::actingAs($editor)->test('household-list', ['household' => $editor->currentHousehold, 'kind' => 'payment-method'])
            ->call('edit', $method->id)
            ->set('editName', '4111 1111 1111 1111')
            ->call('saveEdit')
            ->html();

        $this->assertSummaryLinksToInvalidFields($this->parse($html), ['editName'], 'payment-method-edit-');
    }

    public function test_adding_a_subscription_without_its_required_fields_names_each_in_the_summary(): void
    {
        $editor = User::factory()->withHousehold()->create();

        $html = Livewire::actingAs($editor)->test('subscription-form', ['household' => $editor->currentHousehold])
            ->call('save')
            ->html();

        $this->assertSummaryLinksToInvalidFields($this->parse($html), ['name', 'price', 'nextPaymentDate']);
    }

    public function test_a_tag_that_cannot_be_added_to_a_subscription_is_named_in_the_summary_and_linked_to_its_field(): void
    {
        $editor = User::factory()->withHousehold()->create();

        $html = Livewire::actingAs($editor)->test('subscription-form', ['household' => $editor->currentHousehold])
            ->set('tagInput', str_repeat('a', 101))
            ->call('addTag')
            ->html();

        $this->assertSummaryLinksToInvalidFields($this->parse($html), ['tagInput']);
    }

    public function test_a_tag_name_that_is_taken_is_named_in_the_summary_of_the_tag_list(): void
    {
        $user = User::factory()->withHousehold()->create();
        $household = $user->currentHousehold;
        Tag::factory()->create(['household_id' => $household->id, 'name' => 'Family']);

        $html = Livewire::actingAs($user)->test('household-list', ['household' => $household, 'kind' => 'tag'])
            ->set('newName', 'family')
            ->call('add')
            ->html();

        $this->assertSummaryLinksToInvalidFields($this->parse($html), ['newName'], 'tag-');
    }

    public function test_a_subscription_with_a_fee_but_no_minimum_term_end_names_the_fields_in_the_summary(): void
    {
        $editor = User::factory()->withHousehold()->create();

        $html = Livewire::actingAs($editor)->test('subscription-form', ['household' => $editor->currentHousehold])
            ->set('name', 'Adobe')
            ->set('price', '15.00')
            ->set('nextPaymentDate', '2027-03-20')
            ->set('feeKind', 'fixed')
            ->call('save')
            ->html();

        $this->assertSummaryLinksToInvalidFields($this->parse($html), ['commitmentEndsOn', 'feeValue']);
    }

    public function test_adding_a_member_without_a_name_names_the_name_field_in_the_summary(): void
    {
        $owner = User::factory()->withHousehold()->create();
        $this->actingAs($owner);

        $html = Livewire::test('add-member-form', ['household' => $owner->currentHousehold])
            ->set('name', '')
            ->call('add')
            ->html();

        $this->assertSummaryLinksToInvalidFields($this->parse($html), ['name'], 'add-member-');
    }

    public function test_adding_a_member_with_a_taken_label_names_the_nickname_field_in_the_summary(): void
    {
        $owner = User::factory()->withHousehold()->create();
        $this->actingAs($owner);

        $html = Livewire::test('add-member-form', ['household' => $owner->currentHousehold])
            ->set('name', $owner->name)
            ->call('add')
            ->html();

        $this->assertSummaryLinksToInvalidFields($this->parse($html), ['nickname'], 'add-member-');
    }

    public function test_editing_a_member_with_a_blank_name_names_the_name_field_in_the_summary_of_that_dialog_only(): void
    {
        $owner = User::factory()->withHousehold()->create();
        $this->actingAs($owner);
        $member = $owner->currentHousehold->members()->firstOrFail();

        $html = Livewire::test('pages::households.members', ['household' => $owner->currentHousehold])
            ->call('edit', $member->id)
            ->set('editName', '')
            ->call('saveEdit')
            ->html();

        $page = $this->parse($html);

        $this->assertSummaryLinksToInvalidFields($page, ['editName'], 'edit-member-');
        $this->assertCount(0, $page->query('//*[@data-error-summary][@aria-labelledby="remove-member-error-summary-heading"]'), 'The other dialog is not told about it.');
    }

    public function test_a_refused_removal_is_announced_in_the_remove_dialog_and_links_to_its_button(): void
    {
        $owner = User::factory()->withHousehold()->create();
        $this->actingAs($owner);
        $member = $owner->currentHousehold->members()->firstOrFail();

        $html = Livewire::test('pages::households.members', ['household' => $owner->currentHousehold])
            ->call('confirmRemove', $member->id)
            ->call('remove')
            ->html();

        $page = $this->parse($html);
        $summary = $page->query('//*[@data-error-summary][@aria-labelledby="remove-member-error-summary-heading"]');

        $this->assertCount(1, $summary);
        $this->assertCount(1, $page->query('//*[@id="remove-member-remove"]'), 'The link lands on the Remove button.');
        $this->assertSame('#remove-member-remove', $page->query('.//a', $summary->item(0))->item(0)->getAttribute('href'));
    }

    public function test_inviting_without_an_address_names_the_email_field_in_the_summary(): void
    {
        $owner = User::factory()->withHousehold()->create();
        $this->actingAs($owner);

        $html = Livewire::test('household-invites', ['household' => $owner->currentHousehold])
            ->set('email', '')
            ->call('invite')
            ->html();

        $this->assertSummaryLinksToInvalidFields($this->parse($html), ['email'], 'invite-');
    }

    public function test_inviting_an_address_that_already_belongs_to_a_member_names_the_email_field_in_the_summary(): void
    {
        $owner = User::factory()->withHousehold()->create();
        $this->actingAs($owner);

        $html = Livewire::test('household-invites', ['household' => $owner->currentHousehold])
            ->set('email', $owner->email)
            ->call('invite')
            ->html();

        $this->assertSummaryLinksToInvalidFields($this->parse($html), ['email'], 'invite-');
    }

    public function test_a_failed_registration_from_an_invite_lists_each_invalid_field_in_a_summary(): void
    {
        $created = $this->invitationFor('ada@example.com');

        $response = $this->from(route('invites.register', $created->token))->followingRedirects()
            ->post(route('register.store'), ['invite' => $created->token, 'name' => '', 'password' => 'x', 'password_confirmation' => 'y']);

        $this->assertSummaryLinksToInvalidFields($this->parse($response->getContent()), ['name', 'password']);
    }

    public function test_joining_under_a_taken_label_names_the_nickname_field_in_the_summary(): void
    {
        $owner = User::factory()->withHousehold()->create();
        $created = app(CreateInvite::class)->handle($owner->currentHousehold, $owner, 'ada@example.com', HouseholdRole::Viewer);
        $ada = User::factory()->create(['name' => $owner->name, 'email' => 'ada@example.com']);

        $response = $this->actingAs($ada)->from($created->url())->followingRedirects()
            ->post(route('invites.join', $created->token));

        $this->assertSummaryLinksToInvalidFields($this->parse($response->getContent()), ['nickname']);
    }

    public function test_a_refused_join_is_announced_in_a_summary_that_links_to_the_message_explaining_it(): void
    {
        $created = $this->invitationFor('ada@example.com');
        $other = User::factory()->create(['email' => 'other@example.com']);

        $response = $this->actingAs($other)->from($created->url())->followingRedirects()
            ->post(route('invites.join', $created->token));

        $page = $this->parse($response->getContent());
        $summary = $page->query('//*[@data-error-summary][@aria-labelledby="error-summary-heading"]');

        $this->assertCount(1, $summary);
        $this->assertSame('#invite', $page->query('.//a', $summary->item(0))->item(0)->getAttribute('href'));
        $this->assertCount(1, $page->query('//*[@id="invite"]'), 'The link lands on the message that explains the refusal.');
    }

    private function invitationFor(string $email): CreatedInvite
    {
        $owner = User::factory()->withHousehold()->create();

        return app(CreateInvite::class)->handle($owner->currentHousehold, $owner, $email, HouseholdRole::Viewer);
    }
}
