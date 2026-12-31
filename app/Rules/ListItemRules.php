<?php

namespace App\Rules;

use Closure;

class ListItemRules
{
    /**
     * Get the validation rules for the name of a Category.
     *
     * @return array<int, mixed>
     */
    public static function categoryName(): array
    {
        return ['required', 'string', 'max:100'];
    }

    /**
     * Get the validation rules for the name of a Tag: the same as a Category's.
     *
     * @return array<int, mixed>
     */
    public static function tagName(): array
    {
        return self::categoryName();
    }

    /**
     * Get the validation rules for the label of a Payment method.
     *
     * It is only a name to recognise it by, so what looks like a card number or an IBAN is refused: nothing like it
     * should be typed here, or stored.
     *
     * @return array<int, mixed>
     */
    public static function paymentMethodLabel(): array
    {
        return [
            'required',
            'string',
            'max:100',
            function (string $attribute, mixed $value, Closure $fail) {
                if (is_string($value) && (preg_match('/\d(?:[ -]?\d){11,}/', $value) || preg_match('/\b[A-Z]{2}\d{2}[A-Z0-9 ]{10,30}\b/i', $value))) {
                    $fail(__('Do not enter a card or account number. A short name such as "Visa ending 42" is enough.'));
                }
            },
        ];
    }
}
