<?php

namespace App\Rules;

use App\Enums\HouseholdVisibility;
use App\Enums\TrackingMode;
use Illuminate\Validation\Rule;
use Symfony\Component\Intl\Currencies;

class HouseholdSettingRules
{
    /**
     * The most days ahead an Owner can ask to be told: a month.
     */
    public const MAX_REMINDER_LEAD_DAYS = 30;

    /**
     * Get the validation rules for a household's name.
     *
     * @return array<int, mixed>
     */
    public static function name(): array
    {
        return ['required', 'string', 'max:255'];
    }

    /**
     * Get the validation rules for a household's main currency, an ISO 4217 code.
     *
     * @return array<int, mixed>
     */
    public static function mainCurrency(): array
    {
        return ['required', 'string', Rule::in(array_keys(Currencies::getNames()))];
    }

    /**
     * Get the validation rules for a household's time zone.
     *
     * @return array<int, mixed>
     */
    public static function timezone(): array
    {
        return ['required', 'string', 'timezone:all'];
    }

    /**
     * Get the validation rules for how many days before an event Reminders go out.
     *
     * @return array<int, mixed>
     */
    public static function reminderLeadDays(): array
    {
        return ['required', 'integer', 'min:1', 'max:'.self::MAX_REMINDER_LEAD_DAYS];
    }

    /**
     * Get the validation rules for how the Household tracks payments.
     *
     * @return array<int, mixed>
     */
    public static function trackingMode(): array
    {
        return ['required', Rule::enum(TrackingMode::class)];
    }

    /**
     * Get the validation rules for what Subscriptions that follow the Household's default get: who may see them.
     *
     * @return array<int, mixed>
     */
    public static function defaultVisibility(): array
    {
        return ['required', Rule::enum(HouseholdVisibility::class)];
    }
}
