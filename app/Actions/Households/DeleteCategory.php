<?php

namespace App\Actions\Households;

use App\Exceptions\ListItemException;
use App\Models\Category;
use Illuminate\Support\Facades\DB;

class DeleteCategory
{
    /**
     * Delete a Category. Its Subscriptions move to the Household's fallback Category (Uncategorised, unless renamed),
     * so none is ever left without one (ADR 0009). The move comes first, in the same transaction: category_id on a
     * Subscription neither cascades nor is set to null.
     *
     * @throws ListItemException when it is the fallback Category itself
     */
    public function handle(Category $category): void
    {
        DB::transaction(function () use ($category) {
            $category->household->lockLists();

            // Another change may have deleted or promoted it while this one waited for the lock.
            $category = Category::whereKey($category->getKey())->first();

            if ($category === null) {
                return;
            }

            if ($category->is_fallback) {
                throw ListItemException::fallback();
            }

            $category->household->subscriptions()->where('category_id', $category->getKey())
                ->update(['category_id' => $category->household->fallbackCategory()->getKey()]);

            $category->delete();
        });
    }
}
