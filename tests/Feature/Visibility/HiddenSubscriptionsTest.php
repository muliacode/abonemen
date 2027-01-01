<?php

namespace Tests\Feature\Visibility;

use App\Enums\HouseholdVisibility;
use App\Enums\PaymentStatus;
use App\Enums\Visibility;
use App\Export\ExportContext;
use App\Export\ExportPart;
use App\Export\ExportRegistry;
use App\Export\ExportScope;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\Tag;
use App\Models\User;
use App\Support\NeedsAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\BuildsVisibility;
use Tests\Concerns\MakesPictures;
use Tests\TestCase;

/**
 * A Subscription a Viewer or a Contributor may not see is in none of the views they use: not the list, the search, the Tag
 * filter, the dashboard, its totals, the "needs your attention" block, the "To confirm" page, its own page and price
 * history, its logo, an export or anything in between. It is not even found: the answer is the one for an address that
 * does not exist.
 *
 * The Household hides its default and is in Recorded mode, on 10 March 2027 in Amsterdam. "Secret Spa" is Restricted, in
 * a currency nothing else uses, has a Tag, a logo and an overdue Payment; "Secret Trial" follows the Household's default
 * and is a Trial whose last day to cancel is two days away.
 */
class HiddenSubscriptionsTest extends TestCase
{
    use BuildsSubscriptions, BuildsVisibility, MakesPictures, RefreshDatabase;

    private Subscription $spa;

    private Subscription $trial;

    private Subscription $plain;

    private Tag $tag;

    private Payment $payment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->travelTo('2027-03-10 12:00:00');
        $this->household->update(['tracking_mode' => 'recorded', 'recorded_since' => '2027-01-01', 'default_visibility' => HouseholdVisibility::Hidden]);
        $this->makeEveryone();

        $this->plain = $this->subscription(['name' => 'Plain Netflix', 'currency' => 'EUR', 'price_minor' => 1299, 'visibility' => Visibility::Everyone, 'next_payment_date' => '2027-03-20', 'cycle_start_date' => '2027-01-20']);
        $this->spa = $this->subscription(['name' => 'Secret Spa', 'currency' => 'USD', 'price_minor' => 12345, 'visibility' => Visibility::Restricted, 'next_payment_date' => '2027-03-15', 'cycle_start_date' => '2027-01-15']);
        $this->trial = $this->subscription(['name' => 'Secret Trial', 'currency' => 'GBP', 'price_minor' => 777, 'status' => 'trial', 'trial_ends_on' => '2027-03-14', 'trial_cancel_by' => '2027-03-12', 'trial_converts' => true, 'next_payment_date' => '2027-03-14', 'cycle_start_date' => '2027-03-14']);

