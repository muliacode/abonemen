<?php

namespace Tests\Feature\Subscriptions;

use App\Enums\HouseholdRole;
use App\Enums\PaymentStatus;
use App\Models\Household;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\SubscriptionLogo;
use App\Models\Tag;
use App\Models\User;
use App\Support\ContributorRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\MakesPictures;
use Tests\TestCase;

/**
 * A Contributor changes only what their own Member holds. This is the same check as ContributorSurfacesTest, on the
 * surfaces that came after it: logos (upload, remove, fetch, read), Tags, the overdue Payments on the dashboard, and the
 * other Households' ids.
 */
class ContributorOnLogosTagsAndPaymentsTest extends TestCase
{
    use BuildsSubscriptions, MakesPictures, RefreshDatabase;

    private User $contributor;

    private Subscription $mine;

    private Subscription $theirs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->travelTo('2027-03-10 12:00:00');

        $this->contributor = $this->userWith(HouseholdRole::Contributor);
        $this->mine = $this->subscription(['name' => 'Mine', 'holder_id' => $this->memberOf($this->contributor)->id]);
        $this->theirs = $this->subscription(['name' => 'Theirs']);
    }

    private function upload(Subscription $subscription, string $content): TestResponse
    {
        return $this->actingAs($this->contributor)->post(
            route('subscriptions.logo.store', [$this->household, $subscription->id]),
            ['logo' => UploadedFile::fake()->createWithContent('logo.png', $content)],
        );
    }

    private function panel(Subscription $subscription): Testable
    {
        return Livewire::actingAs($this->contributor)->test('subscription-logo-panel', ['household' => $this->household, 'subscription' => $subscription->id]);
    }

    private function form(array $parameters): Testable
    {
        return Livewire::actingAs($this->contributor)->test('subscription-form', ['household' => $this->household, ...$parameters]);
    }

    private function tag(string $name, ?Household $household = null): Tag
    {
        return Tag::factory()->create(['household_id' => ($household ?? $this->household)->id, 'name' => $name]);
    }

    // Logos.

    public function test_a_contributor_uploads_a_logo_for_what_they_hold_and_not_for_what_others_hold(): void
    {
        $this->upload($this->mine, $this->png())->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1, SubscriptionLogo::query()->where('subscription_id', $this->mine->id)->count());

        $this->upload($this->theirs, $this->png())->assertForbidden();
        $this->assertSame(0, SubscriptionLogo::query()->where('subscription_id', $this->theirs->id)->count());
    }

    public function test_a_contributor_cannot_replace_the_logo_someone_else_gave_a_subscription(): void
    {
        $this->actingAs($this->owner)->post(
            route('subscriptions.logo.store', [$this->household, $this->theirs->id]),
            ['logo' => UploadedFile::fake()->createWithContent('logo.png', $this->png(64, 64))],
        )->assertRedirect();
        $before = SubscriptionLogo::query()->where('subscription_id', $this->theirs->id)->sole()->image;

        $this->upload($this->theirs, $this->jpeg(90, 90))->assertForbidden();

        $this->assertSame($before, SubscriptionLogo::query()->where('subscription_id', $this->theirs->id)->sole()->image);
    }

    public function test_a_contributor_reads_every_logo_of_the_household_as_any_member_does(): void
    {
        $this->theirs->logo()->create(['household_id' => $this->household->id, 'image' => base64_encode($this->png()), 'source' => 'upload']);

        $this->actingAs($this->contributor)->get(route('subscriptions.logo.show', [$this->household, $this->theirs->id]))->assertOk();
    }

    public function test_a_contributor_removes_the_logo_of_what_they_hold_and_not_of_what_others_hold(): void
    {
        foreach ([$this->mine, $this->theirs] as $subscription) {
            $subscription->logo()->create(['household_id' => $this->household->id, 'image' => base64_encode($this->png()), 'source' => 'upload']);
        }

        $this->panel($this->theirs)->call('remove')->assertForbidden();
        $this->assertSame(1, SubscriptionLogo::query()->where('subscription_id', $this->theirs->id)->count());

        $this->panel($this->mine)->call('remove')->assertHasNoErrors();
        $this->assertSame(0, SubscriptionLogo::query()->where('subscription_id', $this->mine->id)->count());
    }

    public function test_a_contributor_cannot_fetch_the_website_icon_of_what_others_hold(): void
    {
        $this->theirs->update(['url' => 'https://example.com']);

        // No request leaves the server: the refusal comes first (the test case fails on any stray request).
        $this->panel($this->theirs)->call('fetchIcon')->assertForbidden();
        $this->assertSame(0, SubscriptionLogo::query()->where('subscription_id', $this->theirs->id)->count());
    }

    public function test_the_logo_buttons_show_only_on_what_they_hold(): void
    {
        $this->panel($this->mine)->assertSeeHtml('name="logo"');
        $this->panel($this->theirs)->assertDontSeeHtml('name="logo"');
    }

    public function test_the_logo_of_another_households_subscription_is_not_reached_through_this_one(): void
    {
        $other = Household::factory()->create();
        $foreign = $this->subscription(['holder_id' => $this->memberOf($this->userWith(HouseholdRole::Owner, $other), $other)->id], $other);

        $this->actingAs($this->contributor)->get(route('subscriptions.logo.show', [$this->household, $foreign->id]))->assertNotFound();
        $this->upload($foreign, $this->png())->assertNotFound();
        $this->panel($foreign)->assertNotFound();
    }

    // Tags.

    public function test_a_contributor_chooses_existing_tags_on_their_own_subscription_and_makes_no_new_ones(): void
    {
        $this->tag('Family');

        $form = $this->form(['subscription' => $this->mine->id])
            ->set('tagInput', 'family')->call('addTag')->assertHasNoErrors()
            ->set('tagInput', 'Brand new')->call('addTag')->assertHasErrors(['tagInput']);

        // What was refused stays out of the chips, and saving with it still typed is refused too.
        $this->assertSame(['Family'], $form->get('tags'));
        $form->call('save')->assertHasErrors(['tagInput']);
        $this->assertSame([], $this->mine->tags()->get()->map(fn (Tag $tag) => $tag->name)->values()->all());

        $form->set('tagInput', '')->call('save')->assertHasNoErrors();

        $this->assertSame(['Family'], $this->mine->tags()->get()->map(fn (Tag $tag) => $tag->name)->values()->all());
        $this->assertSame(1, Tag::count());
    }

    public function test_tags_cannot_be_made_by_changing_the_chips_in_the_browser(): void
    {
        $this->tag('Family');

        $this->form(['subscription' => $this->mine->id])
            ->set('tags', ['Family', 'Smuggled'])
            ->call('save')
            ->assertHasErrors(['tagInput']);

        $this->assertSame(1, Tag::count());
        $this->assertSame([], $this->mine->tags()->get()->map(fn (Tag $tag) => $tag->name)->values()->all());
    }

    public function test_a_contributor_cannot_tag_a_new_subscription_with_a_tag_of_another_household(): void
    {
        $this->tag('Secret', Household::factory()->create());

        $this->form([])
            ->set('name', 'Netflix')->set('price', '9.99')->set('nextPaymentDate', '2027-04-01')
            ->set('tags', ['Secret'])
            ->call('save')
            ->assertHasErrors(['tagInput']);

        $this->assertSame(1, Tag::count());
        $this->assertSame(2, Subscription::count());
    }

    public function test_a_contributor_cannot_change_the_tags_of_a_subscription_someone_else_holds(): void
    {
        $this->tag('Family');

        $this->form(['subscription' => $this->theirs->id])->assertForbidden();
        $this->assertSame([], $this->theirs->tags()->get()->map(fn (Tag $tag) => $tag->name)->values()->all());
    }

    public function test_a_contributor_cannot_add_rename_or_delete_the_households_tags(): void
    {
        $tag = $this->tag('Family');

        $list = fn () => Livewire::actingAs($this->contributor)->test('household-list', ['household' => $this->household, 'kind' => 'tag']);

        $list()->set('newName', 'Brand new')->call('add')->assertForbidden();
        $list()->call('edit', $tag->id)->assertForbidden();
        $list()->call('confirmDelete', $tag->id)->assertForbidden();
        $list()->call('delete')->assertForbidden();

        $this->assertSame(['Family'], Tag::query()->get()->map(fn (Tag $tag) => $tag->name)->all());
    }

    // Payments the dashboard asks about.

    public function test_the_overdue_payments_on_the_dashboard_can_be_answered_only_for_what_they_hold(): void
    {
        $this->household->update(['tracking_mode' => 'recorded', 'recorded_since' => '2027-01-01']);
        $mine = Payment::factory()->create(['subscription_id' => $this->mine->id, 'due_on' => '2027-03-03']);
        $theirs = Payment::factory()->create(['subscription_id' => $this->theirs->id, 'due_on' => '2027-03-03']);

        $block = fn () => Livewire::actingAs($this->contributor)->test('needs-action', ['household' => $this->household]);

        foreach (['pay', 'skip'] as $action) {
            $block()->call($action, $theirs->id)->assertForbidden();
        }

        $this->assertSame(PaymentStatus::Due, $theirs->fresh()->status);

        $block()->call('skip', $mine->id)->assertHasNoErrors();
        $this->assertSame(PaymentStatus::Skipped, $mine->fresh()->status);
    }

    public function test_a_payment_of_another_household_cannot_be_answered_by_its_id(): void
    {
        $other = Household::factory()->create();
        $foreign = $this->subscription(['holder_id' => $this->memberOf($this->userWith(HouseholdRole::Owner, $other), $other)->id], $other);
        $payment = Payment::factory()->create(['subscription_id' => $foreign->id, 'due_on' => '2027-03-03']);

        foreach (['needs-action', 'payments-list'] as $component) {
            foreach (['pay', 'skip'] as $action) {
                Livewire::actingAs($this->contributor)->test($component, ['household' => $this->household])
                    ->call($action, $payment->id)
                    ->assertNotFound();
            }
        }

        $this->assertSame(PaymentStatus::Due, $payment->fresh()->status);
    }

    // The role itself.

    public function test_an_owner_of_another_household_cannot_switch_deleting_on_here(): void
    {
        $other = Household::factory()->create();
        $strangerOwner = $this->userWith(HouseholdRole::Owner, $other);

        // Someone who is not in the Household does not even open its details.
        Livewire::actingAs($strangerOwner)->test('pages::households.edit', ['household' => $this->household])->assertForbidden();

        $this->assertFalse(app(ContributorRole::class)->mayDelete($this->household));

        // Switching it on in their own Household leaves this one as it was.
        app(ContributorRole::class)->allowDelete($other, true);

        $this->assertFalse(app(ContributorRole::class)->mayDelete($this->household));
        $this->assertFalse($this->contributor->can('delete', $this->mine));
    }

    public function test_a_contributor_cannot_raise_their_own_role_or_open_the_households_settings(): void
    {
        $member = $this->memberOf($this->contributor);

        $page = fn () => Livewire::actingAs($this->contributor)->test('pages::households.members', ['household' => $this->household]);

        $page()->call('edit', $member->id)->assertForbidden();
        $page()->set('editRole', 'owner')->call('saveEdit')->assertForbidden();
        $page()->call('confirmRemove', $this->memberOf($this->owner)->id)->assertForbidden();

        Livewire::actingAs($this->contributor)->test('pages::households.connections', ['household' => $this->household])->assertForbidden();

        $this->assertSame(HouseholdRole::Contributor, $this->contributor->fresh()->householdRole($this->household));
    }

    public function test_the_edit_page_does_not_promise_a_contributor_they_can_change_who_holds_it(): void
    {
        $url = route('subscriptions.edit', [$this->household, $this->mine->id]);

        $this->actingAs($this->contributor)->get($url)->assertOk()
            ->assertSee('Change anything except who holds it.')
            ->assertDontSee('including who holds it');

        $this->actingAs($this->owner)->get($url)->assertOk()->assertSee('Change anything, including who holds it.');
    }
}
