<?php

namespace Tests\Feature\Subscriptions;

use App\Actions\Subscriptions\RollCommitmentsForward;
use App\Enums\HouseholdRole;
use App\Enums\LifecycleAction;
use App\Enums\SubscriptionStatus;
use App\Models\Category;
use App\Models\Household;
use App\Models\Member;
use App\Models\Subscription;
use App\Models\User;
use App\Support\SubscriptionLifecycle;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * A Commitment is a minimum term: an end date, an optional renewal length and the fee for cancelling inside it.
 * The fee is information shown before cancelling and is never part of any total.
 */
class CommitmentsTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->travelTo('2027-03-10 12:00:00');
    }

    /**
     * A Subscription paid 15.00 EUR on the 20th of each month, held in a minimum term until 20 September 2027.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function committed(array $fee, array $attributes = []): Subscription
    {
        return $this->subscription([
            'price_minor' => 1500,
            'cycle_start_date' => '2027-01-20',
            'next_payment_date' => '2027-03-20',
            'commitment_ends_on' => '2027-09-20',
            'commitment_fee' => $fee,
            ...$attributes,
        ]);
    }

    private function form(?Subscription $subscription = null, ?User $as = null): Testable
    {
        return Livewire::actingAs($as ?? $this->owner)->test('subscription-form', ['household' => $this->household, 'subscription' => $subscription?->id]);
    }

    private function page(Subscription $subscription, ?User $as = null): Testable
    {
        return Livewire::actingAs($as ?? $this->owner)->test('pages::subscriptions.show', ['current_household' => $this->household, 'subscription' => $subscription->id]);
    }

    private function fillRequired(Testable $form): Testable
    {
        return $form->set('name', 'Adobe')->set('price', '15.00')->set('nextPaymentDate', '2027-03-20');
    }

    // The form

    public function test_the_minimum_term_is_optional_and_a_subscription_without_one_has_none(): void
    {
        $this->fillRequired($this->form())->call('save')->assertHasNoErrors();

        $subscription = Subscription::sole();

        $this->assertNull($subscription->commitment_ends_on);
        $this->assertNull($subscription->commitment_renewal_months);
        $this->assertNull($subscription->commitment_fee);
        $this->assertNull($subscription->commitment());
    }

    public function test_an_editor_records_an_end_date_a_renewal_length_and_a_fixed_fee(): void
    {
        $this->fillRequired($this->form(as: $this->userWith(HouseholdRole::Editor)))
            ->set('commitmentEndsOn', '2027-09-20')
            ->set('commitmentRenewalMonths', '12')
            ->set('feeKind', 'fixed')
            ->set('feeValue', '45,50')
            ->call('save')
            ->assertHasNoErrors();

        $commitment = Subscription::sole()->commitment();

        $this->assertSame('2027-09-20', $commitment->endsOn->format('Y-m-d'));
        $this->assertSame(12, $commitment->renewalMonths);
        $this->assertSame('fixed', $commitment->fee->kind());
        $this->assertSame('45.50 EUR', $commitment->fee->fixedAmount()->format('en'));
    }

    public function test_a_fee_can_be_a_share_of_the_remaining_payments(): void
    {
        $this->fillRequired($this->form())
            ->set('commitmentEndsOn', '2027-09-20')
            ->set('feeKind', 'share')
            ->set('feeValue', '12,5')
            ->call('save')
            ->assertHasNoErrors();

        $commitment = Subscription::sole()->commitment();

        $this->assertNull($commitment->renewalMonths);
        $this->assertSame('share', $commitment->fee->kind());
        $this->assertSame('12.5', $commitment->fee->percent());
    }

    public function test_a_minimum_term_with_no_fee_is_stored_without_one(): void
    {
        $this->fillRequired($this->form())->set('commitmentEndsOn', '2027-09-20')->call('save')->assertHasNoErrors();

        $subscription = Subscription::sole();

        $this->assertNull($subscription->commitment_fee);
        $this->assertSame('none', $subscription->commitment()->fee->kind());
    }

    public function test_the_form_shows_what_is_stored_and_changing_it_or_clearing_it_works(): void
    {
        $subscription = $this->committed(['type' => 'share', 'hundredths' => 5000], ['commitment_renewal_months' => 6]);

        $form = $this->form($subscription);

        $this->assertSame('2027-09-20', $form->get('commitmentEndsOn'));
        $this->assertSame('6', $form->get('commitmentRenewalMonths'));
        $this->assertSame('share', $form->get('feeKind'));
        $this->assertSame('50', $form->get('feeValue'));

        $form->set('feeKind', 'fixed')->set('feeValue', '20')->call('save')->assertHasNoErrors();

        $this->assertSame(['type' => 'fixed', 'minor' => 2000, 'currency' => 'EUR'], $subscription->fresh()->commitment_fee);

        $this->form($subscription->fresh())->set('commitmentEndsOn', '')->set('commitmentRenewalMonths', '')->set('feeKind', 'none')->call('save')->assertHasNoErrors();

        $cleared = $subscription->fresh();

        $this->assertNull($cleared->commitment_ends_on);
        $this->assertNull($cleared->commitment_renewal_months);
        $this->assertNull($cleared->commitment_fee);
    }

    public function test_a_fixed_fee_keeps_its_own_currency_when_the_price_currency_changes(): void
    {
        $subscription = $this->committed(['type' => 'fixed', 'minor' => 4500, 'currency' => 'EUR']);
        $subscription->prices()->create(['household_id' => $this->household->id, 'effective_from' => '2027-03-01', 'price_minor' => 1700, 'currency' => 'JPY']);

        $this->form($subscription->fresh())->assertSet('feeValue', '45.00')->set('name', 'Adobe')->call('save')->assertHasNoErrors();

        $stored = $subscription->fresh()->commitment_fee;

        $this->assertSame(['type' => 'fixed', 'minor' => 4500, 'currency' => 'EUR'], $stored);
    }

    public function test_choosing_the_kind_of_fee_again_uses_the_currency_of_the_price(): void
    {
        $subscription = $this->committed(['type' => 'fixed', 'minor' => 4500, 'currency' => 'USD']);

        $this->form($subscription)->set('feeKind', 'share')->set('feeKind', 'fixed')->set('feeValue', '20')->call('save')->assertHasNoErrors();

        $this->assertSame(['type' => 'fixed', 'minor' => 2000, 'currency' => 'EUR'], $subscription->fresh()->commitment_fee);
    }

    public function test_a_renewal_length_or_a_fee_needs_an_end_date(): void
    {
        $this->fillRequired($this->form())->set('commitmentRenewalMonths', '12')->call('save')->assertHasErrors('commitmentEndsOn');
        $this->fillRequired($this->form())->set('feeKind', 'share')->set('feeValue', '50')->call('save')->assertHasErrors('commitmentEndsOn');

        $this->assertSame(0, Subscription::count());
    }

    public function test_the_fee_value_must_make_sense_for_its_kind(): void
    {
        $base = fn () => $this->fillRequired($this->form())->set('commitmentEndsOn', '2027-09-20');

        $base()->set('feeKind', 'fixed')->set('feeValue', '')->call('save')->assertHasErrors('feeValue');
        $base()->set('feeKind', 'fixed')->set('feeValue', 'a lot')->call('save')->assertHasErrors('feeValue');
        $base()->set('feeKind', 'fixed')->set('feeValue', '4.999')->call('save')->assertHasErrors('feeValue');
        $base()->set('feeKind', 'share')->set('feeValue', '101')->call('save')->assertHasErrors('feeValue');
        $base()->set('feeKind', 'share')->set('feeValue', '0')->call('save')->assertHasErrors('feeValue');
        $base()->set('feeKind', 'share')->set('feeValue', '12.345')->call('save')->assertHasErrors('feeValue');
        $base()->set('feeKind', 'surprise')->call('save')->assertHasErrors('feeKind');
        $base()->set('commitmentRenewalMonths', '0')->call('save')->assertHasErrors('commitmentRenewalMonths');
        $base()->set('commitmentRenewalMonths', 'x')->call('save')->assertHasErrors('commitmentRenewalMonths');
        $this->fillRequired($this->form())->set('commitmentEndsOn', 'tomorrow')->call('save')->assertHasErrors('commitmentEndsOn');

        $this->assertSame(0, Subscription::count());
    }

    public function test_a_viewer_cannot_open_the_form(): void
    {
        $subscription = $this->committed(['type' => 'none']);

        $this->form($subscription, $this->userWith(HouseholdRole::Viewer))->assertForbidden();
    }

    public function test_the_fee_is_unreadable_in_the_raw_database_and_the_dates_are_plain(): void
    {
        $this->fillRequired($this->form())
            ->set('commitmentEndsOn', '2027-09-20')
            ->set('commitmentRenewalMonths', '12')
            ->set('feeKind', 'fixed')
            ->set('feeValue', '4321.00')
            ->call('save')
            ->assertHasNoErrors();

        $raw = DB::table('subscriptions')->first();

        $this->assertStringNotContainsString('432100', (string) $raw->commitment_fee);
        $this->assertStringNotContainsString('fixed', (string) $raw->commitment_fee);
        $this->assertStringNotContainsString('EUR', (string) $raw->commitment_fee);
        $this->assertSame('2027-09-20', substr($raw->commitment_ends_on, 0, 10));
        $this->assertSame(12, (int) $raw->commitment_renewal_months);
        $this->assertSame(432100, Subscription::sole()->commitment()->fee->fixedAmount()->minor);
    }

    public function test_the_subscription_page_shows_the_term_and_the_fee(): void
    {
        $subscription = $this->committed(['type' => 'share', 'hundredths' => 5000], ['commitment_renewal_months' => 12]);

        $this->page($subscription)
            ->assertSee('Minimum term')
            ->assertSee('Until 20 September 2027.')
            ->assertSee('Renews for 12 months.')
            ->assertSee('Fee if I cancel early')
            ->assertSee('50% of the remaining payments');

        $this->page($this->subscription())->assertDontSee('Minimum term');
    }

    // Cancelling

    public function test_cancelling_inside_a_commitment_shows_the_expected_fee_first(): void
    {
        $subscription = $this->committed(['type' => 'share', 'hundredths' => 5000]);

        // The suggestion is the 20 March payment: six payments (March to August) remain, half of 6 x 15.00.
        $this->page($subscription)
            ->call('start', 'cancel')
            ->assertSet('date', '2027-03-20')
            ->assertSee('Cancelling now may cost about 45.00 EUR. Ending on 20 September 2027 avoids it.');
    }

    public function test_the_expected_fee_follows_the_date_typed_in_the_dialog(): void
    {
        $subscription = $this->committed(['type' => 'fixed', 'minor' => 4500, 'currency' => 'EUR']);

        $this->page($subscription)
            ->call('start', 'cancel')
            ->assertSee('about 45.00 EUR')
            ->set('date', '2027-09-20')
            ->assertDontSee('Cancelling now may cost')
            ->set('date', '2027-09-19')
            ->assertSee('Cancelling now may cost about 45.00 EUR');
    }

    public function test_a_fee_of_none_or_a_cancellation_outside_the_commitment_warns_of_nothing(): void
    {
        $lifecycle = app(SubscriptionLifecycle::class);

        $none = $this->committed(['type' => 'none']);
        $this->assertSame([], $lifecycle->warnings($none, LifecycleAction::Cancel, new DateTimeImmutable('2027-04-01')));

        $without = $this->subscription();
        $this->assertSame([], $lifecycle->warnings($without, LifecycleAction::Cancel, new DateTimeImmutable('2027-04-01')));

        $fixed = $this->committed(['type' => 'fixed', 'minor' => 4500, 'currency' => 'EUR']);
        $this->assertSame([], $lifecycle->warnings($fixed, LifecycleAction::Cancel, new DateTimeImmutable('2027-09-20')), 'cancelling on the end date is outside the commitment');
        $this->assertSame([], $lifecycle->warnings($fixed, LifecycleAction::Cancel, new DateTimeImmutable('2028-01-01')));
        $this->assertSame([], $lifecycle->warnings($fixed, LifecycleAction::Pause, new DateTimeImmutable('2027-04-01')), 'only cancelling has a fee');
    }

    public function test_the_fee_follows_a_price_change_inside_the_commitment(): void
    {
        $subscription = $this->committed(['type' => 'share', 'hundredths' => 10000]);
        $subscription->prices()->create(['household_id' => $this->household->id, 'effective_from' => '2027-07-01', 'price_minor' => 2000, 'currency' => 'EUR']);

        // March to June at 15.00, July and August at 20.00.
        $this->assertSame(10000, $subscription->fresh()->expectedEarlyCancellationFee(new DateTimeImmutable('2027-03-20'))->minor);
    }

    public function test_a_share_over_a_currency_switch_names_no_amount(): void
    {
        $subscription = $this->committed(['type' => 'share', 'hundredths' => 10000]);
        $subscription->prices()->create(['household_id' => $this->household->id, 'effective_from' => '2027-07-01', 'price_minor' => 2000, 'currency' => 'USD']);

        $this->assertNull($subscription->fresh()->expectedEarlyCancellationFee(new DateTimeImmutable('2027-03-20')));

        $this->page($subscription)
            ->call('start', 'cancel')
            ->assertSet('date', '2027-09-20')
            ->set('date', '2027-04-01')
            ->assertSee('may cost a share of the payments that remain in the minimum term. Ending on 20 September 2027 avoids it.');
    }

    public function test_when_the_fee_is_every_remaining_payment_the_commitment_end_is_suggested(): void
    {
        $lifecycle = app(SubscriptionLifecycle::class);
        $today = CarbonImmutable::parse('2027-03-10');

        $all = $this->committed(['type' => 'share', 'hundredths' => 10000]);
        $this->assertSame('2027-09-20', $lifecycle->suggestedDate($all, LifecycleAction::Cancel, $today)->format('Y-m-d'));

        $half = $this->committed(['type' => 'share', 'hundredths' => 5000]);
        $this->assertSame('2027-03-20', $lifecycle->suggestedDate($half, LifecycleAction::Cancel, $today)->format('Y-m-d'));

        $fixed = $this->committed(['type' => 'fixed', 'minor' => 4500, 'currency' => 'EUR']);
        $this->assertSame('2027-03-20', $lifecycle->suggestedDate($fixed, LifecycleAction::Cancel, $today)->format('Y-m-d'));

        $over = $this->committed(['type' => 'share', 'hundredths' => 10000], ['commitment_ends_on' => '2027-03-10']);
        $this->assertSame('2027-03-20', $lifecycle->suggestedDate($over, LifecycleAction::Cancel, $today)->format('Y-m-d'), 'a commitment that has ended is not suggested');
    }

    public function test_the_dialog_prefills_the_commitment_end_when_the_fee_is_every_remaining_payment(): void
    {
        $subscription = $this->committed(['type' => 'share', 'hundredths' => 10000]);

        $this->page($subscription)
            ->call('start', 'cancel')
            ->assertSet('date', '2027-09-20')
            ->call('confirm')
            ->assertHasNoErrors();

        $cancelled = $subscription->fresh();

        $this->assertSame(SubscriptionStatus::Cancelled, $cancelled->status);
        $this->assertSame('2027-09-20', $cancelled->ends_on->format('Y-m-d'));
    }

    // Never in a total

    public function test_the_fee_never_changes_a_price_or_a_cost(): void
    {
        $plain = $this->subscription(['price_minor' => 1500, 'cycle_start_date' => '2027-01-20', 'next_payment_date' => '2027-03-20']);
        $committed = $this->committed(['type' => 'fixed', 'minor' => 999900, 'currency' => 'EUR']);

        $day = new DateTimeImmutable('2027-04-01');

        $this->assertTrue($plain->price()->equals($committed->price()));
        $this->assertTrue($plain->priceOn($day)->equals($committed->fresh()->priceOn($day)));
        $this->assertTrue($plain->cycle()->monthlyEquivalent($plain->price())->equals($committed->cycle()->monthlyEquivalent($committed->price())));
        $this->assertSame($plain->price_minor, $committed->price_minor);

        // The Subscription's page shows the price as it is, without the fee.
        $this->page($committed)->assertSeeHtml('15.00 EUR every month');
    }

    public function test_only_the_lifecycle_asks_for_the_fee_and_only_known_code_reads_it(): void
    {
        $this->assertSame(
            ['app/Models/Subscription.php', 'app/Support/SubscriptionLifecycle.php'],
            $this->filesMentioning('expectedEarlyCancellationFee'),
            'The expected fee is information for the cancel dialog; nothing that adds up money may read it.',
        );

        // Everything that may read the Commitment or its stored fee. A class that adds up money is not in this list: if
        // one needs to be, it is a decision to make here, in the open, and not a total that quietly includes a fee.
        $this->assertSame([
            'app/Actions/Subscriptions/SaveSubscription.php',
            'app/Data/SubscriptionRow.php',
            'app/Export/CommitmentsPart.php',
            'app/Models/Subscription.php',
            'app/Support/SubscriptionLifecycle.php',
            'resources/views/components/subscription-form.blade.php',
        ], $this->filesMentioning('commitment_fee', '->commitment()'));
    }

    /**
     * @return list<string> The app and view files that contain any of the texts, sorted
     */
    private function filesMentioning(string ...$texts): array
    {
        $paths = [...glob(base_path('resources/views/{,*/,*/*/}*.blade.php'), GLOB_BRACE)];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app'), \FilesystemIterator::SKIP_DOTS)) as $file) {
            $paths[] = $file->getPathname();
        }

        $found = [];

        foreach ($paths as $path) {
            $source = file_get_contents($path);

            foreach ($texts as $text) {
                if (str_contains($source, $text)) {
                    $found[] = str_replace('\\', '/', substr($path, strlen(base_path()) + 1));
                    break;
                }
            }
        }

        sort($found);

        return $found;
    }

    // Cancel-by dates

    public function test_the_commitment_end_date_is_a_cancel_by_date_while_it_is_ahead(): void
    {
        $today = CarbonImmutable::parse('2027-03-10');

        $ahead = $this->committed(['type' => 'none']);
        $this->assertSame(['commitment' => '2027-09-20'], array_map(fn ($date) => $date->format('Y-m-d'), $ahead->cancelByDates($today)));

        $endsToday = $this->committed(['type' => 'none'], ['commitment_ends_on' => '2027-03-10']);
        $this->assertSame(['commitment'], array_keys($endsToday->cancelByDates($today)));

        $over = $this->committed(['type' => 'none'], ['commitment_ends_on' => '2027-03-09']);
        $this->assertSame([], $over->cancelByDates($today));

        $this->assertSame([], $this->subscription()->cancelByDates($today));
    }

    public function test_a_subscription_that_can_no_longer_be_cancelled_has_no_cancel_by_date(): void
    {
        $today = CarbonImmutable::parse('2027-03-10');

        foreach ([SubscriptionStatus::Cancelled, SubscriptionStatus::Ended] as $status) {
            $this->assertSame([], $this->committed(['type' => 'none'], ['status' => $status, 'ends_on' => '2027-04-01'])->cancelByDates($today));
        }

        foreach ([SubscriptionStatus::Active, SubscriptionStatus::Paused] as $status) {
            $this->assertSame(['commitment'], array_keys($this->committed(['type' => 'none'], ['status' => $status])->cancelByDates($today)));
        }
    }

    // Rolling over

    private function rollAt(string $moment): int
    {
        return app(RollCommitmentsForward::class)->handle(new DateTimeImmutable($moment));
    }

    public function test_a_commitment_with_a_renewal_length_rolls_forward_the_day_after_its_end_date_and_not_before(): void
    {
        $subscription = $this->committed(['type' => 'none'], ['commitment_ends_on' => '2027-03-10', 'commitment_renewal_months' => 12]);

        $this->assertSame(0, $this->rollAt('2027-03-09 12:00:00'));
        $this->assertSame(0, $this->rollAt('2027-03-10 21:00:00'), 'the end date is still the last day to cancel by');
        $this->assertSame('2027-03-10', $subscription->fresh()->commitment_ends_on->format('Y-m-d'));

        $this->assertSame(1, $this->rollAt('2027-03-11 08:00:00'));
        $this->assertSame('2028-03-10', $subscription->fresh()->commitment_ends_on->format('Y-m-d'));
    }

    public function test_rolling_twice_changes_nothing_more(): void
    {
        $subscription = $this->committed(['type' => 'none'], ['commitment_ends_on' => '2027-03-10', 'commitment_renewal_months' => 12]);

        $this->assertSame(1, $this->rollAt('2027-03-11 08:00:00'));
        $this->assertSame(0, $this->rollAt('2027-03-11 09:00:00'));
        $this->assertSame('2028-03-10', $subscription->fresh()->commitment_ends_on->format('Y-m-d'));
    }

    public function test_a_missed_run_catches_up_in_one_step(): void
    {
        $subscription = $this->committed(['type' => 'none'], ['commitment_ends_on' => '2025-01-31', 'commitment_renewal_months' => 1]);

        $this->assertSame(1, $this->rollAt('2027-03-11 08:00:00'));
        $this->assertSame('2027-03-31', $subscription->fresh()->commitment_ends_on->format('Y-m-d'));
    }

    public function test_the_end_date_is_judged_on_the_households_own_day(): void
    {
        $amsterdam = $this->committed(['type' => 'none'], ['commitment_ends_on' => '2027-03-10', 'commitment_renewal_months' => 12]);

        $other = Household::factory()->create(['timezone' => 'America/New_York']);
        $inNewYork = $this->subscription(['holder_id' => Member::factory()->create(['household_id' => $other->id])->id, 'category_id' => Category::factory()->create(['household_id' => $other->id])->id, 'commitment_ends_on' => '2027-03-10', 'commitment_renewal_months' => 12], $other);

        // 00:30 on 11 March in Amsterdam is still the evening of 10 March in New York.
        $this->assertSame(1, $this->rollAt('2027-03-10 23:30:00 UTC'));

        $this->assertSame('2028-03-10', $amsterdam->fresh()->commitment_ends_on->format('Y-m-d'));
        $this->assertSame('2027-03-10', $inNewYork->fresh()->commitment_ends_on->format('Y-m-d'));
    }

    public function test_a_commitment_without_a_renewal_length_is_left_alone_and_so_are_ended_ones(): void
    {
        $lapsing = $this->committed(['type' => 'none'], ['commitment_ends_on' => '2027-03-10']);
        $cancelled = $this->committed(['type' => 'none'], ['commitment_ends_on' => '2027-03-10', 'commitment_renewal_months' => 12, 'status' => SubscriptionStatus::Cancelled, 'ends_on' => '2027-06-01']);
        $ended = $this->committed(['type' => 'none'], ['commitment_ends_on' => '2027-03-10', 'commitment_renewal_months' => 12, 'status' => SubscriptionStatus::Ended, 'ends_on' => '2027-02-01']);

        $this->assertSame(0, $this->rollAt('2027-03-12 08:00:00'));

        foreach ([$lapsing, $cancelled, $ended] as $subscription) {
            $this->assertSame('2027-03-10', $subscription->fresh()->commitment_ends_on->format('Y-m-d'));
        }
    }

    public function test_the_command_is_scheduled_and_runs(): void
    {
        $this->committed(['type' => 'none'], ['commitment_ends_on' => '2027-03-10', 'commitment_renewal_months' => 12]);

        $this->travelTo('2027-03-11 12:00:00');
        $this->artisan('subscriptions:roll-commitments')->expectsOutputToContain('Rolled 1 Commitment(s) forward.')->assertSuccessful();

        $this->assertSame('2028-03-10', Subscription::sole()->commitment_ends_on->format('Y-m-d'));
        $this->assertTrue(collect(app(Schedule::class)->events())->contains(fn ($event) => str_contains($event->command, 'subscriptions:roll-commitments')));
    }

    public function test_rolling_needs_no_household_key(): void
    {
        $this->committed(['type' => 'none'], ['commitment_ends_on' => '2027-03-10', 'commitment_renewal_months' => 12]);

        DB::enableQueryLog();
        $this->rollAt('2027-03-11 08:00:00');
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));

        $this->assertStringNotContainsString('data_key', $sql);
        $this->assertStringNotContainsString('commitment_fee', $sql);
    }

    public function test_money_in_these_tests_is_plain_euro(): void
    {
        $this->assertSame('15.00 EUR', Money::ofMinor(1500, 'EUR')->format('en'));
    }
}
