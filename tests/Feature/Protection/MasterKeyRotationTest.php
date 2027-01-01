<?php

namespace Tests\Feature\Protection;

use App\Actions\Protection\RotateMasterKey;
use App\Exceptions\ProtectionException;
use App\Models\Household;
use App\Models\OidcIdentity;
use App\Models\User;
use App\Support\InstanceKeys;
use App\Support\KeyCustody;
use App\Support\KeyRing;
use App\Support\PlatformSettings;
use App\Support\RecoveryKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Changing the master key wraps every key it protects again, all or nothing, and re-encrypts no data.
 */
class MasterKeyRotationTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    private string $oldKey;

    private RecoveryKey $recoveryKey;

    private string $identityIndex;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/abonemen-rotate-'.bin2hex(random_bytes(4));
        mkdir($this->directory);

        $this->oldKey = (string) config('protection.master_key');

        file_put_contents($this->directory.'/.env', "APP_NAME=Abonemen\nABONEMEN_MASTER_KEY={$this->oldKey}\n");

        $this->app->useEnvironmentPath($this->directory);
        $this->app->loadEnvironmentFrom('.env');

        // An install as setup leaves it: keys stored, and a recovery key backed up.
        $custody = app(KeyCustody::class);
        $custody->provision(app(KeyRing::class)->masterKey());
        $custody->storeRecoveryKey($this->recoveryKey = RecoveryKey::make(), app(KeyRing::class)->masterKey());
    }

    protected function tearDown(): void
    {
        @unlink($this->directory.'/.env');
        @rmdir($this->directory);

        if ($this->app->isDownForMaintenance()) {
            Artisan::call('up');
        }

        parent::tearDown();
    }

    /**
     * Data of every kind that the master key stands behind.
     *
     * @return array{users: array<string, User>, households: list<Household>}
     */
    private function fill(): array
    {
        $sanne = User::factory()->create(['name' => 'Sanne Visser', 'email' => 'sanne.visser@example.com']);
        $mark = User::factory()->create(['name' => 'Mark Dekker', 'email' => 'mark.dekker@example.org']);

        $villa = Household::factory()->withUser($sanne)->create(['name' => 'Villa Zonnebloem']);
        $villa->members()->create(['name' => 'Daan Oosterhuis']);
        $villa->categories()->create(['name' => 'Sportschool Windmolen']);
        $flat = Household::factory()->withUser($mark)->create(['name' => 'Appartement Dekker']);

        app(PlatformSettings::class)->saveMail([
            'from_name' => 'Abonemen', 'from_address' => 'post@abonemen.example', 'host' => 'smtp.private.example',
            'port' => 587, 'scheme' => 'smtp', 'username' => 'smtp-user-name', 'password' => 'smtp-secret-pw',
        ]);

        // The sign-in provider's secret is sealed with the platform key too, and its identities are found by blind index.
        app(PlatformSettings::class)->saveOidc(['issuer' => 'https://id.example.org', 'client_id' => 'abonemen', 'client_secret' => 'oidc-client-secret', 'name' => 'Example ID']);
        $this->identityIndex = OidcIdentity::subjectIndex('https://id.example.org', 'subject-1');

        return ['users' => ['sanne' => $sanne, 'mark' => $mark], 'households' => [$villa, $flat]];
    }

    private function assertEverythingReadable(): void
    {
        $sanne = User::whereEmail('sanne.visser@example.com')->sole();

        $this->assertSame('Sanne Visser', $sanne->name);
        $this->assertSame('sanne.visser@example.com', $sanne->email);
        $this->assertSame('mark.dekker@example.org', User::whereEmail('Mark.Dekker@example.org')->sole()->email);
        $names = Household::all()->map->name->all();
        $this->assertContains('Villa Zonnebloem', $names);
        $this->assertContains('Appartement Dekker', $names);

        $villa = Household::all()->firstWhere('name', 'Villa Zonnebloem');
        $this->assertContains('Daan Oosterhuis', $villa->members->map->name->all());
        $this->assertContains('Sportschool Windmolen', $villa->categories->map->name->all());

        $this->assertSame('oidc-client-secret', app(PlatformSettings::class)->oidc()['client_secret']);
        $this->assertSame($this->identityIndex, OidcIdentity::subjectIndex('https://id.example.org', 'subject-1'), 'A person is still found at their provider.');

        $mail = app(PlatformSettings::class)->mail();
        $this->assertSame('smtp-secret-pw', $mail['password']);
    }

    /**
     * @return array<string, string>
     */
    private function snapshot(): array
    {
        return [
            'households' => json_encode(DB::table('households')->orderBy('id')->pluck('data_key')),
            'instance_keys' => json_encode(DB::table('instance_keys')->orderBy('name')->get(['name', 'value'])),
        ];
    }

    public function test_rotating_keeps_everything_readable_and_the_dump_unreadable(): void
    {
        $this->fill();

        $this->assertSame(0, Artisan::call('master-key:rotate', ['--backup-confirmed' => true, '--write' => true, '--no-maintenance' => true]));

        $new = $this->newKeyFromEnvFile();

        $this->assertNotSame($this->oldKey, $new);
        $this->assertSame($new, config('protection.master_key'));
        $this->assertEverythingReadable();

        // A dump of the whole database holds none of the protected plaintext, and neither key.
        $secrets = [
            'sanne.visser@example.com', 'Sanne Visser', 'Villa Zonnebloem', 'Appartement Dekker', 'Daan Oosterhuis', 'Sportschool Windmolen',
            'smtp-secret-pw', 'smtp.private.example', 'oidc-client-secret',
            $new, substr($new, 7), bin2hex(KeyRing::parseMasterKey($new)), $this->oldKey, substr($this->oldKey, 7), bin2hex(KeyRing::parseMasterKey($this->oldKey)),
        ];

        foreach (array_column(Schema::getTables(), 'name') as $table) {
            $dump = mb_strtolower(json_encode(DB::table($table)->get(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            foreach ($secrets as $secret) {
                $this->assertStringNotContainsString(mb_strtolower($secret), $dump, "A secret is readable in {$table}.");
            }
        }
    }

    public function test_new_data_after_rotating_is_protected_with_the_new_key(): void
    {
        $this->fill();

        Artisan::call('master-key:rotate', ['--backup-confirmed' => true, '--write' => true, '--no-maintenance' => true]);

        $household = Household::factory()->create(['name' => 'Nieuw Huis']);

        $this->assertSame('Nieuw Huis', Household::find($household->id)->name);
        $this->assertSame('Nieuw Huis', app(KeyRing::class)->open(DB::table('households')->where('id', $household->id)->value('name'), app(KeyRing::class)->householdKey(DB::table('households')->where('id', $household->id)->value('data_key'))));
    }

    public function test_the_old_key_stops_working_once_rotation_has_succeeded(): void
    {
        $this->fill();

        Artisan::call('master-key:rotate', ['--backup-confirmed' => true, '--write' => true, '--no-maintenance' => true]);

        config(['protection.master_key' => $this->oldKey]);
        app(KeyRing::class)->flush();

        $this->expectException(ProtectionException::class);
        $this->expectExceptionMessage('does not match');

        Household::all()->first()->name;
    }

    public function test_the_recovery_key_still_works_after_rotating_and_gives_the_new_key(): void
    {
        $this->fill();

        Artisan::call('master-key:rotate', ['--backup-confirmed' => true, '--write' => true, '--no-maintenance' => true]);

        $this->assertSame(KeyRing::parseMasterKey($this->newKeyFromEnvFile()), app(KeyCustody::class)->recoverMasterKey($this->recoveryKey));
    }

    public function test_a_failure_in_the_middle_changes_nothing_and_the_old_key_keeps_working(): void
    {
        $this->fill();
        Household::factory()->count(3)->create();

        $before = $this->snapshot();
        $new = random_bytes(32);

        try {
            app(RotateMasterKey::class)->handle(
                app(KeyRing::class)->masterKey(),
                $new,
                progress: function (int $done) {
                    if ($done === 3) {
                        throw new RuntimeException('The disk filled up.');
                    }
                },
            );

            $this->fail('The rotation should have failed.');
        } catch (ProtectionException $e) {
            $this->assertStringContainsString('nothing was changed', $e->getMessage());
            $this->assertStringNotContainsString(bin2hex($new), $e->getMessage());
        }

        $this->assertSame($before, $this->snapshot(), 'Not one key was wrapped again.');
        $this->assertSame($this->oldKey, config('protection.master_key'));
        $this->assertEverythingReadable();

        // The new key was never the database's.
        $this->expectException(ProtectionException::class);
        app(KeyRing::class)->unwrapWith($new, (string) DB::table('households')->value('data_key'));
    }

    public function test_a_failed_rotation_can_simply_be_run_again(): void
    {
        $this->fill();

        try {
            app(RotateMasterKey::class)->handle(app(KeyRing::class)->masterKey(), random_bytes(32), progress: fn (int $done) => throw new RuntimeException('Interrupted.'));
        } catch (ProtectionException) {
            // Expected.
        }

        $this->assertSame(0, Artisan::call('master-key:rotate', ['--backup-confirmed' => true, '--write' => true, '--no-maintenance' => true]));
        $this->assertEverythingReadable();
    }

    public function test_a_dry_run_checks_everything_and_changes_nothing(): void
    {
        $this->fill();

        $before = $this->snapshot();

        $this->assertSame(0, Artisan::call('master-key:rotate', ['--dry-run' => true]));

        $this->assertStringContainsString('Nothing was changed', Artisan::output());
        $this->assertSame($before, $this->snapshot());
        $this->assertSame($this->oldKey, config('protection.master_key'));
        $this->assertStringContainsString($this->oldKey, file_get_contents($this->directory.'/.env'));
        $this->assertEverythingReadable();
    }

    public function test_it_refuses_to_run_without_the_backup_confirmation(): void
    {
        $this->fill();

        $before = $this->snapshot();

        $this->assertSame(1, Artisan::call('master-key:rotate', ['--write' => true]));

        $this->assertStringContainsString('--backup-confirmed', Artisan::output());
        $this->assertSame($before, $this->snapshot());
        $this->assertStringContainsString($this->oldKey, file_get_contents($this->directory.'/.env'));
    }

    public function test_it_refuses_before_changing_anything_when_the_new_key_could_not_be_saved(): void
    {
        $this->fill();

        unlink($this->directory.'/.env');

        $before = $this->snapshot();

        $this->assertSame(1, Artisan::call('master-key:rotate', ['--backup-confirmed' => true, '--write' => true, '--no-maintenance' => true]));

        $this->assertSame($before, $this->snapshot());
        $this->assertEverythingReadable();
    }

    public function test_without_write_the_new_key_is_printed_and_the_app_stays_in_maintenance_mode(): void
    {
        $this->fill();

        $this->assertSame(0, Artisan::call('master-key:rotate', ['--backup-confirmed' => true]));

        $new = collect(explode("\n", trim(Artisan::output())))->first(fn (string $line) => str_starts_with($line, 'base64:'));

        $this->assertNotNull($new);
        $this->assertTrue($this->app->isDownForMaintenance(), 'Nothing can read the data until the new key is in place.');
        $this->assertStringContainsString($this->oldKey, file_get_contents($this->directory.'/.env'));

        config(['protection.master_key' => $new]);
        $this->assertEverythingReadable();
    }

    public function test_with_write_the_app_is_in_maintenance_mode_only_while_the_keys_change(): void
    {
        $this->fill();

        $this->assertSame(0, Artisan::call('master-key:rotate', ['--backup-confirmed' => true, '--write' => true]));

        $this->assertFalse($this->app->isDownForMaintenance());
    }

    public function test_the_old_key_is_never_printed(): void
    {
        $this->fill();

        Artisan::call('master-key:rotate', ['--backup-confirmed' => true, '--write' => true, '--no-maintenance' => true]);

        $output = Artisan::output();

        $this->assertStringNotContainsString($this->oldKey, $output);
        $this->assertStringNotContainsString(substr($this->oldKey, 7), $output);
        $this->assertStringNotContainsString($this->newKeyFromEnvFile(), $output, 'With --write the new key goes to .env, not to the screen.');
    }

    public function test_running_it_with_a_key_that_is_not_the_installs_changes_nothing(): void
    {
        $this->fill();

        Artisan::call('master-key:rotate', ['--backup-confirmed' => true, '--write' => true, '--no-maintenance' => true]);

        $afterFirst = $this->snapshot();

        // A process that still holds the old key, for example a queue worker or a stale copy of .env.
        config(['protection.master_key' => $this->oldKey]);
        app(KeyRing::class)->flush();

        $this->assertSame(1, Artisan::call('master-key:rotate', ['--backup-confirmed' => true, '--write' => true, '--no-maintenance' => true]));

        $this->assertStringContainsString('does not match', Artisan::output());
        $this->assertSame($afterFirst, $this->snapshot());
    }

    public function test_it_can_be_rotated_again_and_again(): void
    {
        $this->fill();

        foreach (range(1, 3) as $round) {
            $this->assertSame(0, Artisan::call('master-key:rotate', ['--backup-confirmed' => true, '--write' => true, '--no-maintenance' => true]), "Round {$round} failed.");
            $this->assertEverythingReadable();
        }

        $this->assertSame(KeyRing::parseMasterKey($this->newKeyFromEnvFile()), app(KeyCustody::class)->recoverMasterKey($this->recoveryKey));
    }

    public function test_an_install_made_before_keys_were_stored_is_rotated_without_losing_a_sign_in(): void
    {
        $this->fill();

        // As an install made before the key check and the stored platform keys: it has none of them.
        DB::table('instance_keys')->whereIn('name', [InstanceKeys::CHECK, InstanceKeys::PLATFORM, InstanceKeys::BLIND_INDEX, InstanceKeys::RECOVERY_PUBLIC, InstanceKeys::RECOVERY_SEALED])->delete();
        app(KeyRing::class)->flush();

        $this->assertSame(0, Artisan::call('master-key:rotate', ['--backup-confirmed' => true, '--write' => true, '--no-maintenance' => true]));

        $this->assertEverythingReadable();

        $this->post(route('login.store'), ['email' => 'sanne.visser@example.com', 'password' => 'password'])->assertSessionHasNoErrors();
        $this->assertAuthenticated();
    }

    public function test_a_household_made_while_the_keys_change_is_not_left_behind(): void
    {
        $this->fill();

        $late = null;

        try {
            app(RotateMasterKey::class)->handle(
                app(KeyRing::class)->masterKey(),
                random_bytes(32),
                progress: function (int $done) use (&$late) {
                    // A Household made with the old key in the middle of it: its key is not wrapped by the new one.
                    $late ??= DB::table('households')->insertGetId([
                        'ulid' => (string) Str::ulid(),
                        'data_key' => app(KeyRing::class)->newHouseholdKey()[1],
                        'name' => 'x', 'created_at' => now(), 'updated_at' => now(),
                    ]);
                },
            );

            $this->fail('A Household that was left on the old key must stop the rotation.');
        } catch (ProtectionException) {
            // Expected: all of it is undone.
        }

        $this->assertEverythingReadable();
    }

    public function test_only_a_dry_run_is_needed_to_know_it_would_work(): void
    {
        $this->fill();

        $count = app(RotateMasterKey::class)->handle(app(KeyRing::class)->masterKey(), random_bytes(32), dryRun: true);

        $this->assertSame(Household::count(), $count);
    }

    private function newKeyFromEnvFile(): string
    {
        preg_match('/^ABONEMEN_MASTER_KEY=(.+)$/m', (string) file_get_contents($this->directory.'/.env'), $matches);

        return trim($matches[1]);
    }
}
