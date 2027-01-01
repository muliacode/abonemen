<?php

namespace Tests\Concerns;

use App\Actions\Households\CreatedInvite;
use App\Actions\Households\CreateInvite;
use App\Actions\Instance\CreateResetLink;
use App\Enums\HouseholdRole;
use App\Enums\TrackingMode;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use App\Support\KeyCustody;
use DOMDocument;
use DOMXPath;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Features;

/**
 * Renders every screen of the application and lets a test query what a browser would parse.
 */
trait RendersPages
{
    /**
     * Every screen of the application. A new screen is added here, so it is held to the same rules.
     *
     * @return array<string, array{string}>
     */
    public static function pages(): array
    {
        return array_combine(
            $names = [
                'welcome', 'login', 'register', 'registration closed', 'setup', 'forgot password', 'forgot password asking the operator', 'reset password', 'reset link', 'reset link unusable', 'two-factor challenge',
                'verify email', 'confirm password', 'dashboard', 'to confirm', 'subscriptions', 'add subscription', 'subscription', 'edit subscription', 'profile', 'security', 'appearance', 'language',
                'households', 'household settings', 'household connections', 'household members', 'household categories', 'household budgets', 'household export', 'invite', 'invite registration', 'invite unusable', 'instance households', 'instance health', 'instance users', 'instance general', 'instance connections', 'instance email', 'instance keys', 'instance server', 'setup recovery key',
            ],
            array_map(fn (string $name) => [$name], $names),
        );
    }

    /**
     * Render the page and hand back a way to query what a browser would parse.
     */
    private function render(string $page): DOMXPath
    {
        // A link that cannot be used answers 404 on purpose, and that page is still a page.
        return $this->parse($this->visit($page)->assertStatus(in_array($page, ['invite unusable', 'reset link unusable'], true) ? 404 : 200)->getContent());
    }

    /**
     * Parse rendered HTML the way a browser would, tolerating the custom elements of Flux.
     */
    private function parse(string $html): DOMXPath
    {
        $dom = new DOMDocument;

        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();

        return new DOMXPath($dom);
    }

