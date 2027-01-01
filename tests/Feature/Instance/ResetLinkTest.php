<?php

namespace Tests\Feature\Instance;

use App\Actions\Instance\CreatedResetLink;
use App\Actions\Instance\CreateResetLink;
use App\Enums\PasswordResetMode;
use App\Enums\ResetLinkStatus;
use App\Exceptions\ResetLinkException;
use App\Models\ResetLink;
use App\Models\Subscription;
use App\Models\User;
use App\Support\PlatformSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * An Instance Admin can always make a single-use reset link for a User (ADR 0025). The link lets its holder choose a new
 * password, once and soon, gives the admin no access and no password, and leaves a record of every making and use.
 */
class ResetLinkTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $sanne;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->instanceAdmin()->create(['name' => 'Ada Admin']);
        $this->sanne = User::factory()->create(['name' => 'Sanne Visser', 'email' => 'sanne.visser@example.com']);
    }

    private function linkFor(?User $user = null): CreatedResetLink
    {
        return app(CreateResetLink::class)->handle($this->admin, $user ?? $this->sanne);
    }

    private function choosePassword(string $token, string $password = 'a-new-password'): TestResponse
    {
        return $this->post(route('reset-link.update', $token), ['password' => $password, 'password_confirmation' => $password]);
    }

    // Creating

    public function test_an_admin_finds_a_user_by_exact_email_and_creates_a_link_shown_once(): void
    {
        $this->actingAs($this->admin);

        $page = Livewire::test('pages::admin.users')
            ->set('email', 'Sanne.Visser@Example.com')
            ->call('find')
            ->call('createResetLink')
            ->assertHasNoErrors()
            ->assertSee(__('Copy this link and hand it over now.'));

        $url = $page->get('resetLinkUrl');
        $this->assertStringStartsWith(url('/reset-link/'), $url);

        // Looking again, for anyone, takes the link off the page: it is not kept anywhere to read again.
        $page->set('email', 'sanne.visser@example.com')->call('find')->assertSet('resetLinkUrl', null);
        Livewire::test('pages::admin.users')->assertDontSee($url);
    }

    public function test_only_a_hash_of_the_link_is_stored_and_the_record_holds_no_secret(): void
    {
        $created = $this->linkFor();

        $this->assertSame(hash('sha256', $created->token), $created->link->token_hash);
        $this->assertStringNotContainsString($created->token, json_encode(DB::table('reset_links')->get()));
        $this->assertStringNotContainsString($created->token, json_encode(DB::table('users')->get()));
        $this->assertSame(['id', 'user_id', 'created_by_user_id', 'token_hash', 'expires_at', 'used_at', 'ended_reason', 'created_at', 'updated_at'], array_keys((array) DB::table('reset_links')->first()));
    }

    public function test_the_link_expires_in_an_hour(): void
    {
        $created = $this->linkFor();

        $this->assertEqualsWithDelta(now()->addHour()->timestamp, $created->link->expires_at->timestamp, 2);
    }

    public function test_a_link_can_be_made_whatever_the_reset_mode_is(): void
    {
        foreach (['self_service', 'admin_assisted'] as $mode) {
            app(PlatformSettings::class)->setPasswordResetMode(PasswordResetMode::from($mode));

            $this->assertTrue($this->linkFor()->link->isUsable());
        }
    }

    public function test_someone_who_is_not_an_instance_admin_cannot_make_a_link(): void
    {
        $this->expectException(AuthorizationException::class);

        app(CreateResetLink::class)->handle($this->sanne, User::factory()->create());
    }

    public function test_the_page_that_makes_links_is_a_404_for_outsiders_and_asks_for_the_second_factor(): void
    {
        $this->get(route('instance.users'))->assertNotFound();
        $this->actingAs($this->sanne)->get(route('instance.users'))->assertNotFound();

        $withoutSecondFactor = User::factory()->create(['is_instance_admin' => true]);
        $this->actingAs($withoutSecondFactor)->get(route('instance.users'))->assertRedirect(route('security.edit'));

        $this->assertSame(0, ResetLink::count());
    }

    public function test_a_page_left_open_cannot_make_a_link_after_the_admin_is_demoted_or_loses_their_second_factor(): void
    {
        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);

        $html = $this->get(route('instance.users'))->assertOk()->getContent();
        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);
        $snapshot = collect($matches[1])->map(fn ($encoded) => html_entity_decode($encoded))
            ->first(fn ($snapshot) => (json_decode($snapshot, true)['memo']['name'] ?? null) === 'pages::admin.users');

        $send = fn () => $this->postJson(Livewire::getUpdateUri(), ['components' => [[
            'snapshot' => $snapshot,
            'updates' => ['email' => 'sanne.visser@example.com'],
            'calls' => [['path' => '', 'method' => 'find', 'params' => []], ['path' => '', 'method' => 'createResetLink', 'params' => []]],
        ]]], ['X-Livewire' => 'true']);

        User::factory()->instanceAdmin()->create();
        $this->admin->forceFill(['is_instance_admin' => false])->save();
        $send()->assertNotFound();

        $this->admin->forceFill(['is_instance_admin' => true, 'two_factor_confirmed_at' => null])->save();
        $send();

        $this->assertSame(0, ResetLink::count());
    }

    public function test_the_link_on_the_page_cannot_be_set_from_the_browser(): void
    {
        $this->actingAs($this->admin);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test('pages::admin.users')->set('resetLinkUrl', 'https://example.com/elsewhere');
    }

    public function test_making_links_is_limited(): void
    {
        foreach (range(1, CreateResetLink::PER_HOUR) as $ignored) {
            $this->linkFor();
        }

        $this->expectException(ResetLinkException::class);

        $this->linkFor();
    }

    public function test_the_page_says_so_when_too_many_links_were_made(): void
    {
        foreach (range(1, CreateResetLink::PER_HOUR) as $ignored) {
            $this->linkFor();
        }

        $this->actingAs($this->admin);

        Livewire::test('pages::admin.users')
            ->set('email', 'sanne.visser@example.com')
            ->call('find')
            ->call('createResetLink')
            ->assertSet('resetLinkUrl', null)
            ->assertHasErrors('resetLink');
    }

    // Using

    public function test_the_link_opens_a_form_that_shows_nothing_about_the_account(): void
    {
        $created = $this->linkFor();

        $this->get($created->url())
            ->assertOk()
            ->assertSee(__('Choose a new password'))
            ->assertDontSee('Sanne Visser')
            ->assertDontSee('sanne.visser@example.com')
            ->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public function test_the_holder_chooses_a_new_password_once_and_the_admin_learns_nothing(): void
    {
        $created = $this->linkFor();

        $this->choosePassword($created->token, 'my-own-new-password')
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('login'));

        $this->assertTrue(Hash::check('my-own-new-password', $this->sanne->fresh()->password));
        $this->assertFalse(Hash::check('password', $this->sanne->fresh()->password));

        // Nobody is signed in by it, the admin least of all.
        $this->assertGuest();

        // It works once.
        $this->get($created->url())->assertNotFound();
        $this->choosePassword($created->token, 'yet-another-password')->assertNotFound();
        $this->assertTrue(Hash::check('my-own-new-password', $this->sanne->fresh()->password));
    }

    public function test_the_new_password_follows_the_rules_of_every_password_and_a_failed_try_keeps_the_link(): void
    {
        $created = $this->linkFor();

        $this->choosePassword($created->token, 'short')->assertSessionHasErrors('password');
        $this->post(route('reset-link.update', $created->token), ['password' => 'a-new-password', 'password_confirmation' => 'different'])->assertSessionHasErrors('password');

        $this->assertTrue(Hash::check('password', $this->sanne->fresh()->password));
        $this->assertTrue($created->link->fresh()->isUsable());
    }

    public function test_an_expired_link_is_refused(): void
    {
        $created = $this->linkFor();

        $this->travel(ResetLink::LIFETIME_MINUTES - 1)->minutes();
        $this->get($created->url())->assertOk();

        $this->travel(2)->minutes();

        $this->get($created->url())->assertNotFound();
        $this->choosePassword($created->token)->assertNotFound();
        $this->assertTrue(Hash::check('password', $this->sanne->fresh()->password));
        $this->assertSame(ResetLinkStatus::Expired, $created->link->fresh()->status());
    }

    public function test_a_newer_link_replaces_the_one_before(): void
    {
        $first = $this->linkFor();
        $second = $this->linkFor();

        $this->get($first->url())->assertNotFound();
        $this->choosePassword($first->token)->assertNotFound();
        $this->assertSame(ResetLinkStatus::Replaced, $first->link->fresh()->status());

        $this->choosePassword($second->token)->assertRedirect(route('login'));
    }

    public function test_a_link_for_another_user_is_not_replaced(): void
    {
        $mine = $this->linkFor();
        $this->linkFor(User::factory()->create());

        $this->assertTrue($mine->link->fresh()->isUsable());
    }

    public function test_a_link_stops_when_the_users_password_changes(): void
    {
        $created = $this->linkFor();

        $this->sanne->forceFill(['password' => 'chosen-another-way'])->save();

        $this->get($created->url())->assertNotFound();
        $this->choosePassword($created->token)->assertNotFound();
        $this->assertSame(ResetLinkStatus::Changed, $created->link->fresh()->status());
    }

    public function test_a_link_stops_when_the_users_email_changes(): void
    {
        $created = $this->linkFor();

        $this->sanne->forceFill(['email' => 'sanne.new@example.com'])->save();

        $this->choosePassword($created->token)->assertNotFound();
        $this->assertSame(ResetLinkStatus::Changed, $created->link->fresh()->status());
    }

    public function test_a_link_survives_a_change_that_is_not_the_password_or_email(): void
    {
        $created = $this->linkFor();

        $this->sanne->forceFill(['name' => 'Sanne de Vries', 'locale' => 'nl'])->save();

        $this->assertTrue($created->link->fresh()->isUsable());
    }

    public function test_a_self_service_reset_also_stops_a_link(): void
    {
        $this->emailIsSetUp();
        $created = $this->linkFor();

        $token = Password::broker()->createToken($this->sanne);
        $this->post(route('password.update'), ['token' => $token, 'email' => $this->sanne->email, 'password' => 'by-email-this-time', 'password_confirmation' => 'by-email-this-time'])
            ->assertSessionHasNoErrors();

        $this->choosePassword($created->token)->assertNotFound();
    }

    public function test_an_unknown_link_and_a_spent_link_look_the_same(): void
    {
        $created = $this->linkFor();
        $this->choosePassword($created->token);

        foreach ([$this->get($created->url()), $this->get(route('reset-link.show', 'not-a-token')), $this->choosePassword('not-a-token')] as $response) {
            $response->assertNotFound()->assertSee(__('This link can\'t be used. It may have expired, been used or been replaced. Ask the instance operator for a new one.'));
        }
    }

    public function test_a_link_whose_user_was_deleted_cannot_be_used(): void
    {
        $created = $this->linkFor();

        $this->sanne->delete();

        $this->choosePassword($created->token)->assertNotFound();
        $this->assertNull($created->link->fresh()->user_id);
    }

    public function test_using_a_link_is_limited(): void
    {
        foreach (range(1, 10) as $ignored) {
            $this->get(route('reset-link.show', 'not-a-token'))->assertNotFound();
        }

        $this->get(route('reset-link.show', 'not-a-token'))->assertStatus(429);
        $this->choosePassword('not-a-token')->assertStatus(429);
    }

    // What a reset leaves alone

    public function test_it_ends_the_users_other_sessions_and_remember_me(): void
    {
        config(['session.driver' => 'database']);
        DB::table('sessions')->insert([
            ['id' => 'phone', 'user_id' => $this->sanne->id, 'payload' => '', 'last_activity' => time()],
            ['id' => 'someone-else', 'user_id' => $this->admin->id, 'payload' => '', 'last_activity' => time()],
        ]);
        $rememberToken = $this->sanne->remember_token;
        $created = $this->linkFor();

        $this->choosePassword($created->token)->assertRedirect(route('login'));

        $this->assertFalse(DB::table('sessions')->where('id', 'phone')->exists());
        $this->assertTrue(DB::table('sessions')->where('id', 'someone-else')->exists());
        $this->assertNotSame($rememberToken, $this->sanne->fresh()->remember_token);
    }

    public function test_it_ends_a_reset_link_that_was_emailed_before(): void
    {
        $token = Password::broker()->createToken($this->sanne);
        $created = $this->linkFor();

        $this->choosePassword($created->token)->assertRedirect(route('login'));

        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        $this->assertFalse(Password::broker()->tokenExists($this->sanne->fresh(), $token));
    }

    public function test_it_does_not_bypass_the_second_factor(): void
    {
        $sanne = User::factory()->withTwoFactor()->create(['email' => 'two.factor@example.com']);
        $confirmedAt = $sanne->two_factor_confirmed_at;
        $secret = $sanne->getRawOriginal('two_factor_secret');
        $created = $this->linkFor($sanne);

        $this->choosePassword($created->token, 'the-new-password')->assertRedirect(route('login'));
        $this->assertGuest();

        // The new password alone gets no further than the second factor challenge.
        $this->post(route('login.store'), ['email' => 'two.factor@example.com', 'password' => 'the-new-password'])
            ->assertRedirect(route('two-factor.login'));
        $this->assertGuest();

        $sanne->refresh();
        $this->assertEquals($confirmedAt, $sanne->two_factor_confirmed_at);
        $this->assertSame($secret, $sanne->getRawOriginal('two_factor_secret'));
    }

    public function test_the_user_signs_in_with_the_new_password_and_still_reads_everything_protected(): void
    {
        $sanne = User::factory()->withHousehold()->create(['name' => 'Sanne Visser', 'email' => 'sanne.reads@example.com']);
        $household = $sanne->currentHousehold;
        $household->update(['name' => 'Villa Zonnebloem']);
        $subscription = Subscription::factory()->create([
            'household_id' => $household->id,
            'holder_id' => $sanne->members()->where('household_id', $household->id)->value('id'),
            'category_id' => $household->fallbackCategory()->id,
            'name' => 'Streaming',
        ]);

        $rawBefore = [
            'users' => DB::table('users')->where('id', $sanne->id)->first(),
            'households' => DB::table('households')->where('id', $household->id)->first(),
            'subscriptions' => DB::table('subscriptions')->where('id', $subscription->id)->first(),
        ];

        $created = $this->linkFor($sanne);
        $this->choosePassword($created->token, 'the-new-password')->assertRedirect(route('login'));

        $this->post(route('login.store'), ['email' => 'sanne.reads@example.com', 'password' => 'the-new-password'])->assertRedirect();
        $this->assertAuthenticatedAs($sanne);

        // Only the password and the remember token moved: no protected value, no wrapped Household key, was opened or rewritten.
        $after = (array) DB::table('users')->where('id', $sanne->id)->first();
        $before = (array) $rawBefore['users'];
        $changed = array_keys(array_filter($after, fn ($value, $column) => $value !== $before[$column], ARRAY_FILTER_USE_BOTH));
        $this->assertContains('password', $changed);
        $this->assertEmpty(array_diff($changed, ['password', 'remember_token', 'updated_at']), 'Only the password and what goes with signing in moved.');
        $this->assertEquals($rawBefore['households'], DB::table('households')->where('id', $household->id)->first());
        $this->assertEquals($rawBefore['subscriptions'], DB::table('subscriptions')->where('id', $subscription->id)->first());

        $fresh = $sanne->fresh();
        $this->assertSame('Sanne Visser', $fresh->name);
        $this->assertSame('sanne.reads@example.com', $fresh->email);
        $this->assertSame('Villa Zonnebloem', $household->fresh()->name);
        $this->assertSame('Streaming', $subscription->fresh()->name);
    }

    // Audit

    public function test_each_making_and_each_use_is_recorded_without_secrets(): void
    {
        Log::spy();

        $created = $this->linkFor();

        $record = ResetLink::sole();
        $this->assertSame($this->admin->id, $record->created_by_user_id);
        $this->assertSame($this->sanne->id, $record->user_id);
        $this->assertNull($record->used_at);
        $this->assertSame(ResetLinkStatus::Waiting, $record->status());

        $this->choosePassword($created->token, 'the-new-password');

        $record->refresh();
        $this->assertNotNull($record->used_at);
        $this->assertSame(ResetLinkStatus::Used, $record->status());

        Log::shouldHaveReceived('info')->with('Password reset link created.', ['reset_link_id' => $record->id, 'by_user_id' => $this->admin->id, 'user_id' => $this->sanne->id])->once();
        Log::shouldHaveReceived('info')->with('Password reset link used.', ['reset_link_id' => $record->id, 'user_id' => $this->sanne->id])->once();
        Log::shouldNotHaveReceived('info', fn ($message, $context = []) => str_contains(json_encode([$message, $context]), $created->token) || str_contains(json_encode($context), 'the-new-password'));
    }

    public function test_the_users_page_lists_who_made_each_link_for_whom_and_whether_it_was_used(): void
    {
        $used = $this->linkFor();
        $this->choosePassword($used->token);
        $daan = User::factory()->create(['name' => 'Daan Oosterhuis']);
        $this->linkFor($daan);
        $this->linkFor($daan);
        $created = $this->linkFor();

        $this->actingAs($this->admin);

        $page = Livewire::test('pages::admin.users');

        $page->assertSeeInOrder([__('Reset links'), 'Ada Admin', 'Sanne Visser', ResetLinkStatus::Waiting->label()])
            ->assertSee('Daan Oosterhuis')
            ->assertSee(ResetLinkStatus::Used->label())
            ->assertSee(ResetLinkStatus::Replaced->label())
            ->assertDontSee($created->token)
            ->assertDontSee($used->token);

        $this->assertCount(4, $page->instance()->resetLinks);
    }

    public function test_nobody_but_an_admin_sees_the_record(): void
    {
        $this->linkFor();

        $this->actingAs($this->sanne)->get(route('instance.users'))->assertNotFound()->assertDontSee('Ada Admin');
    }
}
