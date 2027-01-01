<?php

namespace Tests\Feature\Visibility;

use App\Actions\Reminders\SendReminders;
use App\Data\ReminderRecipient;
use App\Enums\Connection;
use App\Enums\HouseholdRole;
use App\Enums\HouseholdVisibility;
use App\Enums\Visibility;
use App\Models\Category;
use App\Models\Household;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Subscription;
use App\Models\Tag;
use App\Support\Connections;
use App\Support\ReminderAudience;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Symfony\Component\Mime\Email;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\BuildsVisibility;
use Tests\TestCase;

/**
 * Two things that sit beside the views: Reminders, which are a way to read a Subscription, and the lists that stay visible
 * to the whole Household (ADR 0002): Members, Categories, Tags and Payment methods, with nothing in them that counts or names
 * a Subscription a person may not see.
 */
class HiddenSubscriptionsAndPeopleTest extends TestCase
{
    use BuildsSubscriptions, BuildsVisibility, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => ['transport' => 'array', 'host' => 'smtp.home.example'],
        ]);
        Mail::forgetMailers();

        $this->makeHousehold();
        $this->travelTo(CarbonImmutable::parse('2027-03-10 10:00', 'Europe/Amsterdam'));
        $this->householdDefault(HouseholdVisibility::Hidden);
        $this->makeEveryone();

        $connections = app(Connections::class);
        $connections->makeAvailable(Connection::Email);
        $connections->confirm(Connection::Email, $this->household, $this->owner);
    }

    /**
     * @return list<string>
     */
    private function addressesTold(): array
    {
        $to = Mail::mailer()->getSymfonyTransport()->messages()->map(fn ($message) => $message->getOriginalMessage())->map(fn (Email $email) => $email->getTo()[0]->getAddress())->all();
        sort($to);

        return $to;
    }

    private function paidTomorrow(string $name, array $attributes = []): Subscription
    {
        return $this->subscription(['name' => $name, 'next_payment_date' => '2027-03-11', 'cycle_start_date' => '2027-01-11', ...$attributes]);
    }

    public function test_a_reminder_goes_to_an_owner_and_to_the_holder_even_when_it_is_hidden_from_everyone_else(): void
    {
        $this->paidTomorrow('Held and hidden', ['visibility' => Visibility::Restricted, 'holder_id' => $this->memberOf($this->people['holder'])->id]);

        $this->assertSame(2, app(SendReminders::class)->handle());

        $expected = [$this->owner->email, $this->people['holder']->email];
        sort($expected);

        $this->assertSame($expected, $this->addressesTold());
    }

    public function test_a_person_who_may_not_see_a_subscription_is_never_sent_a_reminder_about_it_whoever_asks_for_one(): void
    {
        $hidden = $this->paidTomorrow('Hidden gift', ['visibility' => Visibility::Restricted]);
        $open = $this->paidTomorrow('Open one', ['visibility' => Visibility::Everyone]);

        // An audience that would tell a Viewer about everything, as a future Follow of the whole Household would.
        $this->app->instance(ReminderAudience::class, new class($this->people['viewer'], $this->memberOf($this->people['viewer'])->id) extends ReminderAudience
        {
            public function __construct(private $viewer, private int $memberId) {}

            public function of(Household $household): array
            {
                return [new ReminderRecipient($this->viewer->id, true, $this->memberId)];
            }
        });

        $this->assertSame(1, app(SendReminders::class)->handle());
        $this->assertSame([$this->people['viewer']->email], $this->addressesTold());

        $body = Mail::mailer()->getSymfonyTransport()->messages()->first()->getOriginalMessage()->getBody()->bodyToString().Mail::mailer()->getSymfonyTransport()->messages()->first()->getOriginalMessage()->getSubject();
        $this->assertStringContainsString('Open one', $body);
        $this->assertStringNotContainsString('Hidden gift', $body);
        $this->assertNotNull($hidden);
        $this->assertNotNull($open);
    }

    public function test_a_subscription_shared_with_a_viewer_is_told_to_them_only_when_they_are_a_recipient(): void
    {
        $shared = $this->paidTomorrow('Shared', ['visibility' => Visibility::Restricted]);
        $this->share($shared, user: $this->people['guest']);

        $this->assertSame(1, app(SendReminders::class)->handle());
        $this->assertSame([$this->owner->email], $this->addressesTold(), 'Reminders go to Owners and the Holder; being shared with is not being a recipient.');
    }

    public function test_members_categories_tags_and_payment_methods_stay_visible_to_the_whole_household_without_counts(): void
    {
        $category = Category::factory()->create(['household_id' => $this->household->id, 'name' => 'Spa days']);
        $method = PaymentMethod::factory()->create(['household_id' => $this->household->id, 'name' => 'Secret card']);
        $tag = Tag::factory()->create(['household_id' => $this->household->id, 'name' => 'Hush']);
        $hidden = $this->subscription(['name' => 'Secret Spa', 'category_id' => $category->id, 'payment_method_id' => $method->id, 'visibility' => Visibility::Restricted]);
        $hidden->tags()->attach($tag);
        $this->subscription(['name' => 'Open one', 'visibility' => Visibility::Everyone]);

        foreach (['viewer', 'contributor'] as $who) {
            $user = $this->people[$who];

            foreach ([['category', 'Spa days'], ['payment-method', 'Secret card'], ['tag', 'Hush']] as [$kind, $name]) {
                Livewire::actingAs($user)->test('household-list', ['household' => $this->household, 'kind' => $kind])
                    ->assertSee($name)
                    ->assertDontSee('Secret Spa')
                    ->assertDontSeeHtml('data-test="item-count"');
            }

            // The list filters are the Household's, and the Subscriptions they lead to are not.
            $list = Livewire::actingAs($user)->test('pages::subscriptions.index', ['current_household' => $this->household]);
            $list->assertSee('Spa days')->assertSee('Secret card')->assertSee('Hush');
            $list->set('category', (string) $category->id);
            $this->assertSame([], $list->instance()->rows->all(), "{$who} filtering by a Category that holds only a hidden Subscription");
            $list->set('category', '')->set('paymentMethod', (string) $method->id);
            $this->assertSame([], $list->instance()->rows->all());

            $this->actingAs($user)->get(route('households.members', $this->household))->assertOk()->assertDontSee('Secret Spa');
        }
    }

    public function test_the_menu_does_not_offer_to_confirm_payments_that_are_all_hidden(): void
    {
        $hidden = $this->subscription(['name' => 'Secret Spa', 'visibility' => Visibility::Restricted]);
        Payment::factory()->create(['subscription_id' => $hidden->id, 'due_on' => '2027-03-03']);

        $this->actingAs($this->people['viewer'])->get(route('dashboard', $this->household))->assertDontSee('data-test="payments-link"', false);
        $this->actingAs($this->people['editor'])->get(route('dashboard', $this->household))->assertSee('data-test="payments-link"', false);
    }

    public function test_the_members_page_does_not_tell_a_viewer_what_a_member_holds(): void
    {
        $this->subscription(['name' => 'Secret Spa', 'visibility' => Visibility::Restricted]);

        $this->actingAs($this->people['viewer'])->get(route('households.members', $this->household))->assertOk()->assertDontSee('Holds Subscriptions');
    }

    public function test_the_roles_visibility_narrows_are_the_ones_without_the_permission_to_see_restricted_ones(): void
    {
        $this->assertSame([HouseholdRole::Contributor, HouseholdRole::Viewer], HouseholdRole::narrowedByVisibility());
        $this->assertTrue(HouseholdRole::Owner->seesEveryone());
        $this->assertTrue(HouseholdRole::Editor->seesEveryone());
        $this->assertFalse(HouseholdRole::Contributor->seesEveryone());
        $this->assertFalse(HouseholdRole::Viewer->seesEveryone());
    }
}
