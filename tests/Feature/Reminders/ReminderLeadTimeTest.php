<?php

namespace Tests\Feature\Reminders;

use App\Enums\HouseholdRole;
use App\Enums\SubscriptionStatus;
use App\Models\Household;
use App\Models\User;
use App\Support\NeedsAction;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * How many days before an event Reminders go out: 3 unless the Owner chose otherwise, changed on the Household settings
 * page by an Owner and nobody else. "Needs your attention" reads the same number.
 */
class ReminderLeadTimeTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
    }

    private function settings(?User $as = null)
    {
        return Livewire::actingAs($as ?? $this->owner)->test('pages::households.edit', ['household' => $this->household->fresh()]);
    }

    public function test_a_household_that_never_chose_is_reminded_three_days_ahead(): void
    {
        $this->assertNull($this->household->fresh()->reminder_lead_days);
        $this->assertSame(3, $this->household->reminderLeadDays());
    }

    public function test_the_default_follows_the_platform_setting_until_the_owner_chooses(): void
    {
        config(['abonemen.reminder_lead_days' => 5]);

        $this->assertSame(5, $this->household->reminderLeadDays());

        $this->household->update(['reminder_lead_days' => 2]);

        $this->assertSame(2, $this->household->reminderLeadDays());
    }

    public function test_the_settings_page_asks_it_in_plain_words_and_starts_on_the_current_value(): void
    {
        $this->settings()
            ->assertSee('Remind me X days before')
            ->assertSet('reminderLeadDays', 3);
    }

    public function test_an_owner_can_change_it(): void
    {
        $this->settings()->set('reminderLeadDays', 7)->call('updateHousehold')->assertHasNoErrors();

        $this->assertSame(7, $this->household->fresh()->reminderLeadDays());
    }

    public function test_saving_without_touching_the_lead_time_keeps_following_the_platform_default(): void
    {
        $this->settings()->set('name', 'Renamed')->call('updateHousehold')->assertHasNoErrors();

        $this->assertNull($this->household->fresh()->reminder_lead_days);

        config(['abonemen.reminder_lead_days' => 5]);
        $this->assertSame(5, $this->household->fresh()->reminderLeadDays());
    }

    public function test_the_page_shows_what_was_saved_the_next_time(): void
    {
        $this->settings()->set('reminderLeadDays', '10')->call('updateHousehold');

        $this->settings()->assertSet('reminderLeadDays', 10);
    }

    public function test_it_must_be_a_whole_number_between_one_and_thirty(): void
    {
        foreach (['', '0', '-1', '31', '2.5', 'soon'] as $value) {
            $this->settings()->set('reminderLeadDays', $value)->call('updateHousehold')->assertHasErrors(['reminderLeadDays']);
        }

        foreach (['1', '30'] as $value) {
            $this->settings()->set('reminderLeadDays', $value)->call('updateHousehold')->assertHasNoErrors();
        }

        $this->assertSame(30, $this->household->fresh()->reminderLeadDays());
    }

    public function test_an_editor_and_a_viewer_cannot_change_it(): void
    {
        foreach ([HouseholdRole::Editor, HouseholdRole::Viewer] as $role) {
            $user = $this->userWith($role);

            $this->settings($user)->set('reminderLeadDays', 9)->call('updateHousehold')->assertForbidden();
        }

        $this->assertNull($this->household->fresh()->reminder_lead_days);
    }

    public function test_someone_who_cannot_change_it_sees_the_value_read_only(): void
    {
        $viewer = $this->userWith(HouseholdRole::Viewer);
        $this->household->update(['reminder_lead_days' => 6]);

        $this->actingAs($viewer)
            ->get(route('households.edit', $this->household))
            ->assertOk()
            ->assertSee('Remind me X days before')
            ->assertDontSeeHtml('data-test="household-reminder-lead-days-input"');
    }

    public function test_the_needs_your_attention_list_reads_the_same_number(): void
    {
        $today = CarbonImmutable::parse('2027-03-10');
        $subscription = $this->subscription(['status' => SubscriptionStatus::Paused, 'resume_on' => '2027-03-16']);

        $this->assertSame([], (new NeedsAction)->forUser($this->owner, $this->household, $today));

        $this->household->update(['reminder_lead_days' => 7]);

        $this->assertCount(1, (new NeedsAction)->forUser($this->owner, $this->household->fresh(), $today));
        $this->assertSame($subscription->id, (new NeedsAction)->forUser($this->owner, $this->household->fresh(), $today)[0]->subscription->id);
    }

    public function test_another_household_keeps_its_own_number(): void
    {
        $other = Household::factory()->create();
        $this->household->update(['reminder_lead_days' => 12]);

        $this->assertSame(3, $other->reminderLeadDays());
    }
}
