<?php

namespace Tests\Feature\Visibility;

use App\Actions\Households\ChangeMemberRole;
use App\Actions\Reminders\SendReminders;
use App\Data\ReminderRecipient;
use App\Enums\Connection;
use App\Enums\HouseholdRole;
use App\Enums\HouseholdVisibility;
use App\Enums\Visibility;
use App\Export\ExportContext;
use App\Export\ExportRegistry;
use App\Export\ExportScope;
use App\Models\Household;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\Tag;
use App\Models\User;
use App\Models\VisibilityGrant;
use App\Support\Connections;
use App\Support\ReminderAudience;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\BuildsVisibility;
use Tests\Concerns\MakesPictures;
use Tests\TestCase;

/**
 * Where the boundary could leak without anyone noticing: every part of an export, what is sent to the browser along with a
 * page, what a change of role does to what a person sees, who a Contributor can share with, what the Household settings
 * count, and what it costs in queries.
 *
 * The Household hides its default and records its payments, on 10 March 2027 in Amsterdam. "Secret Spa" is Restricted and has
 * everything a Subscription can have hanging off it: a second price, a minimum term, a Tag, a logo and an overdue Payment.
 */
class VisibilityBoundaryTest extends TestCase
{
    use BuildsSubscriptions, BuildsVisibility, MakesPictures, RefreshDatabase;

    private Subscription $open;

    private Subscription $spa;

    private Payment $payment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->travelTo(CarbonImmutable::parse('2027-03-10 10:00', 'Europe/Amsterdam'));
        $this->household->update(['tracking_mode' => 'recorded', 'recorded_since' => '2027-01-01', 'default_visibility' => HouseholdVisibility::Hidden]);
        $this->makeEveryone();

