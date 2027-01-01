<?php

namespace Tests\Feature\Instance;

use App\Exceptions\ProtectionException;
use App\Models\User;
use App\Support\KeyCustody;
use App\Support\KeyRing;
use App\Support\PendingRecoveryKey;
use App\Support\RecoveryKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * An install made before recovery keys existed makes one from the Instance Admin section, without downtime, and
 * replaces it later the same way. Only an Instance Admin who passed the doors can.
 */
class AdminKeysTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->instanceAdmin()->withHousehold()->create();
    }

    private function inside(): static
    {
        return $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);
    }

    /**
     * @return array<int, string>
     */
    private function typedBack(RecoveryKey $key): array
    {
        return collect(app(PendingRecoveryKey::class)->positions())->mapWithKeys(fn (int $position) => [$position => $key->groups()[$position - 1]])->all();
    }

    private function makeRecoveryKey(): RecoveryKey
    {
        $component = Livewire::actingAs($this->admin)->test('recovery-key-steps')->call('start')->call('saved');

        $key = app(PendingRecoveryKey::class)->key();

        $component->set('groups', $this->typedBack($key))->call('confirm')->assertHasNoErrors()->assertSet('done', true);

        return $key;
    }

    public function test_an_install_without_a_recovery_key_is_told_quietly_on_the_general_page(): void
    {
        $this->inside()->get(route('instance.general'))
            ->assertOk()
            ->assertSee('data-test="recovery-key-warning"', false)
            ->assertSee(__('Recovery key: not set up.'));
    }

    public function test_the_warning_does_not_block_anything(): void
    {
        foreach (['instance.households', 'instance.health', 'instance.users', 'instance.connections', 'instance.email', 'instance.server'] as $route) {
            $this->inside()->get(route($route))->assertOk();
        }
    }

    public function test_the_warning_is_gone_once_the_key_is_set_up(): void
    {
        $this->makeRecoveryKey();

        $this->inside()->get(route('instance.general'))->assertOk()->assertDontSee('recovery-key-warning');
    }

    public function test_the_keys_page_says_plainly_what_the_admin_is_responsible_for(): void
    {
        $this->inside()->get(route('instance.keys'))
            ->assertOk()
            ->assertSee(__('Your responsibility'))
            ->assertSee('ABONEMEN_MASTER_KEY')
            ->assertSee(__('Abonemen cannot recover either of them for you.'))
            ->assertSee('master-key:rotate')
            ->assertSee('master-key:recover');
    }

    public function test_the_keys_page_never_shows_either_key(): void
    {
        $key = $this->makeRecoveryKey();
        $master = config('protection.master_key');

        $html = $this->inside()->get(route('instance.keys'))->assertOk()->getContent();

        $this->assertStringNotContainsString($master, $html);
        $this->assertStringNotContainsString(substr($master, 7), $html);
        $this->assertStringNotContainsString($key->toString(), $html);
        $this->assertStringContainsString(__('Set up'), $html);
    }

    public function test_an_existing_install_makes_its_recovery_key_without_downtime(): void
    {
        // An install from before recovery keys: data, and no keys stored.
        DB::table('instance_keys')->delete();
        app(KeyRing::class)->flush();

        $this->assertFalse(app(KeyCustody::class)->hasRecoveryKey());

        $key = $this->makeRecoveryKey();

        $this->assertTrue(app(KeyCustody::class)->hasRecoveryKey());
        $this->assertSame(app(KeyRing::class)->masterKey(), app(KeyCustody::class)->recoverMasterKey($key));

        // Everything was readable all along, and still is.
        $this->inside()->get(route('dashboard', $this->admin->currentHousehold))->assertOk();
        $this->assertNotNull($this->admin->fresh()->name);
    }

    public function test_a_new_key_replaces_the_old_one_only_when_confirmed(): void
    {
        $old = $this->makeRecoveryKey();

        $component = Livewire::actingAs($this->admin)->test('recovery-key-steps')->call('start')->call('saved');
        $new = app(PendingRecoveryKey::class)->key();

        // Until it is confirmed, the old key is the one that works.
        $this->assertSame(app(KeyRing::class)->masterKey(), app(KeyCustody::class)->recoverMasterKey($old));

        $component->set('groups', $this->typedBack($new))->call('confirm')->assertHasNoErrors();

        $this->assertSame(app(KeyRing::class)->masterKey(), app(KeyCustody::class)->recoverMasterKey($new));

        $this->expectException(ProtectionException::class);
        app(KeyCustody::class)->recoverMasterKey($old);
    }

    public function test_a_wrong_confirmation_keeps_everything_as_it_was(): void
    {
        $old = $this->makeRecoveryKey();

        Livewire::actingAs($this->admin)->test('recovery-key-steps')->call('start')->call('saved')
            ->set('groups', collect(app(PendingRecoveryKey::class)->positions())->mapWithKeys(fn ($p) => [$p => 'ZZZZ'])->all())
            ->call('confirm')
            ->assertHasErrors()
            ->assertSet('done', false);

        $this->assertSame(app(KeyRing::class)->masterKey(), app(KeyCustody::class)->recoverMasterKey($old));
    }

    public function test_no_recovery_key_is_made_while_the_master_key_does_not_match(): void
    {
        $this->makeRecoveryKey();

        config(['protection.master_key' => KeyRing::formatMasterKey(random_bytes(32))]);
        app(KeyRing::class)->flush();

        Livewire::actingAs($this->admin)->test('recovery-key-steps')->call('start')->assertHasErrors('recovery');

        $this->assertFalse(app(PendingRecoveryKey::class)->exists());
    }

    public function test_the_keys_page_keeps_the_doors_of_the_section(): void
    {
        $this->get(route('instance.keys'))->assertNotFound();
        $this->actingAs(User::factory()->withHousehold()->create())->get(route('instance.keys'))->assertNotFound();

        $noSecondFactor = User::factory()->withHousehold()->create(['is_instance_admin' => true]);
        $this->actingAs($noSecondFactor)->get(route('instance.keys'))->assertRedirect(route('security.edit'));
        $this->actingAs($this->admin)->get(route('instance.keys'))->assertRedirect(route('password.confirm'));
    }

    public function test_a_member_cannot_make_or_confirm_a_recovery_key(): void
    {
        $member = User::factory()->withHousehold()->create();

        Livewire::actingAs($member)->test('recovery-key-steps')->call('start')->assertNotFound();

        $this->assertFalse(app(PendingRecoveryKey::class)->exists());
        $this->assertFalse(app(KeyCustody::class)->hasRecoveryKey());
    }

    public function test_a_member_cannot_download_a_pending_key(): void
    {
        Livewire::actingAs($this->admin)->test('recovery-key-steps')->call('start');

        $this->actingAs(User::factory()->withHousehold()->create())->get(route('recovery-key.download'))->assertNotFound();
    }

    public function test_the_server_page_says_whether_the_recovery_key_is_set_up(): void
    {
        $this->inside()->get(route('instance.server'))->assertOk()->assertSee(__('Not set up'));

        $this->makeRecoveryKey();

        $this->inside()->get(route('instance.server'))->assertOk()->assertDontSee(__('Not set up'));
    }
}
