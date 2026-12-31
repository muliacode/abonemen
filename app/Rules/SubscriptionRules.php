<?php

namespace App\Rules;

use App\Enums\CycleUnit;
use App\Models\Household;
use App\ValueObjects\EarlyCancellationFee;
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
     * The day a free trial ends: after today in the Household's calendar, because a trial that is already over is just a
     * Subscription. A day the Trial already has is always fine, so that a Trial whose last day has come, and that the
     * hourly command has not moved yet, can still be saved. While a late cancellation waits for it, it must also stay
     * before the day that cancellation ends on.
     *
     * @return array<int, mixed>
     */
    public static function trialEnd(string $today, ?string $cancellationEndsOn = null, ?string $current = null): array
    {
        return [
            'bail',
            'required',
            'date_format:Y-m-d',
            'before:2100-01-01',
            function (string $attribute, mixed $value, Closure $fail) use ($today, $cancellationEndsOn, $current) {
                if ($value <= $today && $value !== $current) {
                    $fail(__('Choose a day after today. If the free period is over, add it as a normal Subscription.'));
                } elseif ($cancellationEndsOn !== null && $value >= $cancellationEndsOn) {
                    $fail(__('Choose a day before :date, when its cancellation ends it. To go further, undo the cancellation first.', ['date' => $cancellationEndsOn]));
                }
            },
        ];
    }

    /**
     * The last day to cancel a trial without being charged: any day, but not after the trial ends.
     *
     * @return array<int, mixed>
     */
    public static function trialCancelBy(string $trialEnd): array
    {
        return [
            'bail',
            'required',
            'date_format:Y-m-d',
            'after:1999-12-31',
            function (string $attribute, mixed $value, Closure $fail) use ($trialEnd) {
                if ($value > $trialEnd) {
                    $fail(__('The last day to cancel cannot be after the day the free period ends.'));
                }
            },
        ];
    }

    /**
     * What a trial does when it ends: starts billing, or just stops.
     *
     * @return array<int, mixed>
     */
    public static function trialOutcome(): array
    {
        return ['required', Rule::in(['converts', 'stops'])];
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
     * The day a minimum term ends. It is needed as soon as something else about the term is given.
     *
     * @return array<int, mixed>
     */
    public static function commitmentEnd(bool $needed): array
    {
        return [Rule::requiredIf($needed), 'nullable', 'date_format:Y-m-d', 'after:1999-12-31', 'before:2100-01-01'];
    }

    /**
     * For how many months a minimum term rolls over when it ends. Optional.
     *
     * @return array<int, mixed>
     */
    public static function commitmentRenewalMonths(): array
    {
        return ['nullable', 'integer', 'min:1', 'max:120'];
    }

    /**
     * @return array<int, mixed>
     */
    public static function feeKind(): array
    {
        return ['required', Rule::in(['none', 'fixed', 'share'])];
    }

    /**
     * What a fixed early-cancellation fee costs, typed like a price, in the Subscription's currency.
     *
     * @return array<int, mixed>
     */
    public static function feeAmount(string $currency): array
    {
        return [
            'required',
            'string',
            function (string $attribute, mixed $value, Closure $fail) use ($currency) {
                try {
                    self::money((string) $value, $currency);
                } catch (InvalidArgumentException) {
                    $fail(__('Enter the fee as a number, such as 45.00, with no more decimals than the currency has.'));
                }
            },
        ];
    }

    /**
     * The share of the remaining payments, from 0.01 to 100 percent, typed with a point or a comma.
     *
     * @return array<int, mixed>
     */
    public static function feeShare(): array
    {
        return [
            'required',
            'string',
            function (string $attribute, mixed $value, Closure $fail) {
                try {
                    $fee = self::share((string) $value);
                } catch (InvalidArgumentException) {
                    $fail(__('Enter a share between 1 and 100 percent, such as 50.'));

                    return;
                }

                if ($fee->kind() === 'none') {
                    $fail(__('Enter a share between 1 and 100 percent, such as 50.'));
                }
            },
        ];
    }

    /**
     * Read a typed share of the remaining payments ("50", "12,5") into a fee. Spaces and a percent sign are ignored.
     *
     * @throws InvalidArgumentException when it is not a percentage from 0 to 100 with at most two decimals
     */
    public static function share(string $percent): EarlyCancellationFee
    {
        return EarlyCancellationFee::percentageOfRemainingPayments(str_replace(',', '.', rtrim(preg_replace('/\s+/u', '', $percent) ?? '', '%')));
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