        $this->open = $this->subscription(['name' => 'Plain Netflix', 'currency' => 'EUR', 'price_minor' => 1299, 'visibility' => Visibility::Everyone, 'next_payment_date' => '2027-03-20', 'cycle_start_date' => '2027-01-20']);
        $this->spa = $this->subscription([
            'name' => 'Secret Spa', 'currency' => 'USD', 'price_minor' => 12345, 'visibility' => Visibility::Restricted,
            'next_payment_date' => '2027-03-15', 'cycle_start_date' => '2027-01-15',
            'commitment_ends_on' => '2027-09-20', 'commitment_renewal_months' => 12, 'commitment_fee' => ['type' => 'fixed', 'minor' => 4550, 'currency' => 'USD'],
        ]);
        $this->spa->prices()->create(['household_id' => $this->household->id, 'effective_from' => '2027-02-01', 'price_minor' => 13579, 'currency' => 'USD']);
        $this->spa->tags()->attach(Tag::factory()->create(['household_id' => $this->household->id, 'name' => 'Hush']));
        $this->spa->logo()->create(['household_id' => $this->household->id, 'image' => base64_encode($this->png()), 'source' => 'upload']);
        $this->payment = Payment::factory()->create(['subscription_id' => $this->spa->id, 'due_on' => '2027-03-03']);
    }

    /**
     * @return array<string, User>
     */
    private function outsiders(): array
    {
        return ['viewer' => $this->people['viewer'], 'contributor' => $this->people['contributor']];
    }

    // ---- every part of an export

    public function test_every_part_of_an_export_leaves_out_what_hangs_off_a_hidden_subscription(): void
    {
        $secrets = ['Secret Spa', '123.45', '135.79', '45.50', '12345', '13579', '4550', 'USD'];
        $parts = app(ExportRegistry::class)->parts();

        $this->assertGreaterThanOrEqual(10, count($parts));

        $rowsOf = fn (User $user) => collect($parts)->mapWithKeys(fn ($part) => [$part->name() => collect($part->rows(ExportContext::for($this->household, $user, ExportScope::Visible)))->all()]);

        foreach ($this->outsiders() as $who => $user) {
            foreach ($rowsOf($user) as $name => $rows) {
                $json = json_encode($rows);

                foreach ($secrets as $secret) {
                    $this->assertStringNotContainsString($secret, $json, "{$who}: {$secret} in the {$name} part");
                }

                foreach ($rows as $row) {
                    $this->assertNotSame($this->spa->id, $row['subscription_id'] ?? null, "{$who}: a row of the {$name} part names it");
                }
            }

            $this->assertNotContains($this->spa->id, collect($rowsOf($user)['subscriptions'])->pluck('id')->all(), $who);
        }

        // The contrast: whoever sees everything gets every part of it, so the check above is not an empty one.
        foreach ([$this->people['editor'], $this->owner] as $user) {
            foreach (['subscriptions' => 'id', 'price_history' => 'subscription_id', 'commitments' => 'subscription_id', 'payments' => 'subscription_id', 'subscription_tags' => 'subscription_id'] as $name => $column) {
                $this->assertContains($this->spa->id, collect($rowsOf($user)[$name] ?? $this->fail("There is no {$name} part."))->pluck($column)->all(), "{$name} for someone who sees everything");
            }
        }
    }

    // ---- what goes to the browser with a page

    public function test_nothing_sent_with_a_page_names_a_hidden_subscription(): void
    {
        $household = ['household' => $this->household];
        $pages = [
            'pages::dashboard' => ['current_household' => $this->household],
            'pages::subscriptions.index' => ['current_household' => $this->household],
            'pages::payments.index' => ['current_household' => $this->household],
            'payments-list' => $household,
            'needs-action' => $household,
            'pages::households.budgets' => ['household' => $this->household],
        ];

        foreach ($this->outsiders() as $who => $user) {
            foreach ($pages as $page => $parameters) {
                // html() holds the component's serialised state as well as what is drawn.
                $html = Livewire::actingAs($user)->test($page, $parameters)->html();

                foreach (['Secret Spa', '123.45', '12345', '13579'] as $secret) {
                    $this->assertStringNotContainsString($secret, $html, "{$who} on {$page}: {$secret}");
                }
            }
        }
    }

    public function test_the_logo_of_something_shared_is_private_and_stops_the_moment_the_share_ends(): void
    {
        $guest = $this->people['guest'];
        $this->share($this->spa, user: $guest);

        $this->actingAs($guest)->get(route('subscriptions.logo.show', [$this->household, $this->spa->id]))
            ->assertOk()->assertHeader('Cache-Control', 'max-age=300, private');

        VisibilityGrant::query()->delete();

        $this->actingAs($guest)->get(route('subscriptions.logo.show', [$this->household, $this->spa->id]))->assertNotFound();
    }

    // ---- what a change of role does

    public function test_demoting_an_editor_restricts_them_again_and_promoting_a_viewer_keeps_what_was_shared_with_them(): void
    {
        $change = fn (User $user, HouseholdRole $role) => app(ChangeMemberRole::class)->handle($this->memberOf($user), $role);
        $names = fn (User $user) => $this->readableNames($user->fresh());

        $editor = $this->people['editor'];
        $this->assertContains('Secret Spa', $names($editor));

        $change($editor, HouseholdRole::Viewer);
        $this->assertSame(['Plain Netflix'], $names($editor));
        $this->actingAs($editor->fresh())->get(route('subscriptions.show', [$this->household, $this->spa->id]))->assertNotFound();
        $this->assertSame(0, Payment::query()->readableBy($editor->fresh(), $this->household)->count());

        $change($editor, HouseholdRole::Editor);
        $this->assertContains('Secret Spa', $names($editor));

        // Someone shared with as a person sees everything as an Editor, and only what was shared again once a Viewer.
        $guest = $this->people['guest'];
        $this->share($this->spa, user: $guest);
        $this->assertSame(['Plain Netflix', 'Secret Spa'], $names($guest));

        $change($guest, HouseholdRole::Editor);
        $this->assertContains('Secret Spa', $names($guest));

        $change($guest, HouseholdRole::Viewer);
        $this->assertSame(['Plain Netflix', 'Secret Spa'], $names($guest));

        VisibilityGrant::query()->delete();
        $this->assertSame(['Plain Netflix'], $names($guest));
    }

    public function test_deleting_the_household_takes_who_a_subscription_was_shared_with_along(): void
    {
        $this->share($this->spa, user: $this->people['guest']);
        $this->share($this->spa, role: HouseholdRole::Viewer);

        $other = Household::factory()->create();
        $this->assertSame(2, VisibilityGrant::query()->count());

        $this->household->delete();

        $this->assertSame(0, VisibilityGrant::query()->count());
        $this->assertNotNull($other->fresh());
    }

    // ---- who a Contributor can share with

    public function test_a_contributor_shares_only_what_they_hold_and_only_with_people_of_the_household(): void
    {
        $contributor = $this->people['contributor'];
        $mine = $this->subscription(['name' => 'Mine', 'holder_id' => $this->memberOf($contributor)->id]);
        $stranger = User::factory()->create();
        $elsewhere = Household::factory()->create();
        $this->userWith(HouseholdRole::Viewer, $elsewhere);

        Livewire::actingAs($contributor)->test('subscription-form', ['household' => $this->household, 'subscription' => $mine->id])
            ->set('visibility', 'restricted')
            ->set('visibilityUsers', [(string) $stranger->id, (string) $this->people['guest']->id, (string) $this->people['owner']->id])
            ->set('visibilityRoles', ['viewer', 'editor', 'owner', 'nonsense'])
            ->call('save')
            ->assertHasNoErrors();

        // The person of the Household, and the roles that can be narrowed; an Owner, an Editor, a stranger and nonsense are left out.
        $this->assertEqualsCanonicalizing(
            [$this->people['guest']->id, 'viewer'],
            VisibilityGrant::query()->where('subscription_id', $mine->id)->get()->map(fn (VisibilityGrant $grant) => $grant->user_id ?? $grant->role)->all(),
        );
        $this->assertSame(0, VisibilityGrant::query()->where('household_id', '!=', $this->household->id)->count());

        // A Contributor who is only shown a Subscription is not told who else it is shared with, and cannot change it.
        $this->share($this->spa, user: $contributor);

        $page = Livewire::actingAs($contributor)->test('pages::subscriptions.show', ['current_household' => $this->household, 'subscription' => $this->spa->id]);
        $page->assertSee('Secret Spa')->assertDontSee('Who can see this');
        Livewire::actingAs($contributor)->test('subscription-form', ['household' => $this->household, 'subscription' => $this->spa->id])->assertForbidden();
        $this->assertSame(Visibility::Restricted, $this->spa->fresh()->visibility);
    }

    public function test_a_page_for_someone_who_cannot_change_the_default_says_nothing_about_how_many_follow_it(): void
    {
        foreach (['editor', 'contributor', 'viewer'] as $who) {
            $page = Livewire::actingAs($this->people[$who])->test('pages::households.edit', ['household' => $this->household]);

            $page->assertDontSeeHtml('household-default-visibility-note')->assertDontSee('Household default"');
            $this->assertStringNotContainsString('followingTheDefault', $page->html());
        }

        Livewire::actingAs($this->people['viewer'])->test('pages::households.edit', ['household' => $this->household])
            ->set('defaultVisibility', 'everyone')->call('updateHousehold')->assertForbidden();
        $this->assertSame(HouseholdVisibility::Hidden, $this->household->fresh()->default_visibility);
    }

    // ---- an overdue Payment's Reminder

    public function test_an_overdue_payment_is_never_told_to_someone_who_cannot_see_its_subscription(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'array', 'host' => 'smtp.home.example']]);
        Mail::forgetMailers();

        $connections = app(Connections::class);
        $connections->makeAvailable(Connection::Email);
        $connections->confirm(Connection::Email, $this->household, $this->owner);

        $viewer = $this->people['viewer'];
        $this->app->instance(ReminderAudience::class, new class($viewer->id, $this->memberOf($viewer)->id) extends ReminderAudience
        {
            public function __construct(private int $userId, private int $memberId) {}

            public function of(Household $household): array
            {
                return [new ReminderRecipient($this->userId, true, $this->memberId)];
            }
        });

        Payment::factory()->create(['subscription_id' => $this->open->id, 'due_on' => '2027-03-05']);

        $this->assertSame(1, app(SendReminders::class)->handle());

        $text = Mail::mailer()->getSymfonyTransport()->messages()->map(fn ($message) => $message->getOriginalMessage()->getSubject().$message->getOriginalMessage()->getBody()->bodyToString())->implode("\n");

        $this->assertStringContainsString('Plain Netflix', $text);
        $this->assertStringNotContainsString('Secret Spa', $text);
    }

    public function test_the_household_only_asks_for_overdue_payments_a_person_may_see(): void
    {
        $ids = fn (User $user) => $this->household->overduePayments($user)->pluck('subscription_id')->all();

        $this->assertSame([], $ids($this->people['viewer']));
        $this->assertSame([], $ids($this->people['contributor']));
        $this->assertSame([$this->spa->id], $ids($this->people['editor']));
        $this->assertSame([$this->spa->id], $ids($this->owner));
    }

    // ---- what it costs

    public function test_asking_the_scope_costs_the_same_number_of_queries_however_many_subscriptions_there_are(): void
    {
        $viewer = $this->people['viewer'];
        $this->share($this->spa, user: $viewer);

        $count = function () use ($viewer) {
            DB::flushQueryLog();
            DB::enableQueryLog();

            foreach (['pages::subscriptions.index', 'pages::dashboard'] as $page) {
                Livewire::actingAs($viewer)->test($page, ['current_household' => $this->household]);
            }

            Livewire::actingAs($viewer)->test('payments-list', ['household' => $this->household]);
            Livewire::actingAs($viewer)->test('needs-action', ['household' => $this->household]);

            $queries = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], '"visibility"'))->count();
            DB::disableQueryLog();

            return $queries;
        };

        $few = $count();

        foreach (range(1, 12) as $n) {
            $subscription = $this->subscription(['name' => "Extra {$n}", 'visibility' => $n % 3 === 0 ? Visibility::Restricted : Visibility::Everyone]);

            if ($n % 2 === 0) {
                $this->share($subscription, user: $viewer);
            }

            Payment::factory()->create(['subscription_id' => $subscription->id, 'due_on' => '2027-03-02']);
        }

        $this->assertGreaterThan(0, $few);
        $this->assertSame($few, $count(), 'More Subscriptions cost no more queries through the scope.');
    }
}
