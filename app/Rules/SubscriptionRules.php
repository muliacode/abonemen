<?php

namespace App\Rules;

use App\Enums\CycleUnit;
use App\Models\Household;
use App\ValueObjects\Money;
use Closure;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class SubscriptionRules
{
    /**
     * The most one payment can cost, in minor units: far beyond any real Subscription, but small enough to add up safely.
     */
    private const MAX_MINOR = 99_999_999_999;

    /**
     * @return array<int, mixed>
     */
    public static function name(): array
    {
        return ['required', 'string', 'max:255'];
    }

    /**
     * The price of one payment, typed with a point or a comma ("9.99" or "9,99"), in the currency chosen next to it.
     *
     * @return array<int, mixed>
     */
    public static function price(string $currency): array
    {
        return [
            'required',
            'string',
            function (string $attribute, mixed $value, Closure $fail) use ($currency) {
                try {
                    self::money((string) $value, $currency);
                } catch (InvalidArgumentException) {
                    $fail(__('Enter the price as a number, such as 9.99, with no more decimals than the currency has.'));
                }
            },
        ];
    }

    /**
     * Read a typed price into money. Spaces are ignored and a comma is a decimal point; anything else is refused.
     *
     * @throws InvalidArgumentException when it is not a plain amount in that currency
     */
    public static function money(string $amount, string $currency): Money
    {
        $amount = str_replace(',', '.', preg_replace('/\s+/u', '', $amount) ?? '');

        $money = Money::parse($amount, $currency);

        if ($money->minor > self::MAX_MINOR) {
            throw new InvalidArgumentException('That is more than one payment can cost.');
        }

        return $money;
    }

    /**
     * @return array<int, mixed>
     */
    public static function currency(): array
    {
        return HouseholdSettingRules::mainCurrency();
    }

    /**
     * @return array<int, mixed>
     */
    public static function cycleCount(): array
    {
        return ['required', 'integer', 'min:1', 'max:365'];
    }

    /**
     * @return array<int, mixed>
     */
    public static function cycleUnit(): array
    {
        return ['required', Rule::enum(CycleUnit::class)];
    }

    /**
     * @return array<int, mixed>
     */
    public static function nextPaymentDate(): array
    {
        return ['required', 'date_format:Y-m-d', 'after:1999-12-31', 'before:2100-01-01'];
    }

    /**
     * The day a Price change starts: any day, in the past or in the future.
     *
     * @return array<int, mixed>
     */
    public static function priceChangeDate(): array
    {
        return ['required', 'date_format:Y-m-d', 'after:1999-12-31', 'before:2100-01-01'];
    }

    /**
     * @return array<int, mixed>
     */
    public static function holder(Household $household): array
    {
        return ['required', 'integer', Rule::exists('members', 'id')->where('household_id', $household->getKey())];
    }

    /**
     * @return array<int, mixed>
     */
    public static function category(Household $household): array
    {
        return ['nullable', 'integer', Rule::exists('categories', 'id')->where('household_id', $household->getKey())];
    }

    /**
     * @return array<int, mixed>
     */
    public static function paymentMethod(Household $household): array
    {
        return ['nullable', 'integer', Rule::exists('payment_methods', 'id')->where('household_id', $household->getKey())];
    }

    /**
     * @return array<int, mixed>
     */
    public static function notes(): array
    {
        return ['nullable', 'string', 'max:5000'];
    }

    /**
     * A web address, only http or https: the link is shown to the whole Household and opened by whoever clicks it.
     *
     * @return array<int, mixed>
     */
    public static function url(): array
    {
        return ['nullable', 'string', 'max:2048', 'url:http,https'];
    }
}
