<?php

namespace Tests\Feature\Households;

use App\Actions\Households\CreateHousehold;
use App\Actions\Households\SeedCategories;
use App\Models\Category;
use App\Models\Household;
use App\Models\User;
use App\Support\DefaultCategories;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A new Household starts with Categories in its creator's language, which are then plain Household text.
 */
class SeededCategoriesTest extends TestCase
{
    use RefreshDatabase;

    private function names(Household $household): array
    {
        return $household->categories()->get()->map->name->sort()->values()->all();
    }

    public function test_a_new_household_is_seeded_in_the_language_of_its_creator(): void
    {
        $creator = User::factory()->create(['locale' => 'nl']);

        $household = app(CreateHousehold::class)->handle($creator, 'Thuis', 'EUR', 'Europe/Amsterdam');

        $this->assertContains('Muziek', $this->names($household));
        $this->assertContains('Verzekeringen', $this->names($household));
        $this->assertNotContains('Music', $this->names($household));
    }

    public function test_creating_a_household_from_the_screen_seeds_it_in_the_creators_language(): void
    {
        $creator = User::factory()->withHousehold()->create(['locale' => 'fr']);

        Livewire::actingAs($creator)->test('create-household-modal')
            ->set('name', 'Maison')
            ->set('mainCurrency', 'EUR')
            ->set('timezone', 'Europe/Paris')
            ->call('createHousehold')
            ->assertHasNoErrors();

        $household = Household::all()->first(fn (Household $household) => $household->name === 'Maison');

        $this->assertContains('Musique', $this->names($household));
        $this->assertContains('Sans catégorie', $this->names($household));
    }

    public function test_a_creator_without_a_chosen_language_gets_the_current_language(): void
    {
        $creator = User::factory()->create(['locale' => null]);

        app()->setLocale('de');

        $household = app(CreateHousehold::class)->handle($creator, 'Zuhause', 'EUR', 'Europe/Berlin');

        $this->assertContains('Musik', $this->names($household));
    }

    public function test_the_seed_is_the_same_set_in_every_language(): void
    {
        foreach (['en', 'nl', 'id', 'fr', 'de'] as $code) {
            $household = Household::factory()->create();

            app(SeedCategories::class)->handle($household, $code);

            $this->assertCount(count(DefaultCategories::names('en')) + 1, $household->categories, "Language {$code}.");
            $this->assertCount(count(DefaultCategories::names('en')) + 1, array_unique($this->names($household)), "Language {$code} names every Category differently.");
        }
    }

    public function test_one_seeded_category_is_the_fallback_whatever_language_it_is_named_in(): void
    {
        $household = Household::factory()->create();

        app(SeedCategories::class)->handle($household, 'fr');

        $fallback = $household->categories()->where('is_fallback', true)->sole();

        $this->assertSame('Sans catégorie', $fallback->name);
        $this->assertSame($fallback->id, $household->fallbackCategory()->id);
    }

    public function test_the_seeded_names_are_never_translated_again(): void
    {
        $household = Household::factory()->create();

        app(SeedCategories::class)->handle($household, 'nl');

        app()->setLocale('de');

        $this->assertContains('Muziek', $this->names($household->fresh()));
        $this->assertSame('Zonder categorie', $household->fresh()->fallbackCategory()->name);
    }

    public function test_an_unknown_language_is_seeded_in_english(): void
    {
        $household = Household::factory()->create();

        app(SeedCategories::class)->handle($household, 'xx');

        $this->assertContains('Streaming', $this->names($household));
        $this->assertContains('Uncategorised', $this->names($household));
    }

    public function test_a_household_from_before_categories_gets_its_fallback_when_it_is_first_needed(): void
    {
        $household = Household::factory()->create();

        $this->assertSame(0, Category::count());

        $first = $household->fallbackCategory();
        $again = $household->fallbackCategory();

        $this->assertTrue($first->is_fallback);
        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, $household->categories()->count());
    }

    public function test_a_household_never_shares_categories_with_another(): void
    {
        $first = Household::factory()->create();
        $second = Household::factory()->create();

        app(SeedCategories::class)->handle($first, 'en');
        app(SeedCategories::class)->handle($second, 'en');

        $this->assertSame(0, $first->categories()->whereIn('id', $second->categories()->pluck('id'))->count());
    }
}
