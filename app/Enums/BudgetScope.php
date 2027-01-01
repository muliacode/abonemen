<?php

namespace App\Enums;

/**
 * What a Budget is for: the whole Household, one Category, or one Member (the Subscriptions they hold).
 */
enum BudgetScope: string
{
    case Household = 'household';
    case Category = 'category';
    case Member = 'member';
}
