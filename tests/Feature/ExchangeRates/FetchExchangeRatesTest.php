<?php

namespace Tests\Feature\ExchangeRates;

use App\Actions\ExchangeRates\FetchExchangeRates;
use App\Exceptions\ExchangeRateException;
use App\Models\ExchangeRate;
use App\Support\PlatformSettings;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesFrankfurter;
use Tests\TestCase;

/**
 * Fetching the ECB's rates from Frankfurter (ADR 0023): only while the Instance Admin has turned them on, with a request
 * that says nothing about anyone, and failing into "try again tomorrow" instead of anything a person would see.
 */
class FetchExchangeRatesTest extends TestCase
{
    use FakesFrankfurter, RefreshDatabase;

    private CarbonImmutable $today;

    protected function setUp(): void
    {
        parent::setUp();

        $this->today = CarbonImmutable::parse('2026-01-30');
    }

    private function turnOn(): void
    {
        app(PlatformSettings::class)->setExchangeRates(true);
    }

    private function fetch(): int
    {
        return app(FetchExchangeRates::class)->handle($this->today);
    }

    public function test_nothing_is_requested_while_exchange_rates_are_off(): void
    {
        $this->nothingMayBeRequested();

        $this->assertSame(0, $this->fetch());
        $this->artisan('exchange-rates:fetch')->expectsOutputToContain('nothing was requested')->assertSuccessful();

        $this->assertNothingRequested();
        $this->assertSame(0, ExchangeRate::count());
    }

    public function test_they_are_off_on_a_new_instance(): void
    {
        $this->assertFalse(app(PlatformSettings::class)->exchangeRatesAreOn());
    }

    public function test_the_rates_are_stored_by_day_as_exact_decimal_text(): void
    {
        $this->turnOn();
        $this->frankfurterAnswers($this->ecbAnswer());

        $this->assertSame(6, $this->fetch());

        $rate = ExchangeRate::where('quote', 'USD')->where('rate_date', '2026-01-30')->sole();
        $this->assertSame(['EUR', '1.0601'], [$rate->base, $rate->rate]);
        $this->assertSame('172.11', ExchangeRate::where('quote', 'JPY')->where('rate_date', '2026-01-29')->sole()->rate);
    }

    public function test_the_request_carries_no_identifying_data(): void
    {
        $this->turnOn();
        $this->frankfurterAnswers($this->ecbAnswer());

        $this->fetch();

        $this->assertCount(1, $this->requests());
        /** @var Request $request */
        $request = $this->requests()[0];

        $this->assertSame('GET', $request->method());
        $this->assertSame('Abonemen', $request->header('User-Agent')[0]);
        $this->assertSame('', $request->body());
        $this->assertSame([], array_intersect_key($request->headers(), array_flip(['Cookie', 'Authorization', 'Referer', 'Origin', 'X-Forwarded-For'])));

        // The whole of what is asked: the ECB's euro rates for a range of days. Not which currencies anyone holds.
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $this->assertSame(['base' => 'EUR', 'from' => '2025-11-01', 'providers' => 'ECB', 'to' => '2026-01-30'], collect($query)->sortKeys()->all());
        $this->assertSame('/v2/rates', parse_url($request->url(), PHP_URL_PATH));
        $this->assertSame('api.frankfurter.dev', parse_url($request->url(), PHP_URL_HOST));
    }

    public function test_running_it_again_changes_nothing_more(): void
    {
        $this->turnOn();
        $this->frankfurterAnswers($this->ecbAnswer());

        $this->fetch();

        $this->assertSame(0, $this->fetch());
        $this->assertSame(6, ExchangeRate::count());
    }

    public function test_a_stored_rate_is_never_rewritten(): void
    {
        $this->turnOn();
        ExchangeRate::create(['base' => 'EUR', 'quote' => 'USD', 'rate_date' => '2026-01-30', 'rate' => '1.0000']);
        $this->frankfurterAnswers($this->ecbAnswer());

        $this->fetch();

        $this->assertSame('1.0000', ExchangeRate::where('quote', 'USD')->where('rate_date', '2026-01-30')->sole()->rate);
    }

    public function test_the_first_run_asks_for_ninety_days_and_later_runs_start_from_the_newest_rate(): void
    {
        $this->turnOn();
        $this->frankfurterAnswers($this->ecbAnswer());

        $this->fetch();
        $this->fetch();

        [$first, $second] = $this->requests();
        parse_str((string) parse_url($first->url(), PHP_URL_QUERY), $a);
        parse_str((string) parse_url($second->url(), PHP_URL_QUERY), $b);

        $this->assertSame('2025-11-01', $a['from']);
        // The newest day is asked for again: harmless, and it completes a day that was only partly published.
        $this->assertSame('2026-01-30', $b['from']);
    }