    private function visit(string $page): TestResponse
    {
        $user = User::factory()->withHousehold()->create();

        return match ($page) {
            'welcome' => $this->get(route('home')),
            'login' => $this->get(route('login')),
            'register' => $this->openingRegistration(fn () => $this->get(route('register'))),
            'registration closed' => $this->get(route('register')),
            'setup' => $this->openingSetup(fn () => $this->get(route('setup'))),
            'forgot password' => $this->withEmailSetUp(fn () => $this->get(route('password.request'))),
            'forgot password asking the operator' => $this->get(route('password.request')),
            'reset link' => $this->get(app(CreateResetLink::class)->handle(User::factory()->instanceAdmin()->create(), $user)->url()),
            'reset link unusable' => $this->get(route('reset-link.show', 'not-a-token')),
            'reset password' => $this->get(route('password.reset', ['token' => 'a-token'])),
            'two-factor challenge' => $this->twoFactorChallenge(),
            'verify email' => $this->actingAs(User::factory()->unverified()->create())->get(route('verification.notice')),
            'confirm password' => $this->actingAs($user)->get(route('password.confirm')),
            'dashboard' => $this->actingAs($user)->get(route('dashboard')),
            'to confirm' => $this->actingAs($user)->get(route('payments.index', $this->recordedWithDuePayment($user)->household)),
            'subscriptions' => $this->actingAs($user)->get(route('subscriptions.index', $user->currentHousehold)),
            'add subscription' => $this->actingAs($user)->get(route('subscriptions.create', $user->currentHousehold)),
            'subscription' => $this->actingAs($user)->get(route('subscriptions.show', [$user->currentHousehold, $this->subscriptionOf($user)->id])),
            'edit subscription' => $this->actingAs($user)->get(route('subscriptions.edit', [$user->currentHousehold, $this->subscriptionOf($user)->id])),
            'profile' => $this->actingAs($user)->get(route('profile.edit')),
            'security' => $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])->get(route('security.edit')),
            'appearance' => $this->actingAs($user)->get(route('appearance.edit')),
            'language' => $this->actingAs($user)->get(route('language.edit')),
            'households' => $this->actingAs($user)->get(route('households.index')),
            'household settings' => $this->actingAs($user)->get(route('households.edit', $user->currentHousehold)),
            'household connections' => $this->actingAs($user)->get(route('households.connections', $user->currentHousehold)),
            'household members' => $this->actingAs($user)->get(route('households.members', $user->currentHousehold)),
            'household categories' => $this->actingAs($user)->get(route('households.categories', $user->currentHousehold)),
            'household budgets' => $this->actingAs($user)->get(route('households.budgets', $user->currentHousehold)),
            'household export' => $this->actingAs($user)->get(route('households.export', $user->currentHousehold)),
            'invite' => $this->get($this->inviteTo($user)->url()),
            'invite registration' => $this->get(route('invites.register', $this->inviteTo($user)->token)),
            'invite unusable' => $this->get(route('invites.show', 'not-a-token')),
            'instance households' => $this->actingAs(User::factory()->instanceAdmin()->create())->withSession(['auth.password_confirmed_at' => time()])->get(route('instance.households')),
            'instance health' => $this->actingAs(User::factory()->instanceAdmin()->create())->withSession(['auth.password_confirmed_at' => time()])->get(route('instance.health')),
            'instance users' => $this->actingAs(User::factory()->instanceAdmin()->create())->withSession(['auth.password_confirmed_at' => time()])->get(route('instance.users')),
            'instance server' => $this->actingAs(User::factory()->instanceAdmin()->create())->withSession(['auth.password_confirmed_at' => time()])->get(route('instance.server')),
            'instance keys' => $this->actingAs(User::factory()->instanceAdmin()->create())->withSession(['auth.password_confirmed_at' => time()])->get(route('instance.keys')),
            'setup recovery key' => $this->awaitingRecoveryKey(),
            'instance email' => $this->actingAs(User::factory()->instanceAdmin()->create())->withSession(['auth.password_confirmed_at' => time()])->get(route('instance.email')),
            'instance connections' => $this->actingAs(User::factory()->instanceAdmin()->create())->withSession(['auth.password_confirmed_at' => time()])->get(route('instance.connections')),
            'instance general' => $this->actingAs(User::factory()->instanceAdmin()->create())->withSession(['auth.password_confirmed_at' => time()])->get(route('instance.general')),
        };
    }

    /**
     * The step a new install's first Instance Admin sees until the recovery key is backed up.
     */
    private function awaitingRecoveryKey(): TestResponse
    {
        app(KeyCustody::class)->requireRecoveryKey();

        return $this->actingAs(User::factory()->instanceAdmin()->withHousehold()->create())->get(route('setup.recovery-key'));
    }

    private function subscriptionOf(User $user): Subscription
    {
        $household = $user->currentHousehold;

        return Subscription::factory()->create([
            'household_id' => $household->id,
            'holder_id' => $user->members()->where('household_id', $household->id)->value('id'),
            'category_id' => $household->fallbackCategory()->id,
        ]);
    }

    /**
     * Put the User's Household in Recorded mode with one Due Payment waiting.
     */
    private function recordedWithDuePayment(User $user): Payment
    {
        $user->currentHousehold->update(['tracking_mode' => TrackingMode::Recorded, 'recorded_since' => now()]);

        return Payment::factory()->create(['subscription_id' => $this->subscriptionOf($user)->id]);
    }

    private function inviteTo(User $owner): CreatedInvite
    {
        return app(CreateInvite::class)->handle($owner->currentHousehold, $owner, 'invited@example.com', HouseholdRole::Viewer);
    }

    private function withEmailSetUp(callable $visit): TestResponse
    {
        $this->emailIsSetUp();

        return $visit();
    }

    private function openingRegistration(callable $visit): TestResponse
    {
        $this->openRegistration();

        return $visit();
    }

    private function openingSetup(callable $visit): TestResponse
    {
        config(['abonemen.setup_token' => 'a-token-for-the-test']);

        return $visit();
    }

    private function twoFactorChallenge(): TestResponse
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        $user = User::factory()->withTwoFactor()->create();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);

        return $this->get(route('two-factor.login'));
    }
}
