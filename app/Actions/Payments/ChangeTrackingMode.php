<?php

namespace App\Actions\Payments;

use App\Enums\TrackingMode;
use App\Models\Household;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The one place a Household's Tracking mode is changed (ADR 0004, 0019).
 *
 * - To Recorded: it starts today, in the Household's own time zone, and nothing before today is ever added. Today's
 *   charges are made at once, so that the first screen after the switch already has what is due.
 * - Back to Projected: the stored Payments stay as they are, whatever their status, and no new ones are made.
 * - To Recorded again later: it starts again from that day. The days in between are not filled in.
 */
class ChangeTrackingMode
{
    public function __construct(private GenerateDuePayments $generate)
    {
        //
    }

    /**
     * Change the mode. Choosing the mode it already has changes nothing.
     */
    public function handle(Household $household, TrackingMode $mode): Household
    {
        DB::transaction(function () use ($household, $mode) {
            $locked = Household::whereKey($household->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->tracking_mode === $mode) {
                return;
            }

            $today = CarbonImmutable::parse($locked->today()->format('Y-m-d'));

            $locked->update($mode === TrackingMode::Recorded
                ? ['tracking_mode' => $mode, 'recorded_since' => $today, 'payments_through' => $today->subDay()]
                : ['tracking_mode' => $mode]);

            if ($mode === TrackingMode::Recorded) {
                $this->generate->forHousehold($locked);
            }
        });

        return $household->refresh();
    }
}
