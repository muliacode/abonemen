<?php

namespace Tests\Feature\Instance;

use App\Actions\Households\AddUserToHousehold;
use App\Data\HouseholdFacts;
use App\Data\PlatformTotals;
use App\Enums\HouseholdRole;
use App\Models\Household;
use App\Models\User;
use App\Support\PlatformHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * The Instance Admin never sees how many Subscriptions or Members a Household has (ADR 0003, ADR 0027).
 *
 * These tests fail if anyone adds such a figure: to the data the service hands out, to a method that takes a Household,
 * to the queries it runs, or to the pages. Adding a fact about a Household is a decision, so it starts by changing the
 * lists below on purpose.
 */
class AdminAggregatesBoundaryTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase;

    /** What the Instance Admin may know about one Household, and nothing more. */
    private const HOUSEHOLD_FACTS = ['id', 'name', 'createdAt', 'users', 'storageBytes'];

    /** Every public method of the service. A new one must be looked at, and listed here by someone who did. */
    private const SERVICE_METHODS = ['totals', 'households', 'householdStorage'];

    /** Headings of the Households table. */
    private const HOUSEHOLD_COLUMNS = ['Name', 'Created', 'Users', 'Storage'];

    private Household $busy;

    private Household $quiet;

    protected function setUp(): void
    {
        parent::setUp();

        // A busy Household with many Subscriptions and Members, and a quiet one, and fewer than the floor of them in all.
        $this->makeHousehold();
        $this->busy = $this->household;
        foreach (['Netflix', 'Spotify', 'Gym Fit24', 'Krant De Volkskrant', 'Verzekering Centraal'] as $name) {
            $this->subscription(['name' => $name]);
        }
        foreach (['Oma Greet', 'Kleine Fenna', 'Opa Piet'] as $name) {
            $this->busy->members()->create(['name' => $name]);
        }
        $this->quiet = Household::factory()->withUser(User::factory()->create())->create(['name' => 'Appartement Dekker']);
    }

    private function signInAsAdmin(): User
    {
        $this->actingAs($admin = User::factory()->instanceAdmin()->create());

        return $admin;
    }

    /**
     * @return list<string>
     */
    private function publicProperties(string $class): array
    {
        return collect((new ReflectionClass($class))->getProperties(\ReflectionProperty::IS_PUBLIC))->map->getName()->sort()->values()->all();
    }

    public function test_the_facts_about_a_household_are_exactly_the_allowed_ones(): void
    {
        $expected = self::HOUSEHOLD_FACTS;
        sort($expected);

        $this->assertSame($expected, $this->publicProperties(HouseholdFacts::class));

        foreach ($this->publicProperties(HouseholdFacts::class) as $property) {
            $this->assertDoesNotMatchRegularExpression('/subscription|member|categor|tag|payment/i', $property);
        }

        foreach (app(PlatformHealth::class)->households(25)->items() as $facts) {
            $this->assertInstanceOf(HouseholdFacts::class, $facts, 'The list hands out facts, never a Household model.');
        }
    }

    public function test_the_totals_hold_nothing_per_household(): void
    {
        foreach ($this->publicProperties(PlatformTotals::class) as $property) {
            $this->assertDoesNotMatchRegularExpression('/household.*(subscription|member)|perhousehold/i', $property);
        }

        $this->assertSame(
            ['databaseBytes', 'failedJobs', 'households', 'lastFailedAt', 'logoBytes', 'subscriptions', 'subscriptionsRange', 'users'],
            $this->publicProperties(PlatformTotals::class),
        );
    }

    public function test_the_service_has_only_the_known_public_methods(): void
    {
        $methods = collect((new ReflectionClass(PlatformHealth::class))->getMethods(ReflectionMethod::IS_PUBLIC))
            ->reject(fn (ReflectionMethod $method) => $method->isConstructor())
            ->map->getName()->sort()->values()->all();

        $expected = self::SERVICE_METHODS;
        sort($expected);

        $this->assertSame($expected, $methods, 'A new public method needs a review against ADR 0027, then its name here.');
    }

    public function test_a_method_that_takes_a_household_gives_back_nothing_but_a_coarse_size(): void
    {
        $service = app(PlatformHealth::class);

        foreach ((new ReflectionClass($service))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $takesHousehold = collect($method->getParameters())->contains(function (\ReflectionParameter $parameter) {
                $type = $parameter->getType();

                return str_contains(strtolower($parameter->getName()), 'household')
                    || ($type instanceof ReflectionNamedType && $type->getName() === Household::class);
            });

            if (! $takesHousehold) {
                continue;
            }

            $this->assertSame('householdStorage', $method->getName(), "{$method->getName()} takes a Household and is not the storage size.");

            $result = $service->{$method->getName()}([$this->busy->id, $this->quiet->id]);

            $this->assertSame([$this->busy->id, $this->quiet->id], array_keys($result), 'One figure for each Household.');
            foreach ($result as $size) {
                $this->assertIsInt($size);
                $this->assertTrue($size === 0 || strlen(rtrim((string) $size, '0')) <= 2, "{$size} is not a rounded size.");
            }
        }
    }

    public function test_two_households_of_different_content_look_the_same_to_the_admin_while_they_are_small(): void
    {
        $storage = app(PlatformHealth::class)->householdStorage([$this->busy->id, $this->quiet->id]);

        $this->assertSame([0, 0], array_values($storage), 'Five Subscriptions and three Members against none: indistinguishable.');
    }

    public function test_the_queries_count_no_subscriptions_or_members_per_household(): void
    {
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        app(PlatformHealth::class)->households(25);
        app(PlatformHealth::class)->totals();

        foreach ($queries as $sql) {
            if (! preg_match('/count\(/i', $sql)) {
                continue;
            }

            // Subscriptions are counted only for the whole platform, on their own: never with a Household beside them.
            if (str_contains($sql, 'subscriptions')) {
                $this->assertSame('select count(*) as "aggregate" from "subscriptions"', $sql, "A count of Subscriptions per Household: {$sql}");
            }

            // The only thing counted from Members is the Users of a Household.
            if (str_contains($sql, '"members"')) {
                $this->assertStringContainsString('"user_id" is not null', $sql, "A count of Members per Household: {$sql}");
            }
            $this->assertStringNotContainsStringIgnoringCase('group by', $sql, "A count per group: {$sql}");

            // The only counted column a query may hand out is the number of Users: a second counted alias is a new figure.
            preg_match_all('/as "(\w+_count)"/', $sql, $aliases);
            $this->assertSame([], array_values(array_diff($aliases[1], ['users_count'])), "A new counted figure: {$sql}");
            $this->assertLessThanOrEqual(1, preg_match_all('/count\(/i', $sql), "More than one count in a query: {$sql}");
        }

        $this->assertNotEmpty($queries);
    }

    public function test_the_pages_themselves_run_no_query_on_subscriptions_or_members_beyond_the_known_ones(): void
    {
        $this->signInAsAdmin();

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        Livewire::test('pages::admin.households');
        Livewire::test('pages::admin.health');

        foreach ($queries as $sql) {
            // A page (and not only the service) that counted a Household's Subscriptions or Members would show here.
            if (str_contains($sql, 'subscriptions') && str_contains($sql, 'count(')) {
                $this->assertSame('select count(*) as "aggregate" from "subscriptions"', $sql);
            }
            if (str_contains($sql, '"members"') && str_contains($sql, 'count(')) {
                $this->assertStringContainsString('"user_id" is not null', $sql);
            }
            $this->assertDoesNotMatchRegularExpression('/as "(?!users_count)\w+_count"/', $sql);
        }

        $this->assertNotEmpty($queries);
    }

    public function test_the_households_page_has_only_the_allowed_columns_and_no_content(): void
    {
        $admin = $this->signInAsAdmin();

        $page = Livewire::test('pages::admin.households');

        $page->assertSeeInOrder(self::HOUSEHOLD_COLUMNS);
        $html = $page->html();

        preg_match_all('/<th scope="col"[^>]*>(.*?)<\/th>/s', $html, $headers);
        $this->assertSame(self::HOUSEHOLD_COLUMNS, array_map('trim', $headers[1]));

        foreach (['Netflix', 'Spotify', 'Gym Fit24', 'Volkskrant', 'Centraal', 'Oma Greet', 'Kleine Fenna', 'Opa Piet', 'Uncategorised', 'Subscriptions', 'Members'] as $content) {
            $page->assertDontSee($content);
        }

        // The Users of the busy Household are its Owner; its Subscriptions and Members are nowhere, in any number.
        $row = $this->rowOf($html, $this->busy->name);
        $this->assertSame(['1', 'Under 100 KB'], $row, 'Only its User count and a coarse size.');
        $this->assertNotNull($admin);
    }

    /**
     * @return list<string>
     */
    private function rowOf(string $html, string $name): array
    {
        preg_match_all('/<tr[^>]*data-test="household-row".*?<\/tr>/s', $html, $rows);

        foreach ($rows[0] as $row) {
            if (str_contains($row, e($name))) {
                preg_match_all('/<td[^>]*>(.*?)<\/td>/s', $row, $cells);

                // The first cell is the date.
                return array_map(fn (string $cell) => trim(strip_tags($cell)), array_slice($cells[1], 1));
            }
        }

        $this->fail("No row for {$name}.");
    }

    public function test_the_health_page_shows_platform_figures_and_no_household(): void
    {
        $this->signInAsAdmin();

        $page = Livewire::test('pages::admin.health');

        foreach (['Villa', 'Appartement Dekker', $this->busy->name, 'Netflix', 'Spotify', 'Oma Greet', 'Kleine Fenna'] as $content) {
            $page->assertDontSee($content);
        }

        // Five Subscriptions on fewer than the floor of Households: a range, not the number.
        $page->assertSee('1 to 9');
    }

    public function test_an_instance_admin_who_is_also_a_member_sees_only_platform_figures_here(): void
    {
        $admin = User::factory()->instanceAdmin()->create();
        app(AddUserToHousehold::class)->handle($this->busy, $admin, HouseholdRole::Owner);
        $this->actingAs($admin);

        $page = Livewire::test('pages::admin.health');
        foreach (['Netflix', 'Spotify', 'Oma Greet', $this->busy->name] as $content) {
            $page->assertDontSee($content);
        }

        // Through the real section, with all its doors, they see the same platform figures and no Household's contents.
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('instance.health'))
            ->assertOk()
            ->assertSee('1 to 9')
            ->assertDontSee('Netflix')
            ->assertDontSee('Oma Greet');

        // Their Household's contents are theirs through the ordinary Household pages, as for any Member.
        $this->get(route('subscriptions.index', $this->busy))
            ->assertOk()
            ->assertSee('Netflix');
    }

    public function test_the_health_page_is_a_404_to_a_user_who_is_not_an_admin(): void
    {
        $this->actingAs(User::factory()->withHousehold()->create())
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('instance.health'))
            ->assertNotFound();
    }

    public function test_an_admin_without_a_second_factor_is_sent_to_set_one_up(): void
    {
        $admin = User::factory()->create();
        $admin->is_instance_admin = true;
        $admin->save();

        $this->actingAs($admin)->get(route('instance.health'))->assertRedirect(route('security.edit'));
    }
}
