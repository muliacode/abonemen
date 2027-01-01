<?php

namespace App\Support;

use App\Data\HouseholdFacts;
use App\Data\PlatformTotals;
use App\Models\Household;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Everything the Instance Admin may know about how the platform is doing, and nothing about what is inside a Household (ADR 0003, ADR 0027).
 *
 * It answers with aggregates and reads them with plain queries: no Household's Subscriptions, Members or Categories are
 * loaded, so nothing protected is decrypted to make a figure (the one exception is a Household's name, which the Households
 * list has always shown). There is no public method that returns a count of a Household's Subscriptions or Members, and a test
 * lists the public methods so that adding one is a decision somebody has to make.
 *
 * Figures are cached for a few minutes: the page is calm, not live, and a busy instance is not asked to add up every table
 * on each visit.
 */
class PlatformHealth
{
    /**
     * How long a figure is kept, in minutes.
     */
    public const CACHE_MINUTES = 5;

    /**
     * What a row costs that the measured columns do not cover (keys, dates, flags and the index entries), in bytes.
     *
     * An estimate, the same for every row.
     */
    private const ROW_OVERHEAD = '100';

    /**
     * The Household-owned tables, the column that says which Household a row belongs to, and the columns that hold text
     * or protected values. Their length is what is measured; their content is never read.
     *
     * A table with a household_id is added here or a test fails, so storage is never quietly undercounted. Every name is a
     * literal of ours: they go into the query as they are, so nothing from outside may ever become one.
     */
    public const MEASURED = [
        'households' => ['id', ['name', 'data_key']],
        'members' => ['household_id', ['name', 'nickname']],
        'categories' => ['household_id', ['name']],
        'payment_methods' => ['household_id', ['name']],
        'tags' => ['household_id', ['name']],
        'subscriptions' => ['household_id', ['name', 'notes', 'url', 'price_minor']],
        'subscription_prices' => ['household_id', ['price_minor']],
        'subscription_logos' => ['household_id', ['image']],
        // Only who a Subscription is shared with: no text, so a row costs the flat allowance.
        'subscription_visibility_grants' => ['household_id', []],
        'payments' => ['household_id', ['amount_minor']],
        'budgets' => ['household_id', ['amount_minor']],
        'invites' => ['household_id', ['email']],
        'household_connections' => ['household_id', ['confirmed_destination']],
        // Only who holds which role: no text, so a row costs the flat allowance.
        'roles' => ['household_id', []],
        'model_has_roles' => ['household_id', []],
        'model_has_permissions' => ['household_id', []],
    ];

    /**
     * Get the platform-wide totals, as they were at most a few minutes ago.
     */
    public function totals(): PlatformTotals
    {
        return Cache::remember('platform-health.totals', now()->addMinutes(self::CACHE_MINUTES), fn () => $this->measureTotals());
    }

    /**
     * Get a page of Households, newest first: name, creation date, user count and a coarse storage size, and nothing else.
     *
     * @return LengthAwarePaginator<int, HouseholdFacts>
     */
    public function households(int $perPage = 25): LengthAwarePaginator
    {
        $page = Household::query()
            ->withCount(['members as users_count' => fn ($members) => $members->whereNotNull('user_id')])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        $storage = $this->householdStorage(array_values($page->getCollection()->map(fn (Household $household): int => $household->id)->all()));

        return $page->through(fn (Household $household) => new HouseholdFacts(
            $household->id,
            $household->name,
            CarbonImmutable::instance($household->created_at),
            (int) $household->getAttribute('users_count'),
            $storage[$household->id] ?? 0,
        ));
    }

    /**
     * Get how much each of the given Households stores, coarsely rounded, keyed by Household id.
     *
     * It measures the length of the stored text and protected values in the Household's rows, plus a flat allowance per row
     * for the rest. Nothing is decrypted or read, and the result is an estimate of what the Household adds to the database:
     * good to compare Households and to see which one is growing, not an invoice. The exact size of the whole database is
     * on the totals.
     *
     * @param  list<int>  $householdIds
     * @return array<int, int>
     */
    public function householdStorage(array $householdIds): array
    {
        if ($householdIds === []) {
            return [];
        }

        sort($householdIds);

        return Cache::remember(
            'platform-health.storage.'.md5(implode(',', $householdIds)),
            now()->addMinutes(self::CACHE_MINUTES),
            fn () => $this->measureStorage($householdIds),
        );
    }

