<?php

namespace Tests\Feature\Protection;

use App\Exceptions\ProtectionException;
use App\Models\Household;
use App\Models\User;
use App\Support\KeyCustody;
use App\Support\KeyRing;
use App\Support\RecoveryKey;
use App\Support\RecoveryKeys;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * A lost master key comes back with the recovery key, and the recovery key itself can be replaced.
 */
class MasterKeyRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    private string $realKey;

    private RecoveryKey $recoveryKey;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/abonemen-recover-'.bin2hex(random_bytes(4));
        mkdir($this->directory);

        $this->realKey = (string) config('protection.master_key');

        $this->app->useEnvironmentPath($this->directory);
        $this->app->loadEnvironmentFrom('.env');

        $custody = app(KeyCustody::class);
        $custody->provision(app(KeyRing::class)->masterKey());
        $custody->storeRecoveryKey($this->recoveryKey = RecoveryKey::make(), app(KeyRing::class)->masterKey());

        User::factory()->create(['name' => 'Sanne Visser', 'email' => 'sanne@example.com']);
        Household::factory()->create(['name' => 'Villa Zonnebloem']);
    }

    protected function tearDown(): void
    {
        @unlink($this->directory.'/.env');
        @rmdir($this->directory);

        parent::tearDown();
    }

    private function loseTheMasterKey(): string
    {
        $wrong = KeyRing::formatMasterKey(random_bytes(32));

        file_put_contents($this->directory.'/.env', "ABONEMEN_MASTER_KEY={$wrong}\n");
        config(['protection.master_key' => $wrong]);
        app(KeyRing::class)->flush();

        return $wrong;
    }

    public function test_the_recovery_key_brings_the_lost_master_key_back_into_env(): void
    {
        $wrong = $this->loseTheMasterKey();

        $this->artisan('master-key:recover', ['--write' => true])
            ->expectsQuestion('Recovery key', $this->recoveryKey->toString())
            ->assertSuccessful();

        $this->assertStringContainsString("ABONEMEN_MASTER_KEY={$this->realKey}", (string) file_get_contents($this->directory.'/.env'));
        $this->assertStringNotContainsString($wrong, (string) file_get_contents($this->directory.'/.env'));

        config(['protection.master_key' => $this->realKey]);
        app(KeyRing::class)->flush();

        $this->assertSame('Villa Zonnebloem', Household::first()->name);
        $this->assertSame('Sanne Visser', User::whereEmail('sanne@example.com')->sole()->name);
    }

    public function test_without_write_the_key_is_printed_for_the_operator_to_place(): void
    {
        $this->loseTheMasterKey();

        $this->artisan('master-key:recover')
            ->expectsQuestion('Recovery key', strtolower($this->recoveryKey->toString()))
            ->expectsOutputToContain($this->realKey)
            ->assertSuccessful();
    }

    public function test_recovering_never_shows_the_recovery_key_back(): void
    {
        $this->loseTheMasterKey();

        Artisan::call('master-key:recover', ['--write' => true], $output = new BufferedOutput);

        $this->assertStringNotContainsString($this->recoveryKey->toString(), $output->fetch());
    }

    public function test_a_recovery_key_of_another_instance_is_refused_and_nothing_is_written(): void
    {
        $wrong = $this->loseTheMasterKey();

        $this->artisan('master-key:recover', ['--write' => true])
            ->expectsQuestion('Recovery key', RecoveryKey::make()->toString())
            ->expectsOutputToContain('does not belong to this instance')
            ->assertFailed();

        $this->assertStringContainsString($wrong, (string) file_get_contents($this->directory.'/.env'));
    }

    public function test_a_mistyped_recovery_key_is_refused_with_a_hint(): void
    {
        $this->loseTheMasterKey();

        $groups = $this->recoveryKey->groups();
        $groups[0] = $groups[0] === 'AAAA' ? 'BBBB' : 'AAAA';

        $this->artisan('master-key:recover', ['--write' => true])
            ->expectsQuestion('Recovery key', implode('-', $groups))
            ->expectsOutputToContain('typing mistake')
            ->assertFailed();
    }

    public function test_a_replaced_recovery_key_no_longer_works(): void
    {
        $fresh = RecoveryKey::make();
        app(KeyCustody::class)->storeRecoveryKey($fresh, app(KeyRing::class)->masterKey());

        $this->loseTheMasterKey();

        $this->artisan('master-key:recover', ['--write' => true])
            ->expectsQuestion('Recovery key', $this->recoveryKey->toString())
            ->assertFailed();

        $this->artisan('master-key:recover', ['--write' => true])
            ->expectsQuestion('Recovery key', $fresh->toString())
            ->assertSuccessful();
    }

    public function test_an_install_without_a_recovery_key_says_so(): void
    {
        DB::table('instance_keys')->whereIn('name', ['recovery_public_key', 'recovery_sealed_master_key'])->delete();

        $this->loseTheMasterKey();

        $this->artisan('master-key:recover')->expectsOutputToContain('No recovery key')->assertFailed();
    }

    public function test_when_the_master_key_works_there_is_nothing_to_recover(): void
    {
        $this->artisan('master-key:recover')->expectsOutputToContain('nothing to recover')->assertSuccessful();

        // Unless you insist.
        $this->artisan('master-key:recover', ['--force' => true])
            ->expectsQuestion('Recovery key', $this->recoveryKey->toString())
            ->assertSuccessful();
    }

    public function test_a_recovered_install_can_be_moved_to_a_new_master_key(): void
    {
        file_put_contents($this->directory.'/.env', "ABONEMEN_MASTER_KEY={$this->realKey}\n");

        $this->loseTheMasterKey();

        $this->artisan('master-key:recover', ['--write' => true])
            ->expectsQuestion('Recovery key', $this->recoveryKey->toString())
            ->assertSuccessful();

        config(['protection.master_key' => trim(explode('=', trim((string) file_get_contents($this->directory.'/.env')), 2)[1])]);
        app(KeyRing::class)->flush();

        $this->assertSame(0, Artisan::call('master-key:rotate', ['--backup-confirmed' => true, '--write' => true, '--no-maintenance' => true]));
        $this->assertSame('Villa Zonnebloem', Household::first()->name);
    }

    private function knowingTheNextRecoveryKey(): RecoveryKey
    {
        $key = RecoveryKey::make();

        $this->app->instance(RecoveryKeys::class, new class($key) extends RecoveryKeys
        {
            public function __construct(private RecoveryKey $key)
            {
                //
            }

            public function make(): RecoveryKey
            {
                return $this->key;
            }

            public function positionsToConfirm(): array
            {
                return [2, 5, 9];
            }
        });

        return $key;
    }

    public function test_a_new_recovery_key_from_the_command_line_replaces_the_old_one_only_when_its_groups_are_typed_back(): void
    {
        $fresh = $this->knowingTheNextRecoveryKey();

        $this->artisan('recovery-key:rotate', ['--force' => true])
            ->expectsQuestion('To check that you saved it, type group 2', $fresh->groups()[1])
            ->expectsQuestion('To check that you saved it, type group 5', $fresh->groups()[4])
            ->expectsQuestion('To check that you saved it, type group 9', strtolower($fresh->groups()[8]))
            ->assertSuccessful();

        $master = app(KeyRing::class)->masterKey();

        $this->assertSame($master, app(KeyCustody::class)->recoverMasterKey($fresh));

        $this->expectException(ProtectionException::class);
        app(KeyCustody::class)->recoverMasterKey($this->recoveryKey);
    }

    public function test_a_wrong_group_keeps_the_recovery_key_that_was_there(): void
    {
        $fresh = $this->knowingTheNextRecoveryKey();

        $this->artisan('recovery-key:rotate', ['--force' => true])
            ->expectsQuestion('To check that you saved it, type group 2', $fresh->groups()[1])
            ->expectsQuestion('To check that you saved it, type group 5', 'ZZZZ')
            ->assertFailed();

        $this->assertSame(app(KeyRing::class)->masterKey(), app(KeyCustody::class)->recoverMasterKey($this->recoveryKey));
    }

    public function test_a_recovery_key_is_asked_to_be_replaced_before_it_is(): void
    {
        $this->knowingTheNextRecoveryKey();

        $this->artisan('recovery-key:rotate')
            ->expectsConfirmation('This replaces your current recovery key, which then stops working. Go on?', 'no')
            ->assertFailed();

        $this->assertSame(app(KeyRing::class)->masterKey(), app(KeyCustody::class)->recoverMasterKey($this->recoveryKey));
    }

    public function test_a_recovery_key_is_not_made_while_the_master_key_does_not_match(): void
    {
        $this->loseTheMasterKey();

        $this->artisan('recovery-key:rotate', ['--force' => true])->expectsOutputToContain('does not match')->assertFailed();
    }
}
