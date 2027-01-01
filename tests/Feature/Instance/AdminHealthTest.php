<?php

namespace Tests\Feature\Instance;

use App\Actions\Households\SeedCategories;
use App\Enums\HouseholdRole;
use App\Models\Household;
use App\Models\User;
use App\Support\ByteSize;
use App\Support\PlatformHealth;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * The Platform health page gives an Instance Admin totals for the whole platform and a coarse storage figure per
 * Household, and reads them without opening any Household (ADR 0003, ADR 0027).
 */
class AdminHealthTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase;

    private function health(): PlatformHealth
    {
        return app(PlatformHealth::class);
    }

    /**
     * Make Households, each with one User, so that the platform has at least the floor of them.
     */
    private function households(int $count): void
    {
        Household::factory()->count($count)->create();
    }

    private function signInAsAdmin(): void
    {
        $this->actingAs(User::factory()->instanceAdmin()->create());
    }

    private function logo(Household $household, int $bytes): void
    {
        $subscription = $this->subscription(household: $household);

        DB::table('subscription_logos')->insert([
            'household_id' => $household->id,
            'subscription_id' => $subscription->id,
            'image' => str_repeat('A', $bytes),
            'source' => 'upload',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_the_totals_count_households_users_and_subscriptions(): void
    {
        $this->makeHousehold();
        $this->households(5);
        $this->subscription();
        $this->subscription();

        $totals = $this->health()->totals();

        $this->assertSame(6, $totals->households);
        $this->assertSame(DB::table('users')->count(), $totals->users);
        $this->assertSame(2, $totals->subscriptions);
        $this->assertNull($totals->subscriptionsRange);
    }

    public function test_with_fewer_households_than_the_floor_the_subscription_total_is_a_range(): void
    {
        $this->makeHousehold();
        $this->subscription();
        $this->subscription();
        $this->subscription();

        $totals = $this->health()->totals();

        $this->assertLessThan(config('abonemen.health_floor'), $totals->households);
        $this->assertNull($totals->subscriptions, 'The exact number must not even be in the data.');
        $this->assertSame([1, 9], $totals->subscriptionsRange);
    }

    public function test_the_range_follows_the_size_of_the_total(): void
    {
        $this->makeHousehold();
        foreach (range(1, 12) as $ignored) {
            $this->subscription();
        }

        $this->assertSame([10, 99], $this->health()->totals()->subscriptionsRange);
    }

    public function test_a_platform_without_subscriptions_says_so_exactly(): void
    {
        $totals = $this->health()->totals();

        $this->assertSame(0, $totals->subscriptions);
        $this->assertNull($totals->subscriptionsRange);
        $this->assertSame(0, $totals->households);
    }

    public function test_the_page_shows_the_totals_in_plain_words(): void
    {
        $this->makeHousehold();
        $this->households(5);
        $this->subscription();
        $this->signInAsAdmin();

        Livewire::test('pages::admin.health')
            ->assertSee('Platform health')
            ->assertSeeInOrder(['Households', '6', 'Users', 'Subscriptions', '1', 'Database size', 'Of which logos', 'Failed jobs', 'None']);
    }

    public function test_the_page_shows_a_range_instead_of_a_total_that_is_one_households(): void
    {
        $this->makeHousehold();
        $this->subscription();
        $this->signInAsAdmin();

        Livewire::test('pages::admin.health')
            ->assertSeeInOrder(['Subscriptions', '1 to 9'])
            ->assertSee("one Household's own number");
    }

    public function test_failed_jobs_are_a_count_and_the_latest_time_and_never_what_they_held(): void
    {
        foreach (['2027-01-01 10:00:00', '2027-01-03 08:30:00'] as $failedAt) {
            DB::table('failed_jobs')->insert([
                'uuid' => fake()->uuid(),
                'connection' => 'database',
                'queue' => 'default',
                'payload' => '{"data":"SECRET-PAYLOAD Villa Zonnebloem Netflix"}',
                'exception' => 'SECRET-EXCEPTION at Villa Zonnebloem',
                'failed_at' => $failedAt,
            ]);
        }
        $this->signInAsAdmin();

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $totals = $this->health()->totals();

        $this->assertSame(2, $totals->failedJobs);
        $this->assertTrue(CarbonImmutable::parse('2027-01-03 08:30:00')->equalTo($totals->lastFailedAt));

        $failedQueries = array_filter($queries, fn (string $sql) => str_contains($sql, 'failed_jobs'));
        $this->assertCount(1, $failedQueries, 'Failed jobs are one query.');
        foreach ($failedQueries as $sql) {
            $this->assertSame('select COUNT(*) as total, MAX(failed_at) as latest from "failed_jobs" limit 1', $sql, 'Only a count and a time, never the payload or the error.');
        }

        Livewire::test('pages::admin.health')
            ->assertSeeInOrder(['Failed jobs', '2', 'The latest failed on', '3 January 2027'])
            ->assertDontSee('SECRET')
            ->assertDontSee('Zonnebloem');
    }

    public function test_failed_jobs_that_are_not_kept_in_the_database_are_said_so(): void
    {
        config(['queue.failed.driver' => 'null']);
        $this->signInAsAdmin();

        $this->assertNull($this->health()->totals()->failedJobs);

        Livewire::test('pages::admin.health')->assertSee('Not kept in the database');
    }

    public function test_each_figure_is_one_query_and_reads_no_household_model(): void
    {
        $this->makeHousehold();
        $this->subscription();

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->health()->totals();

        $this->assertCount(6, $queries, 'Households, Users, Subscriptions, failed jobs, database size and logos: one query each.');
        foreach ($queries as $sql) {
            $this->assertMatchesRegularExpression('/count\(|sum\(|max\(|page_count/i', $sql, "Not an aggregate: {$sql}");
        }
    }

    public function test_the_totals_are_kept_for_a_few_minutes(): void
    {
        $this->households(5);
        $this->assertSame(5, $this->health()->totals()->households);

        Household::factory()->create();
        $this->assertSame(5, $this->health()->totals()->households, 'Still the cached figure.');

        $this->travel(PlatformHealth::CACHE_MINUTES + 1)->minutes();

        $this->assertSame(6, $this->health()->totals()->households);
    }

    public function test_the_storage_of_a_household_grows_with_what_it_keeps_and_is_rounded(): void
    {
        $this->makeHousehold();
        $small = $this->household;
        $big = Household::factory()->create();
        $this->owner = $this->userWith(HouseholdRole::Owner, $big);
        app(SeedCategories::class)->handle($big, 'en');
        $this->logo($big, 2_500_000);

        $storage = $this->health()->householdStorage([$small->id, $big->id]);

        $this->assertSame(0, $storage[$small->id], 'A small Household is only "under 100 KB".');
        $this->assertGreaterThan(2_400_000, $storage[$big->id]);
        $this->assertLessThan(2_700_000, $storage[$big->id]);
        $this->assertMatchesRegularExpression('/^\d\d0*$/', (string) $storage[$big->id], 'Two significant figures.');
    }

    public function test_the_storage_of_one_household_does_not_count_anothers(): void
    {
        $this->makeHousehold();
        $other = Household::factory()->create();
        $this->logo($this->household, 2_000_000);

        $this->assertSame(0, $this->health()->householdStorage([$other->id])[$other->id]);
    }

    public function test_sizes_are_rounded_and_the_smallest_are_only_under_the_floor(): void
    {
        $this->assertSame(0, ByteSize::coarse(0));
        $this->assertSame(0, ByteSize::coarse(ByteSize::FLOOR - 1));
        $this->assertSame(0, ByteSize::coarse(ByteSize::FLOOR), 'Rounds to 100,000, which is under the floor.');
        $this->assertSame(110000, ByteSize::coarse(108_000));
        $this->assertSame(2_500_000, ByteSize::coarse(2_499_999));
    }

    public function test_every_table_with_a_household_id_is_measured(): void
    {
        $unmeasured = [];

        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if (Schema::hasColumn($table, 'household_id') && ! array_key_exists($table, PlatformHealth::MEASURED)) {
                $unmeasured[] = $table;
            }
        }

        $this->assertSame([], $unmeasured, 'Add the table to PlatformHealth::MEASURED so storage is not undercounted.');
    }

    public function test_the_logo_total_counts_the_stored_pictures(): void
    {
        $this->makeHousehold();
        $this->logo($this->household, 3_000_000);

        $this->assertGreaterThan(2_900_000, $this->health()->totals()->logoBytes);
    }

    public function test_the_page_writes_sizes_in_the_admins_own_number_format(): void
    {
        $this->makeHousehold();
        $this->logo($this->household, 3_000_000);
        $admin = User::factory()->instanceAdmin()->create(['number_format' => 'point-comma']);
        $this->actingAs($admin);

        Livewire::test('pages::admin.health')->assertSeeInOrder(['Of which logos', '2,9 MB']);
    }

    public function test_the_households_list_shows_storage_as_a_coarse_label(): void
    {
        $this->makeHousehold();
        $this->logo($this->household, 3_000_000);
        Household::factory()->create(['name' => 'Klein Huishouden']);
        $this->signInAsAdmin();

        Livewire::test('pages::admin.households')
            ->assertSeeInOrder(['Name', 'Created', 'Users', 'Storage'])
            ->assertSee('2.9 MB')
            ->assertSee('Under 100 KB');
    }

    public function test_a_platform_without_households_is_a_valid_state(): void
    {
        $this->signInAsAdmin();

        Livewire::test('pages::admin.health')->assertOk()->assertSee('Platform health');
        Livewire::test('pages::admin.households')->assertOk()->assertSee('There are no Households yet.');

        $this->assertSame([], $this->health()->householdStorage([]));
        Cache::flush();
    }
}
