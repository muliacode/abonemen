<?php

namespace App\Support;

use App\Enums\Locale;

/**
 * The Categories a new Household starts with, in the language of the person who creates it.
 *
 * They are only a starting point: once seeded they are the Household's own text and are never translated again.
 */
final class DefaultCategories
{
    /**
     * Get the Category names to seed, in the order they are made.
     *
     * @return list<string>
     */
    public static function names(string $locale): array
    {
        $locale = self::language($locale);

        return [
            __('Streaming', [], $locale),
            __('Music', [], $locale),
            __('Games', [], $locale),
            __('Software and apps', [], $locale),
            __('Cloud storage', [], $locale),
            __('News and magazines', [], $locale),
            __('Phone and internet', [], $locale),
            __('Insurance', [], $locale),
            __('Health and fitness', [], $locale),
            __('Education', [], $locale),
            __('Shopping and delivery', [], $locale),
        ];
    }

    /**
     * Get the name of the Category Subscriptions fall back to.
     */
    public static function fallback(string $locale): string
    {
        return __('Uncategorised', [], self::language($locale));
    }

    /**
     * A language the app is not available in is read as English, which is where every text starts.
     */
    private static function language(string $locale): string
    {
        return in_array($locale, Locale::codes(), true) ? $locale : Locale::English->value;
    }
}
