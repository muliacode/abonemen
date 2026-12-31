<?php

namespace App\Actions\Households;

use App\Models\Category;
use App\Models\Household;
use App\Support\DefaultCategories;
use Illuminate\Support\Facades\DB;

class SeedCategories
{
    /**
     * Give a new Household its starting Categories, named in the given language, including the one Subscriptions fall
     * back to.
     *
     * From here on the names are the Household's own text: they are stored as typed and never translated again.
     */
    public function handle(Household $household, string $locale): void
    {
        DB::transaction(function () use ($household, $locale) {
            $this->fallback($household, $locale);

            foreach (DefaultCategories::names($locale) as $name) {
                $household->categories()->create(['name' => $name]);
            }
        });
    }

    /**
     * Make the Category Subscriptions fall back to, unless the Household already has one.
     */
    public function fallback(Household $household, ?string $locale = null): Category
    {
        return DB::transaction(function () use ($household, $locale) {
            $household->lockLists();

            $existing = $household->categories()->where('is_fallback', true)->first();

            if ($existing) {
                return $existing;
            }

            $category = $household->categories()->make(['name' => DefaultCategories::fallback($locale ?? app()->getLocale())]);
            $category->is_fallback = true;
            $category->save();

            return $category;
        });
    }
}
