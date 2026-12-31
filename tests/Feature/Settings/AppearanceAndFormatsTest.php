<?php

namespace Tests\Feature\Settings;

use App\Enums\DateFormat;
use App\Enums\NumberFormat;
use App\Enums\Theme;
use App\Enums\TimeFormat;
use App\Enums\WeekStart;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A User chooses how the app looks and how numbers and dates read, in one section of their settings.
 */
class AppearanceAndFormatsTest extends TestCase
{
    use RefreshDatabase;

    private function page(User $user)
    {
        return Livewire::actingAs($user)->test('pages::settings.appearance');
    }

    public function test_the_section_is_named_appearance_and_formats_and_has_one_heading_each_for_look_and_formats(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('appearance.edit'))
            ->assertOk()
            ->assertSeeText('Appearance and formats')
            ->assertSeeText('Theme')
            ->assertSeeText('Follow my device')
            ->assertSeeText('Number format')
            ->assertSeeText('Date format')
            ->assertSeeText('First day of the week')
            ->assertSeeText('Time format');
    }

    public function test_nothing_chosen_shows_the_users_languages_habits_and_follows_the_device(): void
    {
        $user = User::factory()->create(['locale' => 'nl']);

        $this->page($user)
            ->assertSet('theme', 'system')
            ->assertSet('numberFormat', '')
            ->assertSet('dateFormat', '')
            ->assertSet('weekStart', '')
            ->assertSet('timeFormat', '')
            ->assertSeeText('1.234,56 EUR')
            ->assertSeeText('31 januari 2027');
    }

    public function test_the_preview_line_follows_the_choices_before_they_are_saved(): void
    {
        $user = User::factory()->create(['locale' => 'en']);

        $this->page($user)
            ->assertSeeText('1,234.56 EUR, 31 January 2027')
            ->set('numberFormat', NumberFormat::PointThenComma->value)
            ->set('dateFormat', DateFormat::YearMonthDay->value)
            ->assertSeeText('1.234,56 EUR, 2027-01-31');

        $this->assertNull($user->fresh()->number_format, 'A change is only kept when it is saved.');
    }

    public function test_the_choices_are_saved_for_this_user_only(): void
    {
        $user = User::factory()->create(['locale' => 'en']);
        $other = User::factory()->create(['locale' => 'en']);

        $this->page($user)
            ->set('theme', 'dark')
            ->set('numberFormat', 'space-comma')
            ->set('dateFormat', 'mdy-numeric')
            ->set('weekStart', 'sunday')
            ->set('timeFormat', '24h')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSeeText('Saved.');

        $user = $user->fresh();
        $this->assertSame(Theme::Dark, $user->theme);
        $this->assertSame(NumberFormat::SpaceThenComma, $user->number_format);
        $this->assertSame(DateFormat::NumericMonthDayYear, $user->date_format);
        $this->assertSame(WeekStart::Sunday, $user->week_starts_on);
        $this->assertSame(TimeFormat::TwentyFourHour, $user->time_format);

        $other = $other->fresh();
        $this->assertNull($other->theme);
        $this->assertNull($other->number_format);
        $this->assertNull($other->date_format);
    }

    public function test_going_back_to_the_languages_habits_clears_the_choice(): void
    {
        $user = User::factory()->create(['number_format' => 'comma-point', 'date_format' => 'ymd', 'theme' => 'dark', 'week_starts_on' => 'sunday', 'time_format' => '12h']);

        $this->page($user)
            ->assertSet('numberFormat', 'comma-point')
            ->set('theme', 'system')
            ->set('numberFormat', '')
            ->set('dateFormat', '')
            ->set('weekStart', '')
            ->set('timeFormat', '')
            ->call('save')
            ->assertHasNoErrors();

        $user = $user->fresh();
        $this->assertNull($user->number_format);
        $this->assertNull($user->date_format);
        $this->assertNull($user->week_starts_on);
        $this->assertNull($user->time_format);
        $this->assertSame(Theme::System, $user->theme);
    }

    public function test_a_choice_the_app_does_not_offer_is_refused(): void
    {
        $user = User::factory()->create();

        $this->page($user)
            ->set('theme', 'neon')
            ->set('numberFormat', '1 234.56')
            ->set('dateFormat', 'Y-m-d')
            ->set('weekStart', 'friday')
            ->set('timeFormat', '36h')
            ->call('save')
            ->assertHasErrors(['theme', 'numberFormat', 'dateFormat', 'weekStart', 'timeFormat']);

        $this->assertNull($user->fresh()->theme);
    }

    public function test_a_stored_value_the_app_no_longer_knows_never_locks_the_user_out(): void
    {
        $user = User::factory()->create();

        DB::table('users')->where('id', $user->id)->update(['theme' => 'neon', 'number_format' => 'x', 'date_format' => 'x', 'week_starts_on' => 'x', 'time_format' => 'x']);

        $this->actingAs($user->fresh())->get(route('appearance.edit'))->assertOk()->assertSeeText('1,234.56 EUR, 31 January 2027');
        $this->get(route('households.index'))->assertOk();
    }

    public function test_a_guest_cannot_open_the_section(): void
    {
        $this->get(route('appearance.edit'))->assertRedirect(route('login'));
    }

    public function test_a_dark_user_gets_the_dark_theme_in_the_first_response(): void
    {
        $html = $this->actingAs(User::factory()->create(['theme' => 'dark']))->get(route('households.index'))->getContent();

        $this->assertMatchesRegularExpression('/<html[^>]*class="dark"/', $html);
        $this->assertMatchesRegularExpression('/<html[^>]*data-theme="dark"/', $html);
        $this->assertStringContainsString("localStorage.setItem('flux.appearance', 'dark')", $html);
    }

    public function test_a_light_user_gets_no_dark_class_and_the_light_theme_is_kept_on_their_device(): void
    {
        $html = $this->actingAs(User::factory()->create(['theme' => 'light']))->get(route('households.index'))->getContent();

        $this->assertDoesNotMatchRegularExpression('/<html[^>]*class="[^"]*dark/', $html);
        $this->assertMatchesRegularExpression('/<html[^>]*data-theme="light"/', $html);
        $this->assertStringContainsString("localStorage.setItem('flux.appearance', 'light')", $html);
    }

    public function test_a_user_who_follows_their_device_leaves_it_to_the_device(): void
    {
        foreach ([null, 'system'] as $theme) {
            $html = $this->actingAs(User::factory()->create(['theme' => $theme]))->get(route('households.index'))->getContent();

            $this->assertDoesNotMatchRegularExpression('/<html[^>]*class="[^"]*dark/', $html);
            $this->assertMatchesRegularExpression('/<html[^>]*data-theme="system"/', $html);
            $this->assertStringContainsString("localStorage.removeItem('flux.appearance')", $html);
        }
    }

    public function test_the_theme_is_decided_before_the_page_is_painted(): void
    {
        $html = $this->actingAs(User::factory()->create(['theme' => 'dark']))->get(route('households.index'))->getContent();

        $ours = strpos($html, 'Storage is blocked');
        $flux = strpos($html, 'window.Flux.applyAppearance(');

        $this->assertNotFalse($ours);
        $this->assertLessThan(strpos($html, '</head>'), $ours, 'The script belongs in the head so it runs before the first paint.');
        $this->assertLessThan($flux, $ours, 'It must run before Flux reads the stored theme of the browser.');
    }

    public function test_a_guest_page_keeps_the_devices_own_choice(): void
    {
        $html = $this->get(route('login'))->getContent();

        $this->assertDoesNotMatchRegularExpression('/<html[^>]*class="[^"]*dark/', $html);
        $this->assertStringNotContainsString('Storage is blocked', $html, 'Only a signed-in User gets the script that keeps the browser equal to their saved theme.');
    }
}
