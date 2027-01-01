<?php

namespace Tests\Feature\Logos;

use App\Enums\Connection;
use App\Enums\HouseholdRole;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Connections;
use App\Support\Logos\ResolvesHosts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\MakesPictures;
use Tests\Concerns\RendersPages;
use Tests\Fixtures\Logos\FakeHostResolver;
use Tests\TestCase;

/**
 * Logos on the list and on the page of a Subscription: quiet, decorative, never shifting the layout, and a tile with the
 * initial when there is none. And the panel where someone who may edit sets, fetches or removes one.
 */
class LogosOnThePagesTest extends TestCase
{
    use BuildsSubscriptions, MakesPictures, RefreshDatabase, RendersPages;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->app->instance(ResolvesHosts::class, new FakeHostResolver(['example.com' => ['93.184.216.34']]));
    }

    private function withLogo(array $attributes = []): Subscription
    {
        $subscription = $this->subscription($attributes);
        $subscription->logo()->create(['household_id' => $this->household->id, 'image' => base64_encode($this->png()), 'source' => 'upload']);

        return $subscription;
    }

    private function panel(Subscription $subscription, ?User $as = null): Testable
    {
        return Livewire::actingAs($as ?? $this->owner)->test('subscription-logo-panel', ['household' => $this->household, 'subscription' => $subscription->id]);
    }

    private function switchOnWebsiteIcons(): void
    {
        app(Connections::class)->makeAvailable(Connection::WebsiteIcon);
        app(Connections::class)->confirm(Connection::WebsiteIcon, $this->household, $this->owner);
    }

    // --- Showing it ---

    public function test_the_list_shows_a_logo_as_a_decorative_picture_of_fixed_size(): void
    {
        $subscription = $this->withLogo(['name' => 'Netflix']);

        $page = $this->parse($this->actingAs($this->owner)->get(route('subscriptions.index', $this->household))->assertOk()->getContent());
        $image = $page->query('//img[@data-test="subscription-logo"]');

        $this->assertCount(1, $image);
        $picture = $image->item(0);
        // Empty alt text: the name is right next to it, so a screen reader hears it once.
        $this->assertTrue($picture->hasAttribute('alt'));
        $this->assertSame('', $picture->getAttribute('alt'));
        // Its size is in the markup, so the page does not move when it arrives.
        $this->assertSame('40', $picture->getAttribute('width'));
        $this->assertSame('40', $picture->getAttribute('height'));
        $this->assertSame('lazy', $picture->getAttribute('loading'));
        $this->assertStringStartsWith("/{$this->household->ulid}/subscriptions/{$subscription->id}/logo?v=", $picture->getAttribute('src'));
    }

    public function test_the_list_shows_a_tile_with_the_initial_when_there_is_no_logo_and_it_is_the_same_size(): void
    {
        $this->subscription(['name' => 'spotify']);

        $page = $this->parse($this->actingAs($this->owner)->get(route('subscriptions.index', $this->household))->getContent());
        $tile = $page->query('//*[@data-test="subscription-logo-initial"]');

        $this->assertCount(1, $tile);
        $this->assertSame('S', trim($tile->item(0)->textContent));
        $this->assertSame('true', $tile->item(0)->getAttribute('aria-hidden'));
        $this->assertStringContainsString('size-10', $tile->item(0)->getAttribute('class'));
        $this->assertCount(0, $page->query('//img[@data-test="subscription-logo"]'));
    }

    public function test_the_list_never_decrypts_a_logo_to_know_that_there_is_one(): void
    {
        $this->withLogo();
        $this->withLogo();

        DB::enableQueryLog();
        $this->actingAs($this->owner)->get(route('subscriptions.index', $this->household))->assertOk();

        $reads = array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'subscription_logos') && str_contains($query['query'], '"image"'));

        $this->assertSame([], $reads);
    }

    public function test_the_page_of_a_subscription_shows_its_logo_beside_the_heading_for_everyone_who_reads_it(): void
    {
        $subscription = $this->withLogo();

        foreach ([HouseholdRole::Owner, HouseholdRole::Viewer] as $role) {
            $page = $this->parse($this->actingAs($this->userWith($role))->get(route('subscriptions.show', [$this->household, $subscription->id]))->assertOk()->getContent());
            $image = $page->query('//header//img[@data-test="subscription-logo"]');

            $this->assertCount(1, $image);
            $this->assertSame('', $image->item(0)->getAttribute('alt'));
            $this->assertSame('64', $image->item(0)->getAttribute('width'));
        }
    }

    public function test_the_page_of_a_subscription_without_a_logo_shows_the_tile(): void
    {
        $subscription = $this->subscription(['name' => 'Gym']);

        $page = $this->parse($this->actingAs($this->owner)->get(route('subscriptions.show', [$this->household, $subscription->id]))->getContent());

        $this->assertCount(1, $page->query('//header//*[@data-test="subscription-logo-initial"]'));
    }

    // --- The panel ---

    public function test_the_panel_is_for_whoever_may_change_the_subscription(): void
    {
        $subscription = $this->subscription();

        $this->panel($subscription)->assertSee(__('Upload logo'))->assertSeeHtml('data-test="logo-upload-form"');
        $this->panel($subscription, $this->userWith(HouseholdRole::Editor))->assertSeeHtml('data-test="logo-upload-form"');
        $this->panel($subscription, $this->userWith(HouseholdRole::Viewer))->assertDontSeeHtml('data-test="logo-upload-form"')->assertDontSee(__('Remove logo'));
    }

    public function test_the_upload_form_is_a_plain_post_with_a_labelled_file_field(): void
    {
        $subscription = $this->subscription();

        $page = $this->parse($this->actingAs($this->owner)->get(route('subscriptions.show', [$this->household, $subscription->id]))->getContent());
        $form = $page->query('//form[@data-test="logo-upload-form"]')->item(0);

        $this->assertSame('post', strtolower($form->getAttribute('method')));
        $this->assertSame('multipart/form-data', $form->getAttribute('enctype'));
        $this->assertSame(route('subscriptions.logo.store', [$this->household, $subscription->id]), $form->getAttribute('action'));
        $this->assertCount(1, $page->query('.//input[@type="file"][@name="logo"][@id="logo"]', $form));
        $this->assertCount(0, $page->query('.//*[@*[starts-with(name(), "wire:")]]', $form), 'A Livewire upload would keep the picture as a file in a temporary folder.');
    }

    public function test_the_panel_offers_replace_and_remove_once_there_is_a_logo(): void
    {
        $this->panel($this->subscription())->assertDontSee(__('Remove logo'));

        $this->panel($this->withLogo())->assertSee(__('Replace logo'))->assertSee(__('Remove logo'));
    }

    public function test_an_editor_removes_the_logo(): void
    {
        $subscription = $this->withLogo();

        $this->panel($subscription, $this->userWith(HouseholdRole::Editor))
            ->call('remove')
            ->assertRedirect(route('subscriptions.show', [$this->household, $subscription->id]));

        $this->assertNull($subscription->logo()->first());
    }

    public function test_a_viewer_cannot_remove_a_logo(): void
    {
        $subscription = $this->withLogo();

        $this->panel($subscription, $this->userWith(HouseholdRole::Viewer))->call('remove')->assertForbidden();

        $this->assertNotNull($subscription->logo()->first());
    }

    public function test_a_viewer_cannot_fetch_an_icon_either(): void
    {
        $this->switchOnWebsiteIcons();
        Http::fake();

        $this->panel($this->subscription(['url' => 'https://example.com']), $this->userWith(HouseholdRole::Viewer))->call('fetchIcon')->assertForbidden();

        Http::assertNothingSent();
    }

    // --- The website icon in the panel ---

    public function test_there_is_no_fetch_button_and_no_request_until_the_household_has_switched_it_on(): void
    {
        $subscription = $this->subscription(['url' => 'https://example.com']);
        Http::fake();

        $this->panel($subscription)->assertDontSeeHtml('data-test="logo-fetch-button"')->assertDontSeeHtml('data-test="logo-fetch-off"');

        // The Instance Admin has made it available, the Owner has not switched it on: the person is told why it is missing.
        app(Connections::class)->makeAvailable(Connection::WebsiteIcon);

        $this->panel($subscription)
            ->assertDontSeeHtml('data-test="logo-fetch-button"')
            ->assertSeeHtml('data-test="logo-fetch-off"')
            ->assertSee(__('Switch it on under Connections'))
            ->call('fetchIcon')
            ->assertHasErrors('icon');

        $this->panel($subscription, $this->userWith(HouseholdRole::Editor))->assertSee(__('An Owner can switch it on.'));

        Http::assertNothingSent();
    }

    public function test_the_fetch_button_needs_a_web_address(): void
    {
        $this->switchOnWebsiteIcons();

        $this->panel($this->subscription(['url' => null]))->assertDontSeeHtml('data-test="logo-fetch-button"');
        $this->panel($this->subscription(['url' => 'https://example.com']))->assertSeeHtml('data-test="logo-fetch-button"')->assertSeeHtml('data-test="logo-fetch-note"');
    }

    public function test_fetching_the_icon_sets_the_logo(): void
    {
        $this->switchOnWebsiteIcons();
        $subscription = $this->subscription(['url' => 'https://example.com']);

        Http::fake([
            'https://example.com/' => Http::response('<link rel="icon" href="/i.png">', 200, ['Content-Type' => 'text/html']),
            'https://example.com/i.png' => Http::response($this->png(), 200, ['Content-Type' => 'image/png']),
        ]);

        $this->panel($subscription)
            ->call('fetchIcon')
            ->assertHasNoErrors()
            ->assertRedirect(route('subscriptions.show', [$this->household, $subscription->id]));

        $this->assertSame('website', $subscription->logo()->first()->source);
    }

    public function test_a_site_without_an_icon_is_a_message_and_not_an_error_page(): void
    {
        $this->switchOnWebsiteIcons();
        Http::fake(['*' => Http::response('nope', 404)]);

        $this->panel($this->subscription(['url' => 'https://example.com']))
            ->call('fetchIcon')
            ->assertHasErrors('icon')
            ->assertSee(__('No icon could be fetched from that website. You can upload a picture instead.'));
    }

    public function test_a_switch_turned_off_a_moment_ago_is_respected_even_by_a_page_that_still_shows_the_button(): void
    {
        $this->switchOnWebsiteIcons();
        Http::fake();

        $panel = $this->panel($this->subscription(['url' => 'https://example.com']));
        $panel->assertSeeHtml('data-test="logo-fetch-button"');

        app(Connections::class)->disable(Connection::WebsiteIcon, $this->household);

        $panel->call('fetchIcon')->assertHasErrors('icon')->assertSee(__('Fetching the website icon is not switched on for this Household.'));

        Http::assertNothingSent();
    }

    public function test_fetching_is_limited_to_a_few_tries_a_minute(): void
    {
        $this->switchOnWebsiteIcons();
        Http::fake(['*' => Http::response('nope', 404)]);
        RateLimiter::clear('logo-fetch:'.$this->owner->id);

        $panel = $this->panel($this->subscription(['url' => 'https://example.com']));

        foreach (range(1, 6) as $try) {
            $panel->call('fetchIcon');
        }

        $sent = count(Http::recorded());

        $panel->call('fetchIcon')->assertHasErrors('icon')->assertSee(__('That is a lot of tries in a short time. Wait a minute and try again.'));

        $this->assertSame($sent, count(Http::recorded()));
    }

    public function test_the_subscription_page_and_its_panel_pass_the_structure_checks_with_a_logo(): void
    {
        $subscription = $this->withLogo();
        $html = $this->actingAs($this->owner)->get(route('subscriptions.show', [$this->household, $subscription->id]))->getContent();
        $page = $this->parse($html);

        $this->assertCount(1, $page->query('//h1'));
        $this->assertCount(1, $page->query('//h2[@id="logo-heading"]'));
        $this->assertCount(1, $page->query('//section[@aria-labelledby="logo-heading"]'));
        $this->assertCount(1, $page->query('//ui-field[.//input[@id="logo"]]/ui-label'));
    }
}