    public function test_after_a_long_pause_it_does_not_ask_for_more_than_ninety_days(): void
    {
        $this->turnOn();
        ExchangeRate::create(['base' => 'EUR', 'quote' => 'USD', 'rate_date' => '2024-01-05', 'rate' => '1.0900']);
        $this->frankfurterAnswers($this->ecbAnswer());

        $this->fetch();

        parse_str((string) parse_url($this->requests()[0]->url(), PHP_URL_QUERY), $query);
        $this->assertSame('2025-11-01', $query['from']);
    }

    public function test_entries_that_are_not_usable_rates_are_left_out_and_the_rest_is_kept(): void
    {
        $this->turnOn();
        $this->frankfurterAnswers([
            ['date' => '2026-01-30', 'base' => 'EUR', 'quote' => 'USD', 'rate' => 1.0601],
            ['date' => '2026-01-30', 'base' => 'EUR', 'quote' => 'EUR', 'rate' => 1.0],
            ['date' => '2026-01-30', 'base' => 'USD', 'quote' => 'JPY', 'rate' => 150.0],
            ['date' => '2026-01-30', 'base' => 'EUR', 'quote' => 'CMD', 'rate' => 1.0686],
            ['date' => '2026-01-30', 'base' => 'EUR', 'quote' => 'GBP', 'rate' => 0],
            ['date' => '2026-01-30', 'base' => 'EUR', 'quote' => 'CHF', 'rate' => 'cheap'],
            ['date' => '2026-01-30', 'base' => 'EUR', 'quote' => 'SEK'],
            ['date' => 'yesterday', 'base' => 'EUR', 'quote' => 'NOK', 'rate' => 11.0],
            'nonsense',
        ]);

        $this->assertSame(1, $this->fetch());
        $this->assertSame(['USD'], ExchangeRate::pluck('quote')->all());
    }

    public function test_a_currency_the_ecb_does_not_publish_is_simply_not_there(): void
    {
        $this->turnOn();
        $this->frankfurterAnswers($this->ecbAnswer(['2026-01-30' => ['USD' => 1.0601]]));

        $this->fetch();

        $this->assertSame(0, ExchangeRate::where('quote', 'CHF')->count());
    }

    public function test_an_answer_with_no_new_days_is_fine(): void
    {
        $this->turnOn();
        $this->frankfurterAnswers([]);

        $this->assertSame(0, $this->fetch());
    }

    /**
     * @return array<string, array{0: array<mixed>|string, 1: int}>
     */
    public static function answersThatCannotBeUsed(): array
    {
        return [
            'an object instead of a list' => [['message' => 'not found'], 200],
            'an error page' => ['<html>Bad gateway</html>', 200],
            'nothing usable in the list' => [[['foo' => 'bar'], ['date' => 'x']], 200],
            'the service is down' => [['message' => 'down'], 503],
            'not found' => [['message' => 'not found'], 404],
            'rate limited' => [['message' => 'slow down'], 429],
        ];
    }

    /**
     * @dataProvider answersThatCannotBeUsed
     *
     * @param  array<mixed>|string  $body
     */
    #[DataProvider('answersThatCannotBeUsed')]
    public function test_an_answer_that_cannot_be_used_stores_nothing_and_raises_one_exception(array|string $body, int $status): void
    {
        $this->turnOn();
        $this->frankfurterAnswers($body, $status);

        try {
            $this->fetch();
            $this->fail('An unusable answer should not be accepted.');
        } catch (ExchangeRateException) {
            $this->assertSame(0, ExchangeRate::count());
        }
    }

    public function test_a_service_that_cannot_be_reached_raises_the_same_exception(): void
    {
        $this->turnOn();
        Http::preventStrayRequests();
        Http::fake(fn () => throw new ConnectionException('cURL error 28: timed out'));

        $this->expectException(ExchangeRateException::class);

        $this->fetch();
    }

    public function test_the_scheduled_command_reports_a_failure_without_throwing_and_logs_only_the_reason(): void
    {
        $this->turnOn();
        Log::spy();
        $this->frankfurterAnswers(['message' => 'slow down'], 429);

        $this->artisan('exchange-rates:fetch')->assertFailed();

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $message === 'Exchange rates could not be fetched.' && array_keys($context) === ['reason']);
    }

    public function test_the_command_is_scheduled_daily(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($event) => str_contains((string) $event->command, 'exchange-rates:fetch'));

        $this->assertCount(1, $events);
        $this->assertSame('30 17 * * *', $events->first()->expression);
        $this->assertSame('Europe/Berlin', (string) $events->first()->timezone);
    }
}
