<?php

namespace Tests\Feature\Protection;

use App\Models\User;
use App\Support\InstanceKeys;
use App\Support\KeyCustody;
use App\Support\KeyRing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * With the wrong master key, signing in and registering stop with the clear message, not with "these credentials do not match".
 */
class KeyCheckTest extends TestCase
{
    use RefreshDatabase;

    private string $wrongKey;

    protected function setUp(): void
    {
        parent::setUp();

        User::factory()->create(['email' => 'sanne@example.com']);

        app(KeyCustody::class)->provision(app(KeyRing::class)->masterKey());

        $this->wrongKey = KeyRing::formatMasterKey(random_bytes(32));
    }

    private function useTheWrongKey(): void
    {
        config(['protection.master_key' => $this->wrongKey]);
        app(KeyRing::class)->flush();
    }

    public function test_signing_in_says_the_master_key_does_not_match(): void
    {
        $this->useTheWrongKey();

        $response = $this->post(route('login.store'), ['email' => 'sanne@example.com', 'password' => 'password']);

        $response->assertSessionHasErrors('email');
        $this->assertStringContainsString('master key does not match', session('errors')->first('email'));
        $this->assertStringNotContainsString(__('auth.failed'), session('errors')->first('email'));
        $this->assertGuest();
    }

    public function test_registering_says_the_master_key_does_not_match_and_makes_no_account(): void
    {
        $this->openRegistration();
        $this->useTheWrongKey();

        $this->post(route('register.store'), [
            'name' => 'Nieuwe Gebruiker',
            'email' => 'nieuw@example.com',
            'password' => 'a-good-password-1',
            'password_confirmation' => 'a-good-password-1',
        ])->assertSessionHasErrors('email');

        $this->assertStringContainsString('master key does not match', session('errors')->first('email'));
        $this->assertDatabaseCount('users', 1);
        $this->assertGuest();
    }

    public function test_a_password_reset_request_says_it_too(): void
    {
        $this->emailIsSetUp();
        $this->useTheWrongKey();

        $this->post(route('password.email'), ['email' => 'sanne@example.com'])->assertSessionHasErrors('email');

        $this->assertStringContainsString('master key does not match', session('errors')->first('email'));
    }

    public function test_the_right_key_signs_in_and_registers_as_before(): void
    {
        $this->post(route('login.store'), ['email' => 'sanne@example.com', 'password' => 'password'])->assertSessionHasNoErrors();
        $this->assertAuthenticated();

        auth()->logout();
        $this->openRegistration();

        $this->post(route('register.store'), [
            'name' => 'Nieuwe Gebruiker',
            'email' => 'nieuw@example.com',
            'password' => 'a-good-password-1',
            'password_confirmation' => 'a-good-password-1',
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseCount('users', 2);
    }

    public function test_a_wrong_password_with_the_right_key_is_still_a_wrong_password(): void
    {
        $this->post(route('login.store'), ['email' => 'sanne@example.com', 'password' => 'not-it'])->assertSessionHasErrors('email');

        $this->assertStringNotContainsString('master key', session('errors')->first('email'));
    }

    public function test_an_install_without_a_key_check_behaves_as_it_always_did(): void
    {
        // As before the key check and the stored keys existed: none of them is there.
        DB::table('instance_keys')->delete();
        $this->useTheWrongKey();

        $this->post(route('login.store'), ['email' => 'sanne@example.com', 'password' => 'password'])->assertSessionHasErrors('email');

        $this->assertStringContainsString(__('auth.failed'), session('errors')->first('email'));
    }

    public function test_the_key_check_is_sealed_and_says_nothing_readable(): void
    {
        $check = (string) DB::table('instance_keys')->where('name', InstanceKeys::CHECK)->value('value');

        $this->assertStringNotContainsString('master key check', $check);
        $this->assertStringNotContainsString('master key check', base64_decode($check));
    }

    public function test_an_install_that_already_holds_data_gets_its_check_when_it_migrates(): void
    {
        DB::table('instance_keys')->delete();
        app(KeyRing::class)->flush();

        // What the migration does for an install made before the check existed.
        app(KeyCustody::class)->adoptExistingInstall();

        $this->assertNotNull(DB::table('instance_keys')->where('name', InstanceKeys::CHECK)->value('value'));
        $this->assertNotNull(DB::table('instance_keys')->where('name', InstanceKeys::PLATFORM)->value('value'));

        $this->useTheWrongKey();
        $this->post(route('login.store'), ['email' => 'sanne@example.com', 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertStringContainsString('master key does not match', session('errors')->first('email'));
    }

    public function test_migrating_with_the_wrong_key_does_not_store_a_check_for_it(): void
    {
        DB::table('instance_keys')->delete();
        $this->useTheWrongKey();

        app(KeyCustody::class)->adoptExistingInstall();

        $this->assertDatabaseCount('instance_keys', 0);
    }
}
