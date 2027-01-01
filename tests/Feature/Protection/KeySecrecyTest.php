<?php

namespace Tests\Feature\Protection;

use App\Actions\Protection\RotateMasterKey;
use App\Exceptions\ProtectionException;
use App\Models\Household;
use App\Models\User;
use App\Support\KeyCustody;
use App\Support\KeyRing;
use App\Support\PendingRecoveryKey;
use App\Support\RecoveryKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Monolog\Handler\TestHandler;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/**
 * Neither the master key nor the recovery key shows up in a log, an exception or the session, beyond what is needed.
 */
class KeySecrecyTest extends TestCase
{
    use RefreshDatabase;

    private TestHandler $log;

    /** @var list<string> Everything that must never appear, in every spelling we know. */
    private array $secrets = [];

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        config(['logging.default' => 'capture', 'logging.channels.capture' => ['driver' => 'monolog', 'handler' => TestHandler::class, 'level' => 'debug']]);
        Log::forgetChannel('capture');
        $this->log = Log::channel('capture')->getLogger()->getHandlers()[0];

        $this->directory = sys_get_temp_dir().'/abonemen-secrecy-'.bin2hex(random_bytes(4));
        mkdir($this->directory);
        file_put_contents($this->directory.'/.env', 'ABONEMEN_MASTER_KEY='.config('protection.master_key')."\n");
        $this->app->useEnvironmentPath($this->directory);
        $this->app->loadEnvironmentFrom('.env');
    }

    protected function tearDown(): void
    {
        @unlink($this->directory.'/.env');
        @rmdir($this->directory);

        parent::tearDown();
    }

    private function remember(string $masterKey): void
    {
        $raw = KeyRing::parseMasterKey($masterKey);

        array_push($this->secrets, $masterKey, substr($masterKey, 7), base64_encode($raw), bin2hex($raw), $raw);
    }

    private function rememberRecovery(RecoveryKey $key): void
    {
        array_push($this->secrets, $key->toString(), str_replace('-', '', $key->toString()));
    }

    private function assertNoSecretIn(string $where, string $text): void
    {
        foreach ($this->secrets as $secret) {
            $this->assertStringNotContainsString($secret, $text, "A key is readable in {$where}.");
        }
    }

    private function assertNothingWasLogged(): void
    {
        $this->assertNoSecretIn('the log', json_encode(array_map(fn ($record) => [$record->message, $record->context, $record->extra], $this->log->getRecords()), JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    private function assertExceptionIsClean(Throwable $e): void
    {
        $this->assertNoSecretIn('an exception', $e->getMessage().$e->getTraceAsString().($e->getPrevious()?->getMessage() ?? '').($e->getPrevious()?->getTraceAsString() ?? ''));
    }

    public function test_the_capture_sees_what_is_logged(): void
    {
        Log::info('a probe', ['context' => 'kept']);

        $this->assertTrue($this->log->hasInfoThatContains('a probe'));
        $this->assertStringContainsString('kept', json_encode($this->log->getRecords()[0]->context));
    }

    public function test_setting_up_a_recovery_key_leaves_no_key_in_the_log_or_the_session(): void
    {
        $admin = User::factory()->instanceAdmin()->withHousehold()->create();
        $this->remember(config('protection.master_key'));

        $component = Livewire::actingAs($admin)->test('recovery-key-steps')->call('start')->call('saved');

        $key = app(PendingRecoveryKey::class)->key();
        $this->rememberRecovery($key);

        // While the key waits, the session holds it and nothing else of the kind: never the master key.
        foreach ($this->secrets as $secret) {
            if ($secret === $key->toString() || $secret === str_replace('-', '', $key->toString())) {
                continue;
            }

            $this->assertStringNotContainsString($secret, json_encode(session()->all(), JSON_INVALID_UTF8_SUBSTITUTE));
        }

        // A wrong confirmation does not write the key into a message either.
        $component->set('groups', [])->call('confirm')->assertHasErrors();
        $this->assertNoSecretIn('the errors', json_encode($component->errors()->toArray()));

        $typed = collect(app(PendingRecoveryKey::class)->positions())->mapWithKeys(fn (int $p) => [$p => $key->groups()[$p - 1]])->all();
        $component->set('groups', $typed)->call('confirm')->assertHasNoErrors();

        $this->assertNoSecretIn('the session', json_encode(session()->all(), JSON_INVALID_UTF8_SUBSTITUTE));
        $this->assertNothingWasLogged();
    }

    public function test_rotating_and_recovering_leave_no_key_in_the_log_or_in_a_failure(): void
    {
        User::factory()->create(['email' => 'sanne@example.com']);
        Household::factory()->count(3)->create();

        $old = config('protection.master_key');
        $this->remember($old);

        app(KeyCustody::class)->provision(app(KeyRing::class)->masterKey());
        app(KeyCustody::class)->storeRecoveryKey($recovery = RecoveryKey::make(), app(KeyRing::class)->masterKey());
        $this->rememberRecovery($recovery);

        $newRaw = random_bytes(32);
        $this->remember(KeyRing::formatMasterKey($newRaw));

        // A failure in the middle: the exception carries no key, not even in its trace.
        try {
            app(RotateMasterKey::class)->handle(app(KeyRing::class)->masterKey(), $newRaw, progress: fn (int $done) => throw new RuntimeException('Boom.'));
            $this->fail('It should have failed.');
        } catch (ProtectionException $e) {
            $this->assertExceptionIsClean($e);
        }

        // And the real thing, with the key saved in .env and not said aloud.
        Artisan::call('master-key:rotate', ['--backup-confirmed' => true, '--write' => true, '--no-maintenance' => true]);
        $this->assertNoSecretIn('the command output', Artisan::output());

        preg_match('/^ABONEMEN_MASTER_KEY=(.+)$/m', (string) file_get_contents($this->directory.'/.env'), $matches);

        // The new key is in .env only, and the rest of this test is about it not going anywhere else.
        $this->remember(trim($matches[1]));

        // Losing it and getting it back does not log it or say the recovery key.
        config(['protection.master_key' => KeyRing::formatMasterKey(random_bytes(32))]);
        app(KeyRing::class)->flush();

        $this->artisan('master-key:recover')
            ->expectsQuestion('Recovery key', $recovery->toString())
            ->assertSuccessful();

        $this->assertNothingWasLogged();
    }

    public function test_a_failed_sign_in_and_a_wrong_recovery_key_leave_no_key_in_the_log(): void
    {
        User::factory()->create(['email' => 'sanne@example.com']);
        $this->remember(config('protection.master_key'));

        app(KeyCustody::class)->provision(app(KeyRing::class)->masterKey());
        app(KeyCustody::class)->storeRecoveryKey($recovery = RecoveryKey::make(), app(KeyRing::class)->masterKey());
        $this->rememberRecovery($recovery);

        $wrong = KeyRing::formatMasterKey(random_bytes(32));
        $this->remember($wrong);
        config(['protection.master_key' => $wrong]);
        app(KeyRing::class)->flush();

        $this->post(route('login.store'), ['email' => 'sanne@example.com', 'password' => 'password'])->assertSessionHasErrors('email');

        $this->assertNoSecretIn('the session', json_encode(session()->all(), JSON_INVALID_UTF8_SUBSTITUTE));

        try {
            app(KeyCustody::class)->recoverMasterKey(RecoveryKey::make());
        } catch (ProtectionException $e) {
            $this->assertExceptionIsClean($e);
        }

        $this->assertNothingWasLogged();
    }
}
