<?php

namespace Tests\Feature\Protection;

use App\Models\Household;
use App\Models\User;
use App\Support\KeyCustody;
use App\Support\KeyRing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Setup makes the master key when an install has none, and never makes a new one for an instance that holds data.
 */
class FirstRunMasterKeyTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'a-long-secret-the-installer-chose';

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        config(['abonemen.setup_token' => self::TOKEN]);

        $this->directory = sys_get_temp_dir().'/abonemen-setup-'.bin2hex(random_bytes(4));
        mkdir($this->directory);
        file_put_contents($this->directory.'/.env', "APP_NAME=Abonemen\nABONEMEN_MASTER_KEY=\n");

        $this->app->useEnvironmentPath($this->directory);
        $this->app->loadEnvironmentFrom('.env');
    }

    protected function tearDown(): void
    {
        @unlink($this->directory.'/.env');
        @rmdir($this->directory);

        parent::tearDown();
    }

    /**
     * @return array<string, string>
     */
    private function details(): array
    {
        return [
            'token' => self::TOKEN,
            'name' => 'Ada Admin',
            'email' => 'ada@example.com',
            'password' => 'a-good-password-1',
            'password_confirmation' => 'a-good-password-1',
        ];
    }

    private function noKeyConfigured(): void
    {
        config(['protection.master_key' => null]);
        app(KeyRing::class)->flush();
    }

    public function test_setup_makes_the_master_key_and_saves_it_in_env(): void
    {
        $this->noKeyConfigured();

        Log::spy();

        $this->post(route('setup.store'), $this->details())->assertSessionHasNoErrors()->assertRedirect(route('setup.recovery-key'));

        $env = (string) file_get_contents($this->directory.'/.env');

        $this->assertMatchesRegularExpression('/^ABONEMEN_MASTER_KEY=base64:[A-Za-z0-9+\/]{43}=$/m', $env);
        $this->assertStringContainsString("APP_NAME=Abonemen\n", $env);
        $this->assertSame('ada@example.com', User::whereEmail('ada@example.com')->sole()->email);

        preg_match('/^ABONEMEN_MASTER_KEY=(.+)$/m', $env, $matches);
        $this->assertSame($matches[1], config('protection.master_key'));
        $this->assertTrue(app(KeyCustody::class)->masterKeyWorks());
        $this->assertTrue(app(KeyCustody::class)->recoveryKeyIsRequired());

        Log::shouldNotHaveReceived('info', fn ($message, $context = []) => str_contains(json_encode($context), $matches[1]));
    }

    public function test_setup_keeps_a_master_key_that_is_already_set(): void
    {
        $key = (string) config('protection.master_key');
        file_put_contents($this->directory.'/.env', "ABONEMEN_MASTER_KEY={$key}\n");

        $this->post(route('setup.store'), $this->details())->assertSessionHasNoErrors();

        $this->assertSame("ABONEMEN_MASTER_KEY={$key}\n", file_get_contents($this->directory.'/.env'));
        $this->assertSame($key, config('protection.master_key'));
    }

    public function test_setup_never_makes_a_new_key_for_an_instance_that_holds_data(): void
    {
        Household::factory()->create(['name' => 'Villa Zonnebloem']);
        $this->noKeyConfigured();

        $this->post(route('setup.store'), $this->details())->assertSessionHasErrors('master_key');

        $this->assertStringContainsString('master-key:recover', session('errors')->first('master_key'));
        $this->assertSame("APP_NAME=Abonemen\nABONEMEN_MASTER_KEY=\n", file_get_contents($this->directory.'/.env'));
        $this->assertDatabaseCount('users', 0);
        $this->assertNull(config('protection.master_key'));
    }

    public function test_setup_explains_the_problem_before_anything_is_submitted(): void
    {
        Household::factory()->create(['name' => 'Villa Zonnebloem']);
        $this->noKeyConfigured();

        $this->get(route('setup'))->assertOk()->assertSee('data-test="setup-master-key-problem"', false)->assertSee('master-key:recover');
    }

    public function test_setup_says_a_key_will_be_made_when_there_is_none_and_nothing_to_lose(): void
    {
        $this->noKeyConfigured();

        $this->get(route('setup'))->assertOk()->assertSee('data-test="setup-master-key-note"', false)->assertDontSee('setup-master-key-problem');
    }

    public function test_setup_does_not_mention_keys_when_all_is_well(): void
    {
        $this->get(route('setup'))->assertOk()->assertDontSee('setup-master-key-note')->assertDontSee('setup-master-key-problem');
    }

    public function test_setup_stops_clearly_when_the_key_cannot_be_saved(): void
    {
        $this->noKeyConfigured();
        unlink($this->directory.'/.env');

        $this->post(route('setup.store'), $this->details())->assertSessionHasErrors('master_key');

        $this->assertStringContainsString('.env', session('errors')->first('master_key'));
        $this->assertDatabaseCount('users', 0);
    }

    public function test_setup_refuses_a_master_key_that_is_not_valid_instead_of_replacing_it(): void
    {
        config(['protection.master_key' => 'not-a-key']);
        file_put_contents($this->directory.'/.env', "ABONEMEN_MASTER_KEY=not-a-key\n");

        $this->post(route('setup.store'), $this->details())->assertSessionHasErrors('master_key');

        $this->assertSame("ABONEMEN_MASTER_KEY=not-a-key\n", file_get_contents($this->directory.'/.env'));
    }

    public function test_setup_refuses_a_master_key_that_does_not_match_the_data(): void
    {
        app(KeyCustody::class)->provision(app(KeyRing::class)->masterKey());

        config(['protection.master_key' => KeyRing::formatMasterKey(random_bytes(32))]);
        app(KeyRing::class)->flush();

        $this->post(route('setup.store'), $this->details())->assertSessionHasErrors('master_key');

        $this->assertStringContainsString('does not match', session('errors')->first('master_key'));
        $this->assertDatabaseCount('users', 0);
    }

    public function test_the_generate_command_refuses_a_new_key_for_a_database_that_holds_data(): void
    {
        Household::factory()->create();

        $this->artisan('master-key:generate', ['--write' => true])
            ->expectsOutputToContain('already holds protected data')
            ->assertFailed();

        $this->assertSame("APP_NAME=Abonemen\nABONEMEN_MASTER_KEY=\n", file_get_contents($this->directory.'/.env'));
    }

    public function test_the_generate_command_still_leaves_an_existing_key_alone_when_data_exists(): void
    {
        $key = (string) config('protection.master_key');
        file_put_contents($this->directory.'/.env', "ABONEMEN_MASTER_KEY={$key}\n");
        Household::factory()->create();

        $this->artisan('master-key:generate', ['--write' => true])->assertSuccessful();

        $this->assertSame("ABONEMEN_MASTER_KEY={$key}\n", file_get_contents($this->directory.'/.env'));
    }

    public function test_the_generate_command_can_be_forced_over_data(): void
    {
        Household::factory()->create();

        $this->artisan('master-key:generate', ['--write' => true, '--force' => true])->assertSuccessful();

        $this->assertMatchesRegularExpression('/^ABONEMEN_MASTER_KEY=base64:/m', (string) file_get_contents($this->directory.'/.env'));
    }
}
