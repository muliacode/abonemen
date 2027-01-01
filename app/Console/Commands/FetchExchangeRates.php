<?php

namespace App\Console\Commands;

use App\Actions\ExchangeRates\FetchExchangeRates as Fetch;
use App\Exceptions\ExchangeRateException;
use App\Support\ExchangeRates;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('exchange-rates:fetch')]
#[Description('Store the ECB exchange rates that are not stored yet, when the Instance Admin has turned exchange rates on')]
class FetchExchangeRates extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(ExchangeRates $rates, Fetch $fetch): int
    {
        if (! $rates->areOn()) {
            $this->components->info('Exchange rates are off, so nothing was requested.');

            return self::SUCCESS;
        }

        try {
            $stored = $fetch->handle();
        } catch (ExchangeRateException $exception) {
            // Tomorrow's run fills in the days missed. Only the reason is logged, never anything about a Household.
            Log::warning('Exchange rates could not be fetched.', ['reason' => $exception->getMessage()]);
            $this->components->warn($exception->getMessage().' It will be tried again on the next run.');

            return self::FAILURE;
        }

        $this->components->info("Stored {$stored} new exchange rate(s).");

        return self::SUCCESS;
    }
}
