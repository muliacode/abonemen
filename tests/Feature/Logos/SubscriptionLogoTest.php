<?php

namespace Tests\Feature\Logos;

use App\Actions\Subscriptions\DeleteSubscription;
use App\Enums\HouseholdPermission;
use App\Enums\HouseholdRole;
use App\Enums\PermissionScope;
use App\Exceptions\ProtectionException;
use App\Models\Household;
use App\Models\Subscription;
use App\Models\SubscriptionLogo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\MakesPictures;
use Tests\TestCase;

/**
 * An Editor gives a Subscription a logo. It is stored protected, read only through a route that checks the Subscription,
 * and never a file on disk.
 */
class SubscriptionLogoTest extends TestCase
{
    use BuildsSubscriptions, MakesPictures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
    }

    private function upload(User $user, Subscription $subscription, string $content, string $name = 'logo.png')
    {
        return $this->actingAs($user)->post(
            route('subscriptions.logo.store', [$this->household, $subscription->id]),
            ['logo' => UploadedFile::fake()->createWithContent($name, $content)],
        );
    }

    private function show(User $user, Subscription $subscription)
    {
        return $this->actingAs($user)->get(route('subscriptions.logo.show', [$this->household, $subscription->id]));
    }

    public function test_an_owner_and_an_editor_can_upload_a_logo(): void
    {
        foreach ([HouseholdRole::Owner, HouseholdRole::Editor] as $role) {
            $subscription = $this->subscription();

            $this->upload($this->userWith($role), $subscription, $this->png(300, 200))
                ->assertRedirect(route('subscriptions.show', [$this->household, $subscription->id]))
                ->assertSessionHas('confirmation', 'Logo saved.')
                ->assertSessionHasNoErrors();

            $logo = SubscriptionLogo::where('subscription_id', $subscription->id)->sole();
            $this->assertSame('upload', $logo->source);
            $this->assertSame($this->household->id, $logo->household_id);
            $this->assertSame([128, 128, IMAGETYPE_PNG], $this->describe($logo->bytes()));
        }
    }

    public function test_a_viewer_cannot_upload_and_nothing_is_stored(): void
    {
        $subscription = $this->subscription();

        $this->upload($this->userWith(HouseholdRole::Viewer), $subscription, $this->png())->assertForbidden();

        $this->assertSame(0, SubscriptionLogo::count());
    }

    public function test_someone_outside_the_household_cannot_upload_or_read(): void
    {
        $subscription = $this->subscription();
        $stranger = $this->userWith(HouseholdRole::Owner, Household::factory()->create());

        $this->upload($stranger, $subscription, $this->png())->assertForbidden();
        $this->show($stranger, $subscription)->assertForbidden();
    }

    public function test_a_subscription_of_another_household_is_not_reached_through_this_one(): void
    {
        $other = Household::factory()->create();
        $foreign = $this->subscription(['holder_id' => $this->memberOf($this->userWith(HouseholdRole::Owner, $other), $other)->id], $other);
        $foreign->logo()->create(['household_id' => $other->id, 'image' => base64_encode($this->png()), 'source' => 'upload']);

        $this->show($this->owner, $foreign)->assertNotFound();
        $this->upload($this->owner, $foreign, $this->png())->assertNotFound();
    }

    public function test_a_second_upload_replaces_the_first(): void
    {
        $subscription = $this->subscription();

        $this->upload($this->owner, $subscription, $this->png(64, 64));
        $first = SubscriptionLogo::sole();

        $this->upload($this->owner, $subscription, $this->jpeg(90, 90));

        $this->assertSame(1, SubscriptionLogo::count());
        $this->assertSame($first->id, SubscriptionLogo::sole()->id);
        $this->assertNotSame($first->image, SubscriptionLogo::sole()->image);
    }

    public function test_the_logo_is_stored_protected_and_is_never_a_file(): void
    {
        $before = File::allFiles(storage_path('app'));
        $picture = $this->png(64, 64);
        $subscription = $this->subscription();

        $this->upload($this->owner, $subscription, $picture);

        $stored = (string) DB::table('subscription_logos')->value('image');
        $logo = base64_encode(SubscriptionLogo::sole()->bytes());

        // What a raw database dump shows is neither the picture nor its base64.
        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString(substr($logo, 0, 40), $stored);
        $this->assertStringNotContainsString('iVBORw0KGgo', $stored);
        $this->assertStringNotContainsString('PNG', (string) base64_decode($stored, true));

        // Nothing was left in the application's storage, where a web server or a backup could find it.
        $this->assertCount(count($before), File::allFiles(storage_path('app')));
        $this->assertSame([], glob(public_path('storage/*')) ?: []);
    }

    public function test_it_is_read_back_through_the_household_key_only(): void
    {
        $subscription = $this->subscription();
        $this->upload($this->owner, $subscription, $this->png());
        $raw = (string) DB::table('subscription_logos')->value('image');

        // Moved to another Household, the same bytes cannot be read.
        $other = Household::factory()->create();
        DB::table('subscription_logos')->update(['household_id' => $other->id]);

        $this->expectException(ProtectionException::class);

        SubscriptionLogo::sole()->image;
    }

    public function test_it_is_served_as_a_private_png_that_cannot_be_sniffed_as_anything_else(): void
    {
        $subscription = $this->subscription();
        $this->upload($this->owner, $subscription, $this->png());

        $response = $this->show($this->userWith(HouseholdRole::Viewer), $subscription)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('public', (string) $response->headers->get('Cache-Control'));
        $this->assertStringStartsWith('inline', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame([128, 128, IMAGETYPE_PNG], $this->describe($response->getContent()));
    }

    public function test_a_subscription_without_a_logo_has_none_to_read(): void
    {
        $this->show($this->owner, $this->subscription())->assertNotFound();
    }

    public function test_someone_who_may_not_read_the_subscription_may_not_read_its_logo(): void
    {
        $user = User::factory()->create();
        $this->household->members()->create(['name' => $user->name, 'user_id' => $user->id]);
        $role = Role::create(['name' => 'self-only', 'guard_name' => 'web', 'household_id' => $this->household->id]);
        $role->givePermissionTo(Permission::findOrCreate(HouseholdPermission::ReadData->named(PermissionScope::Own), 'web'));
        $user->assignHouseholdRole($this->household, 'self-only');
        $user = $user->fresh();

        $own = $this->subscription(['holder_id' => $this->memberOf($user)->id]);
        $others = $this->subscription();

        foreach ([$own, $others] as $subscription) {
            $subscription->logo()->create(['household_id' => $this->household->id, 'image' => base64_encode($this->png()), 'source' => 'upload']);
        }

        $this->show($user, $own)->assertOk();
        $this->show($user, $others)->assertForbidden();
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $subscription = $this->subscription();

        $this->get(route('subscriptions.logo.show', [$this->household, $subscription->id]))->assertRedirect(route('login'));
    }

    // --- What is refused ---

    public function test_a_file_that_is_not_a_picture_is_refused_with_a_reason_and_nothing_changes(): void
    {
        $subscription = $this->subscription();
        $this->upload($this->owner, $subscription, $this->png());
        $kept = SubscriptionLogo::sole()->image;

        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';

        foreach ([['logo.svg', $svg], ['logo.png', $svg], ['logo.png', '<?php echo 1;'], ['logo.gif', 'GIF89a'], ['logo.png', "%PDF-1.4\n"]] as [$name, $content]) {
            $this->upload($this->owner, $subscription, $content, $name)
                ->assertRedirect(route('subscriptions.show', [$this->household, $subscription->id]))
                ->assertSessionHasErrors('logo')
                ->assertSessionMissing('confirmation');
        }

        $this->assertSame($kept, SubscriptionLogo::sole()->image);
    }

    public function test_a_picture_that_is_too_large_is_refused(): void
    {
        $subscription = $this->subscription();

        $this->upload($this->owner, $subscription, $this->png().str_repeat('0', 513 * 1024))->assertSessionHasErrors('logo');
        $this->upload($this->owner, $subscription, $this->png(2100, 20))->assertSessionHasErrors('logo');

        $this->assertSame(0, SubscriptionLogo::count());
    }

    public function test_no_file_at_all_is_refused(): void
    {
        $subscription = $this->subscription();

        $this->actingAs($this->owner)
            ->post(route('subscriptions.logo.store', [$this->household, $subscription->id]), [])
            ->assertSessionHasErrors('logo');
    }

    public function test_a_logo_goes_away_with_its_subscription_and_its_household(): void
    {
        $subscription = $this->subscription();
        $this->upload($this->owner, $subscription, $this->png());

        app(DeleteSubscription::class)->handle($subscription);

        $this->assertSame(0, SubscriptionLogo::count());
    }
}
