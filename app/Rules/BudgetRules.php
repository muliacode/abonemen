<?php

namespace App\Rules;

use App\ValueObjects\Money;
use Closure;
use InvalidArgumentException;

class BudgetRules
{
    /**
     * A Budget's monthly amount, typed with a point or a comma ("100" or "99,50"), in the Household's main currency.
     *
     * @return array<int, mixed>
     */
    public static function amount(string $currency): array
    {
        return [
            'required',
            'string',
            function (string $attribute, mixed $value, Closure $fail) use ($currency) {
                try {
                    $money = self::money((string) $value, $currency);
                } catch (InvalidArgumentException) {
                    $fail(__('Enter the amount as a number, such as 100 or 99.50, with no more decimals than :currency has.', ['currency' => $currency]));

                    return;
                }

                if ($money->minor < 1) {
                    $fail(__('Enter an amount above zero.'));
                }
            },
        ];
    }

    /**
     * Read a typed amount into money. Spaces are ignored and a comma is a decimal point; anything else is refused.
     *
     * @throws InvalidArgumentException when it is not a plain amount in that currency
     */
    public static function money(string $amount, string $currency): Money
    {
        return SubscriptionRules::money($amount, $currency);
    }
}
