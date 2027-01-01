<?php

namespace Tests\Feature\Protection;

use App\Models\User;
use App\Support\InstanceKeys;
use App\Support\KeyCustody;
use App\Support\KeyRing;
use App\Support\PendingRecoveryKey;
use App\Support\RecoveryKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A new install cannot finish setup before its recovery key is backed up: every page leads to that step, and the step
 * is done only when a few groups of the key are typed back.
 */
class RecoveryKeySetupTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'a-long-secret-the-installer-chose';

    protected function setUp(): void
    {
        parent::setUp();

        config(['abonemen.setup_token' => self::TOKEN]);
    }

    private function setUpInstance(): User
    {
        $this->post(route('setup.store'), [
            'token' => self::TOKEN,
            'name' => 'Ada Admin',
            'email' => 'ada@example.com',
            'password' => 'a-good-password-1',
            'password_confirmation' => 'a-good-password-1',
        ])->assertSessionHasNoErrors();

        return User::whereEmail('ada@example.com')->sole();
    }

    public function test_setup_sends_the_new_admin_to_the_recovery_key_step(): void
    {
        $this->setUpInstance();

        $this->assertTrue(app(KeyCustody::class)->recoveryKeyIsRequired());
        $this->assertFalse(app(KeyCustody::class)->hasRecoveryKey());
    }

    public function test_every_other_page_leads_back_to_the_step_until_it_is_done(): void
    {
        $admin = $this->setUpInstance();

        $this->get(route('home'))->assertRedirect(route('setup.recovery-key'));
        $this->get(route('dashboard', $admin->currentHousehold))->assertRedirect(route('setup.recovery-key'));
        $this->get(route('profile.edit'))->assertRedirect(route('setup.recovery-key'));
        $this->get(route('instance.households'))->assertRedirect(route('setup.recovery-key'));

        $this->get(route('setup.recovery-key'))->assertOk()->assertSee(__('Back up your recovery key'));
    }

    public function test_the_step_cannot_be_skipped_by_asking_to_continue(): void
    {
        $this->setUpInstance();

        $component = Livewire::test('recovery-key-steps', ['firstRun' => true])
            ->call('start');

        // Saying "I have saved it" only asks for the groups: nothing is kept yet.
        $component->call('saved')->assertSet('confirming', true);

        $this->assertFalse(app(KeyCustody::class)->hasRecoveryKey());
        $this->assertTrue(app(KeyCustody::class)->recoveryKeyIsRequired());

        // Confirming with nothing typed does not pass either.
        $component->call('confirm')->assertHasErrors();

        $this->assertFalse(app(KeyCustody::class)->hasRecoveryKey());
        $this->get(route('home'))->assertRedirect(route('setup.recovery-key'));
    }

    public function test_a_wrong_group_is_refused_and_names_which_one(): void
    {
        $this->setUpInstance();

        $component = Livewire::test('recovery-key-steps', ['firstRun' => true])->call('start')->call('saved');

        $positions = app(PendingRecoveryKey::class)->positions();
        $key = app(PendingRecoveryKey::class)->key();

        $typed = [];
        foreach ($positions as $position) {
            $typed[$position] = $key->groups()[$position - 1];
        }
        $typed[$positions[1]] = 'ZZZZ';

        $component->set('groups', $typed)->call('confirm')
            ->assertHasErrors(["groups.{$positions[1]}"])
            ->assertHasNoErrors(["groups.{$positions[0]}", "groups.{$positions[2]}"]);

        $this->assertFalse(app(KeyCustody::class)->hasRecoveryKey());
    }

    public function test_typing_the_asked_groups_finishes_the_step_and_frees_the_admin(): void
    {
        $admin = $this->setUpInstance();

        $component = Livewire::test('recovery-key-steps', ['firstRun' => true])->call('start')->call('saved');

        $key = app(PendingRecoveryKey::class)->key();
        $typed = [];
        foreach (app(PendingRecoveryKey::class)->positions() as $position) {
            // Typed the way a person does: lower case, with spaces around.
            $typed[$position] = ' '.strtolower($key->groups()[$position - 1]).' ';
        }

        $component->set('groups', $typed)->call('confirm')->assertHasNoErrors()->assertSet('done', true);

        $this->assertTrue(app(KeyCustody::class)->hasRecoveryKey());
        $this->assertFalse(app(KeyCustody::class)->recoveryKeyIsRequired());
        $this->assertFalse(app(PendingRecoveryKey::class)->exists(), 'Nothing of the key waits in the session any more.');

        $this->get(route('dashboard', $admin->currentHousehold))->assertOk();
        $this->get(route('setup.recovery-key'))->assertRedirect($admin->homeUrl());

        // What was kept opens the master key for the holder of the key, and for nobody else.
        $this->assertSame(app(KeyRing::class)->masterKey(), app(KeyCustody::class)->recoverMasterKey($key));
    }

    public function test_the_key_is_not_kept_in_the_database_in_any_readable_form(): void
    {
        $this->setUpInstance();

        Livewire::test('recovery-key-steps', ['firstRun' => true])->call('start');

        $key = app(PendingRecoveryKey::class)->key();
        $master = app(KeyRing::class)->masterKey();

        $this->finish($key);

        $dump = json_encode(DB::table('instance_keys')->get());
        $plain = str_replace('-', '', $key->toString());

        foreach ([$key->toString(), $plain, strtolower($plain), base64_encode($master), bin2hex($master), KeyRing::formatMasterKey($master)] as $secret) {
            $this->assertStringNotContainsString($secret, $dump);
        }

        // Only the public half is kept, and it cannot make the secret.
        $this->assertSame(base64_encode($key->publicKey()), DB::table('instance_keys')->where('name', InstanceKeys::RECOVERY_PUBLIC)->value('value'));
    }

    public function test_the_key_can_be_downloaded_while_it_waits_and_never_after(): void
    {
        $this->setUpInstance();

        $this->get(route('recovery-key.download'))->assertNotFound();

        Livewire::test('recovery-key-steps', ['firstRun' => true])->call('start');

        $key = app(PendingRecoveryKey::class)->key();

        $response = $this->get(route('recovery-key.download'))
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="abonemen-recovery-key.txt"');

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString($key->toString(), $response->getContent());

        $this->finish($key);

        $this->get(route('recovery-key.download'))->assertNotFound();
    }

    public function test_the_session_holds_the_key_only_while_it_waits_and_never_the_master_key(): void
    {
        $this->setUpInstance();

        Livewire::test('recovery-key-steps', ['firstRun' => true])->call('start');

        $key = app(PendingRecoveryKey::class)->key();
        $master = app(KeyRing::class)->masterKey();

        $this->assertStringNotContainsString(base64_encode($master), json_encode(session()->all()));

        $this->finish($key);

        $session = json_encode(session()->all());
        $this->assertStringNotContainsString($key->toString(), $session);
        $this->assertStringNotContainsString(base64_encode($master), $session);
    }

    public function test_throwing_a_key_away_makes_the_next_one_a_different_key(): void
    {
        $this->setUpInstance();

        $component = Livewire::test('recovery-key-steps', ['firstRun' => true])->call('start');
        $first = app(PendingRecoveryKey::class)->key()->toString();

        $component->call('discard');
        $this->assertFalse(app(PendingRecoveryKey::class)->exists());

        $component->call('start');
        $this->assertNotSame($first, app(PendingRecoveryKey::class)->key()->toString());
    }

    public function test_the_step_is_for_the_instance_admin_only(): void
    {
        $this->setUpInstance();
        auth()->logout();

        $this->get(route('setup.recovery-key'))->assertRedirect(route('login'));

        $member = User::factory()->withHousehold()->create();

        $this->actingAs($member)->get(route('setup.recovery-key'))->assertNotFound();
        $this->actingAs($member)->get(route('recovery-key.download'))->assertNotFound();

        Livewire::actingAs($member)->test('recovery-key-steps', ['firstRun' => true])->call('start')->assertNotFound();
    }

    public function test_other_people_are_not_held_back_by_the_step(): void
    {
        $this->setUpInstance();

        $member = User::factory()->withHousehold()->create();

        $this->actingAs($member)->get(route('dashboard', $member->currentHousehold))->assertOk();
    }

    public function test_an_install_that_was_never_asked_is_not_held_back(): void
    {
        $admin = User::factory()->instanceAdmin()->withHousehold()->create();

        $this->actingAs($admin)->get(route('dashboard', $admin->currentHousehold))->assertOk();
        $this->actingAs($admin)->get(route('setup.recovery-key'))->assertRedirect($admin->homeUrl());
    }

    private function finish(RecoveryKey $key): void
    {
        $component = Livewire::test('recovery-key-steps', ['firstRun' => true])->call('saved');

        $typed = [];
        foreach (app(PendingRecoveryKey::class)->positions() as $position) {
            $typed[$position] = $key->groups()[$position - 1];
        }

        $component->set('groups', $typed)->call('confirm')->assertHasNoErrors();
    }
}
