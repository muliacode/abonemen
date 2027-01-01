<?php

namespace Tests\Feature\Calendar;

use App\Enums\DateFormat;
use App\Enums\HouseholdRole;
use App\Enums\HouseholdVisibility;
use App\Enums\SubscriptionStatus;
use App\Enums\TrackingMode;
use App\Enums\Visibility;
use App\Enums\WeekStart;
use App\Models\Payment;
use App\Models\User;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\RendersPages;
use Tests\TestCase;

/**
 * The month calendar as a person meets it: what it shows, the way it moves between months, and who may see what.
 * Which payment falls on which day is tested in PaymentCalendarTest.
 */
class CalendarPageTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase, RendersPages;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->travelTo('2026-06-15 10:00:00', false);
    }

    private function calendar(?User $as = null, array $query = []): Testable
    {
        return Livewire::actingAs($as ?? $this->owner)->withQueryParams($query)->test('pages::calendar', ['current_household' => $this->household]);
    }

    private function html(?User $as = null, string $query = ''): DOMXPath
    {
        return $this->parse($this->actingAs($as ?? $this->owner)->get(route('calendar', $this->household).$query)->assertOk()->getContent());
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function add(string $name, string $start = '2026-01-15', array $attributes = []): void
    {
        $this->subscription(['name' => $name, 'cycle_start_date' => $start, 'next_payment_date' => $start, 'price_minor' => 1599, ...$attributes]);
    }

    public function test_the_month_shows_the_payments_in_the_grid_and_in_the_list(): void
    {
        $this->add('Netflix');

        $this->calendar()
            ->assertSee('June 2026')
            ->assertSeeInOrder(['data-test="calendar-grid"', 'Netflix', 'data-test="calendar-list"', 'Netflix'], false)
            ->assertSee('Payments in June 2026: 15.99 EUR');

        $xpath = $this->html();

        $this->assertSame('Netflix', trim($xpath->query('//*[@data-test="calendar-grid"]//td[@data-date="2026-06-15"]//a')->item(0)->textContent));
        $this->assertSame('Netflix', trim($xpath->query('//*[@data-test="calendar-list"]//tr[@data-test="calendar-list-payment"]//a')->item(0)->textContent));
    }

    public function test_a_month_without_payments_says_so(): void
    {
        $this->add('Netflix');

        $this->calendar(query: ['month' => '2025-12'])->assertSee('No payments in December 2025.')->assertSee('Nothing is paid or due in December 2025.');

        $xpath = $this->html(query: '?month=2025-12');
        $this->assertCount(1, $xpath->query('//*[@data-test="calendar-list"]//table'), 'The list table is there for an empty month too.');
        $this->assertCount(1, $xpath->query('//*[@data-test="calendar-list"]//tr[@data-test="calendar-empty"]'));
    }

    public function test_the_month_is_in_the_address_and_an_invalid_one_is_the_current_month(): void
    {
        $this->add('Netflix');

        $this->calendar(query: ['month' => '2026-08'])->assertSee('August 2026')->assertSet('month', '2026-08');

        foreach (['garbage', '2026-13', '2026-00', '1999-12', '2101-01', '2026-6', ''] as $month) {
            $this->calendar(query: ['month' => $month])->assertSee('June 2026');
        }
    }

    public function test_previous_next_and_today_move_between_months_and_keep_the_address_in_step(): void
    {
        $page = $this->calendar();

        $page->assertSet('month', '')
            ->call('nextMonth')->assertSet('month', '2026-07')->assertSee('July 2026')
            ->call('nextMonth')->call('nextMonth')->call('nextMonth')->call('nextMonth')->call('nextMonth')
            ->assertSet('month', '2026-12')
            ->call('nextMonth')->assertSet('month', '2027-01')->assertSee('January 2027')
            ->call('previousMonth')->assertSet('month', '2026-12')
            ->call('thisMonth')->assertSet('month', '')->assertSee('June 2026')
            ->call('previousMonth')->assertSet('month', '2026-05')
            ->call('nextMonth')->assertSet('month', '', 'Coming back to the current month leaves the address clean.');
    }

    public function test_the_months_that_can_be_asked_for_have_an_end(): void
    {
        $this->calendar(query: ['month' => '2000-01'])->call('previousMonth')->assertSet('month', '2000-01')->assertSee('January 2000');
        $this->calendar(query: ['month' => '2100-12'])->call('nextMonth')->assertSet('month', '2100-12')->assertSee('December 2100');
    }

    public function test_the_month_is_announced_politely_and_the_controls_are_named(): void
    {
        $xpath = $this->html();

        $live = $xpath->query('//*[@aria-live="polite"][.//h2[@data-test="calendar-month"]]');
        $this->assertCount(1, $live);
        $this->assertSame('true', $live->item(0)->getAttribute('aria-atomic'));
        $this->assertSame('June 2026', trim($xpath->query('//h2[@data-test="calendar-month"]')->item(0)->textContent));

        foreach (['calendar-previous' => 'Previous month', 'calendar-today' => 'Today', 'calendar-next' => 'Next month', 'calendar-show-grid' => 'Calendar', 'calendar-show-list' => 'List'] as $test => $name) {
            $this->assertStringContainsString($name, $xpath->query('//button[@data-test="'.$test.'"]')->item(0)->textContent);
        }

        $this->assertSame('true', $xpath->query('//button[@data-test="calendar-show-grid"]')->item(0)->getAttribute('aria-pressed'));
        $this->assertSame('false', $xpath->query('//button[@data-test="calendar-show-list"]')->item(0)->getAttribute('aria-pressed'));
    }

    public function test_the_list_button_shows_the_list_on_every_screen_and_the_grid_stays_out_of_the_way(): void
    {
        $this->add('Netflix');

        $grid = fn (DOMXPath $xpath) => $xpath->query('//*[@data-test="calendar-grid"]')->item(0)->getAttribute('class');
        $list = fn (DOMXPath $xpath) => $xpath->query('//*[@data-test="calendar-list"]')->item(0)->getAttribute('class');

        $default = $this->html();
        $this->assertStringContainsString('lg:block', $grid($default), 'The grid is for screens with room for it.');
        $this->assertStringContainsString('lg:hidden', $list($default), 'The list is what a small screen shows.');

        $asList = $this->html(query: '?view=list');
        $this->assertSame('hidden', $grid($asList), 'Chosen as a list, the grid is hidden everywhere.');
        $this->assertStringNotContainsString('hidden', $list($asList));
        $this->assertSame('true', $asList->query('//button[@data-test="calendar-show-list"]')->item(0)->getAttribute('aria-pressed'));

        // Both are always in the page, whichever is shown.
        $this->assertCount(1, $asList->query('//*[@data-test="calendar-list"]//table'));
        $this->assertCount(1, $default->query('//*[@data-test="calendar-list"]//table'));

        $this->calendar()->call('show', 'list')->assertSet('view', 'list')->call('show', 'calendar')->assertSet('view', 'calendar')->call('show', 'nonsense')->assertSet('view', 'calendar');
    }

    public function test_the_grid_is_a_table_with_named_columns_and_every_day_is_labelled_with_its_date(): void
    {
        $this->add('Netflix');
        $xpath = $this->html();

        $this->assertStringContainsString('Payments in June 2026', $xpath->query('//*[@data-test="calendar-grid"]//caption')->item(0)->textContent);

        $columns = $xpath->query('//*[@data-test="calendar-grid"]//thead//th[@scope="col"]');
        $this->assertCount(7, $columns);
        $this->assertSame(['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'], array_map(fn (DOMElement $th) => trim($th->getElementsByTagName('span')->item(1)->textContent), iterator_to_array($columns)));

        $days = $xpath->query('//*[@data-test="calendar-grid"]//td[@data-test="calendar-day"]');
        $this->assertCount(30, $days);

        $day = $xpath->query('//td[@data-date="2026-06-15"]')->item(0);
        $this->assertSame('15', trim($day->getElementsByTagName('time')->item(0)->getElementsByTagName('span')->item(0)->textContent));
        $this->assertSame('Monday 15 June 2026', trim($day->getElementsByTagName('time')->item(0)->getElementsByTagName('span')->item(1)->textContent));
        $this->assertSame('2026-06-15', $day->getElementsByTagName('time')->item(0)->getAttribute('datetime'));
    }

    public function test_today_is_marked_with_a_word_and_not_by_colour_alone(): void
    {
        $xpath = $this->html();

        $today = $xpath->query('//*[@data-test="calendar-grid"]//td[@aria-current="date"]');

        $this->assertCount(1, $today);
        $this->assertSame('2026-06-15', $today->item(0)->getAttribute('data-date'));
        $this->assertStringContainsString('Today', $today->item(0)->textContent);

        $this->assertCount(0, $this->html(query: '?month=2026-07')->query('//td[@aria-current="date"]'));
    }

    public function test_the_first_day_of_the_week_follows_the_users_setting(): void
    {
        foreach ([[WeekStart::Monday, 'Monday'], [WeekStart::Sunday, 'Sunday'], [WeekStart::Saturday, 'Saturday']] as [$start, $name]) {
            $user = $this->userWith(HouseholdRole::Owner);
            $user->forceFill(['week_starts_on' => $start])->save();

            $xpath = $this->html($user);
            $first = $xpath->query('//*[@data-test="calendar-grid"]//thead//th')->item(0);

            $this->assertSame($name, trim($first->getElementsByTagName('span')->item(1)->textContent));
            $this->assertCount(7, $xpath->query('//*[@data-test="calendar-grid"]//tbody/tr[1]/td'));
        }
    }

    public function test_without_a_choice_the_week_starts_as_the_language_does(): void
    {
        $user = $this->userWith(HouseholdRole::Owner);
        $user->forceFill(['locale' => 'id', 'week_starts_on' => null])->save();

        $first = $this->html($user)->query('//*[@data-test="calendar-grid"]//thead//th')->item(0);

        $this->assertSame('Minggu', trim($first->getElementsByTagName('span')->item(1)->textContent), 'Indonesian weeks start on Sunday.');
    }

    public function test_dates_are_written_in_the_users_date_format_and_language(): void
    {
        $this->add('Netflix');

        $american = $this->userWith(HouseholdRole::Owner);
        $american->forceFill(['date_format' => DateFormat::MonthDayYear])->save();

        $this->calendar($american)->assertSee('Monday June 15')->assertDontSee('Monday 15 June');
        $this->calendar($this->owner)->assertSee('Monday 15 June');

        $dutch = $this->userWith(HouseholdRole::Owner);
        $dutch->forceFill(['locale' => 'nl'])->save();

        $this->calendar($dutch)->assertSee('juni 2026')->assertSee('maandag 15 juni');
    }

    public function test_a_payment_links_to_its_subscription_and_a_day_with_several_has_a_total_per_currency(): void
    {
        $this->add('Netflix');
        $this->add('Music', attributes: ['price_minor' => 500]);
        $this->add('Cloud', attributes: ['price_minor' => 300, 'currency' => 'USD']);
        $netflix = $this->household->subscriptions()->get()->firstWhere('name', 'Netflix');

        $xpath = $this->html();

        $this->assertSame(route('subscriptions.show', [$this->household, $netflix->id]), $xpath->query('//td[@data-date="2026-06-15"]//a[normalize-space()="Netflix"]')->item(0)->getAttribute('href'));
        $this->assertStringContainsString('Total: 20.99 EUR · 3.00 USD', $xpath->query('//td[@data-date="2026-06-15"]//li[@data-test="calendar-day-total"]')->item(0)->textContent);
        $this->assertStringContainsString('Payments in June 2026: 20.99 EUR · 3.00 USD', $xpath->query('//*[@data-test="calendar-total"]')->item(0)->textContent);
        $this->assertCount(1, $xpath->query('//*[@data-test="calendar-list"]//tr[@data-test="calendar-list-day-total"]'));
    }

    public function test_the_time_zone_of_the_household_decides_which_day_and_month_it_is(): void
    {
        $this->add('Netflix', '2026-01-01');

        // Midnight and a half in UTC is already the next morning in Tokyo and still the evening before in Los Angeles.
        $this->household->update(['timezone' => 'Asia/Tokyo']);
        $this->travelTo('2026-05-31 20:30:00', false);

        $this->assertSame('2026-06-01', $this->html()->query('//td[@aria-current="date"]')->item(0)->getAttribute('data-date'), 'It is already June in Tokyo.');
        $this->calendar()->assertSee('June 2026');

        $this->household->update(['timezone' => 'America/Los_Angeles']);
        $this->travelTo('2026-06-01 02:30:00', false);

        $this->assertSame('2026-05-31', $this->html()->query('//td[@aria-current="date"]')->item(0)->getAttribute('data-date'), 'It is still May in Los Angeles.');
        $this->calendar()->assertSee('May 2026');
    }

    public function test_a_viewer_sees_only_what_they_may_and_is_told_so(): void
    {
        $viewer = $this->userWith(HouseholdRole::Viewer);

        $this->add('Open to all', attributes: ['visibility' => Visibility::Everyone]);
        $this->add('Secret', attributes: ['visibility' => Visibility::Restricted]);
        $this->add('Secret trial', attributes: ['visibility' => Visibility::Restricted, 'status' => SubscriptionStatus::Trial, 'trial_ends_on' => '2026-06-20', 'trial_cancel_by' => '2026-06-18', 'trial_converts' => true]);
        $this->add('Secret term', attributes: ['visibility' => Visibility::Restricted, 'commitment_ends_on' => '2026-06-25']);
        $secret = $this->household->subscriptions()->get()->firstWhere('name', 'Secret');
        Payment::factory()->paid(9999)->create(['subscription_id' => $secret->id, 'due_on' => '2026-06-15']);

        $this->calendar($viewer)
            ->assertSee('Open to all')
            ->assertSee('Showing the subscriptions you can see.')
            ->assertDontSee('Secret')
            ->assertDontSee('99.99')
            ->assertSee('Payments in June 2026: 15.99 EUR');

        $this->calendar($viewer)->assertSet('month', '');

        $this->calendar($this->owner)->assertSee('Secret')->assertDontSee('Showing the subscriptions you can see.');
    }

    public function test_a_household_default_of_restricted_hides_what_follows_it_from_a_viewer(): void
    {
        $this->household->update(['default_visibility' => HouseholdVisibility::Hidden]);
        $this->add('Follows the default');

        $this->calendar($this->userWith(HouseholdRole::Viewer))->assertDontSee('Follows the default');
        $this->calendar($this->userWith(HouseholdRole::Editor))->assertSee('Follows the default');
    }

    public function test_a_viewer_sees_what_they_hold_even_when_it_is_restricted(): void
    {
        $viewer = $this->userWith(HouseholdRole::Viewer);
        $this->add('Mine', attributes: ['visibility' => Visibility::Restricted, 'holder_id' => $this->memberOf($viewer)->id]);

        $this->calendar($viewer)->assertSee('Mine');
    }

    public function test_someone_outside_the_household_is_refused_and_a_guest_signs_in(): void
    {
        $this->actingAs(User::factory()->withHousehold()->create())->get(route('calendar', $this->household))->assertForbidden();

        auth()->logout();
        $this->get(route('calendar', $this->household))->assertRedirect(route('login'));
    }

    public function test_stored_payments_show_their_state_in_words_and_the_list_says_the_same(): void
    {
        $this->household->update(['tracking_mode' => TrackingMode::Recorded, 'recorded_since' => '2026-06-01', 'payments_through' => '2026-06-14']);

        foreach ([['Paid one', 10], ['Skipped one', 11], ['Due one', 12]] as [$name, $day]) {
            $this->add($name, '2026-01-'.$day);
        }

        $subs = $this->household->subscriptions()->get()->keyBy('name');
        Payment::factory()->paid(1700)->create(['subscription_id' => $subs['Paid one']->id, 'due_on' => '2026-06-10']);
        Payment::factory()->skipped()->create(['subscription_id' => $subs['Skipped one']->id, 'due_on' => '2026-06-11']);
        Payment::factory()->create(['subscription_id' => $subs['Due one']->id, 'due_on' => '2026-06-12']);

        $xpath = $this->html();

        foreach (['grid' => '//*[@data-test="calendar-grid"]', 'list' => '//*[@data-test="calendar-list"]'] as $where => $root) {
            $this->assertStringContainsString('Paid', $xpath->query($root.'//*[@data-test="calendar-status"]')->item(0)->textContent, $where);
            $this->assertStringContainsString('Skipped', $xpath->query($root.'//*[@data-test="calendar-status"]')->item(1)->textContent, $where);
            $this->assertStringContainsString('Overdue', $xpath->query($root.'//*[@data-test="calendar-status"]')->item(2)->textContent, $where);
        }

        $this->assertStringContainsString('17.00 EUR', $xpath->query('//td[@data-date="2026-06-10"]')->item(0)->textContent, 'What was really charged, not the price.');
        $this->assertStringContainsString('Payments you have confirmed show as paid or skipped.', $xpath->query('//*[@data-test="calendar-summary"]')->item(0)->textContent);
    }

    public function test_a_trial_and_a_minimum_term_are_quiet_notes_in_words(): void
    {
        $this->add('Streamer', attributes: ['status' => SubscriptionStatus::Trial, 'trial_ends_on' => '2026-06-20', 'trial_cancel_by' => '2026-06-18', 'trial_converts' => true, 'cycle_start_date' => '2026-06-20', 'next_payment_date' => '2026-06-20']);
        $this->add('Gym', attributes: ['commitment_ends_on' => '2026-06-25']);

        $xpath = $this->html();

        $this->assertStringContainsString('Streamer: Last day to cancel the trial', $this->collapse($xpath->query('//td[@data-date="2026-06-18"]')->item(0)->textContent));
        $this->assertStringContainsString('Streamer: Trial starts billing, 15.99 EUR', $this->collapse($xpath->query('//td[@data-date="2026-06-20"]')->item(0)->textContent));
        $this->assertStringContainsString('Gym: Minimum term ends: last day to cancel', $this->collapse($xpath->query('//td[@data-date="2026-06-25"]')->item(0)->textContent));
        $this->assertCount(3, $xpath->query('//*[@data-test="calendar-list"]//tr[@data-test="calendar-list-marker"]'));

        $this->assertStringContainsString('Payments in June 2026: 15.99 EUR', $xpath->query('//*[@data-test="calendar-total"]')->item(0)->textContent, 'Notes are never part of a total: only the Gym is charged.');
    }

    public function test_one_more_subscription_is_no_more_queries(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->owner)->get(route('calendar', $this->household))->assertOk();

            return count(DB::getQueryLog());
        };

        $this->add('One');
        $count(); // The first request of a process also warms the permission cache.
        $few = $count();

        foreach (range(1, 12) as $i) {
            $this->add('Subscription '.$i, attributes: ['cycle_unit' => 'week']);
        }
        Payment::factory()->create(['subscription_id' => $this->household->subscriptions()->first()->id, 'due_on' => '2026-06-15']);

        $this->assertSame($few, $count(), 'Queries do not grow with the number of Subscriptions and Payments.');
    }

    public function test_the_calendar_is_linked_from_the_menu_and_the_dashboard(): void
    {
        $this->add('Netflix', '2026-06-20');

        $this->actingAs($this->owner)->get(route('dashboard', $this->household))
            ->assertOk()
            ->assertSee('data-test="calendar-link"', false)
            ->assertSee('data-test="dashboard-calendar-link"', false)
            ->assertSee(route('calendar', $this->household));
    }

    private function collapse(string $text): string
    {
        return trim(preg_replace('/\s+/', ' ', $text));
    }
}
