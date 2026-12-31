<?php

namespace App\Actions\Households;

use App\Exceptions\ListItemException;
use App\Models\Category;
use App\Models\Household;
use App\Models\Member;
use App\Models\PaymentMethod;
use App\Models\Tag;
use Illuminate\Support\Facades\DB;

/**
 * The one place a Category, a Payment method or a Tag is made or renamed, so that its name stays unique within its Household.
 *
 * Names are stored protected, so the database cannot enforce this: the Household row is locked and the names are
 * compared in memory (ignoring case and surrounding spaces).
 */
abstract class SaveListItem
{
    /**
     * @return class-string<Category|PaymentMethod|Tag>
     */
    abstract protected function model(): string;

    /**
     * Add an item to the Household.
     *
     * @throws ListItemException when another one already goes by the name
     */
    public function create(Household $household, string $name): Category|PaymentMethod|Tag
    {
        return DB::transaction(function () use ($household, $name) {
            $name = trim($name);

            $household->lockLists();
            $this->ensureNameFree($household, $name);

            return $this->model()::create(['household_id' => $household->getKey(), 'name' => $name]);
        });
    }

    /**
     * Rename an item.
     *
     *
     * @throws ListItemException when another one already goes by the new name
     */
    public function rename(Category|PaymentMethod|Tag $item, string $name): Category|PaymentMethod|Tag
    {
        return DB::transaction(function () use ($item, $name) {
            $name = trim($name);

            $item->household->lockLists();

            // Another change may have deleted it while this one waited for the lock.
            $item = $this->model()::whereKey($item->getKey())->firstOrFail();

            $this->ensureNameFree($item->household, $name, $item);

            $item->update(['name' => $name]);

            return $item;
        });
    }

    /**
     * @throws ListItemException when an item other than the given one already goes by the name
     */
    private function ensureNameFree(Household $household, string $name, Category|PaymentMethod|Tag|null $except = null): void
    {
        $taken = $this->model()::where('household_id', $household->getKey())
            ->when($except, fn ($query) => $query->whereKeyNot($except->getKey()))
            ->get()
            ->first(fn (Category|PaymentMethod|Tag $other) => Member::sameLabel($other->name, $name));

        if ($taken) {
            throw ListItemException::nameTaken($taken->name);
        }
    }
}