        $this->tag = Tag::factory()->create(['household_id' => $this->household->id, 'name' => 'Hush']);
        $this->spa->tags()->attach($this->tag);
        $this->spa->logo()->create(['household_id' => $this->household->id, 'image' => base64_encode($this->png()), 'source' => 'upload']);
        $this->payment = Payment::factory()->create(['subscription_id' => $this->spa->id, 'due_on' => '2027-03-03']);
    }

    /**
     * The people who may not see the Subscriptions above.
     *
     * @return array<string, User>
     */
    private function outsiders(): array
    {
        return ['viewer' => $this->people['viewer'], 'contributor' => $this->people['contributor']];
    }

    /**
     * The people who see everything.
     *
     * @return array<string, User>
     */
    private function insiders(): array
    {
        return ['owner' => $this->people['owner'], 'editor' => $this->people['editor']];
    }

    public function test_the_list_and_its_search_and_filters_never_show_it(): void
    {
        foreach ($this->outsiders() as $who => $user) {
            $list = Livewire::actingAs($user)->test('pages::subscriptions.index', ['current_household' => $this->household]);

            $list->assertSee('Plain Netflix')->assertDontSee('Secret Spa')->assertDontSee('Secret Trial');

            foreach (['Secret', 'Spa', 'hush', '123'] as $term) {
                $list->set('search', $term)->assertDontSee('Secret Spa', false);
                $this->assertSame([], $list->instance()->rows->pluck('name')->all(), "{$who} searching {$term}");
            }

            $list->set('search', '')->set('tag', (string) $this->tag->id);
            $this->assertSame([], $list->instance()->rows->all(), "{$who} filtering by the Tag");
        }

        foreach ($this->insiders() as $who => $user) {
            $list = Livewire::actingAs($user)->test('pages::subscriptions.index', ['current_household' => $this->household]);

            $this->assertEqualsCanonicalizing(['Plain Netflix', 'Secret Spa', 'Secret Trial'], $list->instance()->rows->pluck('name')->all(), $who);
        }
    }

    public function test_the_dashboard_and_its_totals_leave_it_out(): void
    {
        foreach ($this->outsiders() as $who => $user) {
            $page = $this->actingAs($user)->get(route('dashboard', $this->household))->assertOk();

            $page->assertSee('Plain Netflix')->assertDontSee('Secret Spa')->assertDontSee('Secret Trial')->assertDontSee('123.45', false)->assertDontSee('7.77', false)->assertDontSee('Needs your attention');
            $page->assertSee('Showing the subscriptions you can see.');

            $totals = Livewire::actingAs($user)->test('pages::dashboard', ['current_household' => $this->household])->instance()->figures->totals;
            $this->assertSame(['EUR'], array_map(fn ($total) => $total->currency, $totals), "{$who} sums only what they see, in the currencies of what they see");
        }

        $owner = $this->actingAs($this->owner)->get(route('dashboard', $this->household))->assertOk();
        $owner->assertSee('Secret Spa')->assertSee('123.45', false)->assertDontSee('Showing the subscriptions you can see.');

        $totals = Livewire::actingAs($this->people['editor'])->test('pages::dashboard', ['current_household' => $this->household])->instance()->figures->totals;
        $this->assertContains('USD', array_map(fn ($total) => $total->currency, $totals));
    }

    public function test_the_needs_attention_list_and_its_payments_leave_it_out(): void
    {
        $names = fn (User $user) => array_map(fn ($item) => $item->subscription->name, app(NeedsAction::class)->forUser($user, $this->household));

        foreach ($this->outsiders() as $who => $user) {
            $this->assertSame([], array_values(array_intersect($names($user), ['Secret Spa', 'Secret Trial'])), $who);

            Livewire::actingAs($user)->test('needs-action', ['household' => $this->household])->assertDontSee('Secret Spa')->assertDontSee('Secret Trial');
        }

        $this->assertContains('Secret Spa', $names($this->owner), 'The overdue Payment is listed for someone who sees it.');
        $this->assertContains('Secret Trial', $names($this->people['editor']));
    }

    public function test_the_to_confirm_page_and_an_answer_to_it_leave_it_out(): void
    {
        foreach ($this->outsiders() as $who => $user) {
            $this->actingAs($user)->get(route('payments.index', $this->household))->assertOk()->assertDontSee('Secret Spa')->assertSee('Showing the subscriptions you can see.');

            // The Payment's own id, asked for directly, is not found either.
            Livewire::actingAs($user)->test('payments-list', ['household' => $this->household])->call('pay', $this->payment->id)->assertNotFound();
            Livewire::actingAs($user)->test('needs-action', ['household' => $this->household])->call('skip', $this->payment->id)->assertNotFound();
        }

        $this->assertSame(PaymentStatus::Due, $this->payment->fresh()->status);

        $this->actingAs($this->owner)->get(route('payments.index', $this->household))->assertSee('Secret Spa')->assertDontSee('Showing the subscriptions you can see.');
    }

    public function test_its_page_its_edit_page_its_price_history_and_its_logo_are_not_found(): void
    {
        foreach ($this->outsiders() as $who => $user) {
            foreach (['subscriptions.show', 'subscriptions.edit', 'subscriptions.logo.show'] as $route) {
                $this->actingAs($user)->get(route($route, [$this->household, $this->spa->id]))->assertNotFound();
                $this->actingAs($user)->get(route($route, [$this->household, $this->trial->id]))->assertNotFound();
            }

            $this->actingAs($user)->post(route('subscriptions.logo.store', [$this->household, $this->spa->id]))->assertNotFound();

            Livewire::actingAs($user)->test('subscription-prices', ['household' => $this->household, 'subscription' => $this->spa->id])->assertNotFound();
            Livewire::actingAs($user)->test('subscription-logo-panel', ['household' => $this->household, 'subscription' => $this->spa->id])->assertNotFound();
            Livewire::actingAs($user)->test('payments-list', ['household' => $this->household, 'subscription' => $this->spa->id])->assertNotFound();
            Livewire::actingAs($user)->test('subscription-form', ['household' => $this->household, 'subscription' => $this->spa->id])->assertNotFound();
            Livewire::actingAs($user)->test('pages::subscriptions.show', ['current_household' => $this->household, 'subscription' => $this->spa->id])->assertNotFound();
        }

        // What does not exist answers the same way, so the answer says nothing about which ids are hidden ones.
        $this->actingAs($this->people['viewer'])->get(route('subscriptions.show', [$this->household, 999999]))->assertNotFound();

        foreach ($this->insiders() as $user) {
            $this->actingAs($user)->get(route('subscriptions.show', [$this->household, $this->spa->id]))->assertOk()->assertSee('Secret Spa');
            $this->actingAs($user)->get(route('subscriptions.logo.show', [$this->household, $this->spa->id]))->assertOk();
        }
    }

    public function test_a_hidden_subscription_cannot_be_copied_from_or_reached_through_a_stale_page(): void
    {
        $this->spa->forceFill(['status' => 'ended', 'ends_on' => '2027-03-01'])->save();

        Livewire::actingAs($this->people['contributor'])->test('subscription-form', ['household' => $this->household, 'copy' => $this->spa->id])->assertNotFound();
    }

    public function test_a_page_that_is_open_when_a_subscription_becomes_restricted_stops_showing_it(): void
    {
        $shared = $this->subscription(['name' => 'Soon restricted', 'visibility' => Visibility::Everyone]);
        $page = Livewire::actingAs($this->people['viewer'])->test('pages::subscriptions.show', ['current_household' => $this->household, 'subscription' => $shared->id])->assertSee('Soon restricted');

        $shared->update(['visibility' => Visibility::Restricted]);

        $page->call('$refresh')->assertNotFound();
    }

    public function test_exports_hold_only_what_the_requester_may_see_and_only_the_owner_can_take_everything(): void
    {
        foreach ($this->outsiders() as $who => $user) {
            $json = $this->actingAs($user)->get(route('households.export.download', [$this->household, 'json']))->assertOk()->streamedContent();

            $this->assertStringContainsString('Plain Netflix', $json, $who);

            foreach (['Secret Spa', 'Secret Trial', '123.45', 'USD', 'GBP'] as $secret) {
                $this->assertStringNotContainsString($secret, $json, "{$who} exporting {$secret}");
            }

            // Not even by asking for the whole Household.
            $this->actingAs($user)->get(route('households.export.download', [$this->household, 'json']).'?scope=household')->assertForbidden();
        }

        $whole = $this->actingAs($this->owner)->get(route('households.export.download', [$this->household, 'json']).'?scope=household')->assertOk()->streamedContent();
        $this->assertStringContainsString('Secret Spa', $whole);

        $editor = $this->actingAs($this->people['editor'])->get(route('households.export.download', [$this->household, 'json']))->assertOk()->streamedContent();
        $this->assertStringContainsString('Secret Spa', $editor);
    }

    public function test_a_part_added_to_the_export_starts_from_what_the_requester_may_see(): void
    {
        $part = new class implements ExportPart
        {
            public function name(): string
            {
                return 'names';
            }

            public function columns(): array
            {
                return ['name'];
            }

            public function rows(ExportContext $context): iterable
            {
                foreach ($context->subscriptions()->get() as $subscription) {
                    yield ['name' => $subscription->name];
                }
            }
        };

        app(ExportRegistry::class)->add($part);

        $names = fn (User $user) => collect($part->rows(ExportContext::for($this->household, $user, ExportScope::Visible)))->pluck('name')->all();

        $this->assertNotContains('Secret Spa', $names($this->people['viewer']));
        $this->assertContains('Secret Spa', $names($this->people['editor']));
    }

    public function test_every_way_of_reading_the_household_from_a_subscription_agrees_with_the_scope(): void
    {
        // The Payment scope, the policy and the scope itself are one definition.
        foreach ($this->outsiders() as $user) {
            $this->assertSame([], Payment::query()->readableBy($user, $this->household)->pluck('id')->all());
            $this->assertFalse($user->can('view', $this->spa));
            $this->assertFalse($user->can('update', $this->spa));
            $this->assertFalse($user->can('confirmPayment', $this->spa));
        }

        $this->assertSame([$this->payment->id], Payment::query()->readableBy($this->owner, $this->household)->pluck('id')->all());
    }
}
