<?php

namespace App\Export;

use App\Models\Budget;

/**
 * The Budgets the requester may see: all of them for an Owner or an Editor, and only the Budget set for their own Member for
 * anyone else (Budget::scopeVisibleTo), so that an export shows no more than the Budgets page does. The whole-Household
 * export is the Owner's, who sees every Budget anyway.
 */
final class BudgetsPart implements ExportPart
{
    public function name(): string
    {
        return 'budgets';
    }

    public function columns(): array
    {
        return ['id', 'scope', 'category_id', 'member_id', 'amount', 'amount_minor', 'currency'];
    }

    public function rows(ExportContext $context): iterable
    {
        $currency = $context->household->main_currency;

        $budgets = Budget::query()->visibleTo($context->requester, $context->household)->orderBy('id')->lazyById(200);

        foreach ($budgets as $budget) {
            yield [
                'id' => $budget->id,
                'scope' => $budget->scope->value,
                'category_id' => $budget->category_id,
                'member_id' => $budget->member_id,
                'amount' => Amount::decimal($budget->amount_minor, $currency),
                'amount_minor' => $budget->amount_minor,
                'currency' => $currency,
            ];
        }
    }
}
