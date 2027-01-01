<?php

namespace Tests\Concerns;

use App\Data\StatisticsFigures;
use App\Enums\StatisticsDimension;
use App\Enums\StatisticsWindow;
use App\Models\Subscription;
use App\Models\User;
use App\Support\HouseholdStatistics;

/**
 * Statistics for tests, in the Household that BuildsSubscriptions makes, on Monday 15 June 2026: the last 12 months are July 2025 to
 * June 2026 and the next 12 are July 2026 to June 2027. Use it together with BuildsSubscriptions.
 */
trait BuildsStatistics
{
    private function today(): void
    {
        $this->travelTo('2026-06-15 10:00:00');
    }

    /**
     * A plain monthly Subscription paid on the fifth, of 10.00 EUR unless told otherwise.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function monthly(array $attributes = []): Subscription
    {
        return $this->subscription(['price_minor' => 10_00, 'cycle_start_date' => '2025-01-05', 'next_payment_date' => '2026-07-05', ...$attributes]);
    }

    private function figures(?User $as = null): StatisticsFigures
    {
        $household = $this->household->fresh();

        return app(HouseholdStatistics::class)->for($as ?? $this->owner, $household, $household->today());
    }

    /**
     * What each of the 24 months costs in a view, by month ("2026-06"), in minor units.
     *
     * @return array<string, int>
     */
    private function byMonth(StatisticsFigures $figures, ?string $view = 'EUR'): array
    {
        $view ??= 'EUR';
        $months = [];

        foreach ($figures->months() as $month) {
            $months[$month->first->format('Y-m')] = $figures->amount($month->cost, $view)->minor;
        }

        return $months;
    }

    /**
     * What a breakdown says, by label, in minor units.
     *
     * @return array<string, int>
     */
    private function breakdown(StatisticsFigures $figures, StatisticsDimension $dimension, StatisticsWindow $window = StatisticsWindow::Past, string $view = 'EUR'): array
    {
        $rows = [];

        foreach ($figures->breakdown($dimension, $window, $view) as $group) {
            $rows[$group->label] = $figures->amount($group->cost, $view)->minor;
        }

        return $rows;
    }
}
