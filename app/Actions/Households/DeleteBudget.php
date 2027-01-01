<?php

namespace App\Actions\Households;

use App\Models\Budget;
use Illuminate\Support\Facades\DB;

class DeleteBudget
{
    /**
     * Delete a Budget. Nothing else changes: the Subscriptions it was compared with are untouched.
     */
    public function handle(Budget $budget): void
    {
        DB::transaction(function () use ($budget) {
            $budget->household->lockLists();

            Budget::whereKey($budget->getKey())->delete();
        });
    }
}