    /**
     * @param  list<int>  $householdIds
     * @return array<int, int>
     */
    private function measureStorage(array $householdIds): array
    {
        $union = null;

        foreach (self::MEASURED as $table => [$owner, $columns]) {
            $sum = '0';

            foreach ($columns as $column) {
                $sum .= ' + '.$this->lengthOf($column);
            }

            $query = DB::table($table)
                ->select([new Expression($owner.' as household_id'), new Expression('SUM('.self::ROW_OVERHEAD.' + '.$sum.') as bytes')])
                ->whereIn($owner, $householdIds)
                ->groupBy($owner);

            $union = $union === null ? $query : $union->unionAll($query);
        }

        return DB::query()
            ->fromSub($union, 'measured')
            ->selectRaw('household_id, SUM(bytes) as bytes')
            ->groupBy('household_id')
            ->pluck('bytes', 'household_id')
            ->map(fn ($bytes) => ByteSize::coarse((int) $bytes))
            ->all();
    }

    private function measureTotals(): PlatformTotals
    {
        $households = (int) DB::table('households')->count();
        $subscriptions = (int) DB::table('subscriptions')->count();

        // Below this many Households a total of Subscriptions is one Household's own count, so it is given as a range.
        $withheld = $households < (int) config('abonemen.health_floor');

        [$failedJobs, $lastFailedAt] = $this->failedJobs();

        return new PlatformTotals(
            households: $households,
            users: (int) DB::table('users')->count(),
            subscriptions: $withheld && $subscriptions > 0 ? null : $subscriptions,
            subscriptionsRange: $withheld && $subscriptions > 0 ? $this->range($subscriptions) : null,
            databaseBytes: ($size = $this->databaseSize()) === null ? null : ByteSize::coarse($size),
            logoBytes: ByteSize::coarse((int) DB::table('subscription_logos')->sum(new Expression($this->lengthOf('image')))),
            failedJobs: $failedJobs,
            lastFailedAt: $lastFailedAt,
        );
    }

    /**
     * Get the band that a count falls in: 1 to 9, 10 to 99, 100 to 999, 1,000 or more.
     *
     * @return array{0: int, 1: int|null}
     */
    private function range(int $count): array
    {
        foreach ([[1, 9], [10, 99], [100, 999]] as [$from, $to]) {
            if ($count <= $to) {
                return [$from, $to];
            }
        }

        return [1000, null];
    }

    /**
     * Get how many jobs failed and when the latest did: two figures in one query that never selects a payload or an error.
     *
     * Failed jobs keep the whole job, which can hold a Household's data, and the exception message, which can quote it.
     * Neither is read here. Null when failed jobs are not kept in the database.
     *
     * @return array{0: int|null, 1: CarbonImmutable|null}
     */
    private function failedJobs(): array
    {
        if (! in_array(config('queue.failed.driver'), ['database', 'database-uuids'], true)) {
            return [null, null];
        }

        $row = DB::connection(config('queue.failed.database'))
            ->table(config('queue.failed.table'))
            ->selectRaw('COUNT(*) as total, MAX(failed_at) as latest')
            ->first();

        return [(int) $row->total, $row->latest ? CarbonImmutable::parse($row->latest) : null];
    }

    /**
     * Get the size of the whole database in bytes, or null for a kind that is not asked.
     */
    private function databaseSize(): ?int
    {
        $connection = DB::connection();

        $size = match ($connection->getDriverName()) {
            'sqlite' => $connection->scalar('select page_count * page_size from pragma_page_count(), pragma_page_size()'),
            'mysql', 'mariadb' => $connection->scalar('select coalesce(sum(data_length + index_length), 0) from information_schema.tables where table_schema = database()'),
            'pgsql' => $connection->scalar('select pg_database_size(current_database())'),
            default => null,
        };

        return $size === null ? null : (int) $size;
    }

    /**
     * Get the SQL for the length in bytes of a column of ours, as 0 when it is empty, whichever database this is.
     *
     * Only the names in MEASURED and our own literals go in here, never anything that arrives from outside.
     *
     * @param  literal-string  $column
     * @return literal-string
     */
    private function lengthOf(string $column): string
    {
        [$open, $close] = match (DB::connection()->getDriverName()) {
            'sqlite' => ['length(CAST(', ' AS BLOB))'],
            'sqlsrv' => ['DATALENGTH(', ')'],
            default => ['octet_length(', ')'],
        };

        return 'COALESCE('.$open.$column.$close.', 0)';
    }
}
