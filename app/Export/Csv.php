<?php

namespace App\Export;

/**
 * Writes CSV as RFC 4180 describes it, made safe to open in a spreadsheet.
 *
 * Commas separate, lines end in CRLF, text that holds a comma, a quote or a line break is wrapped in double quotes and a
 * quote inside it is doubled. The text is UTF-8 with no byte order mark. A text cell that begins with = + - @, a tab or a
 * carriage return would be run as a formula by a spreadsheet, so it gets a single quote in front of it (OWASP's advice
 * for CSV injection). Numbers and booleans are never text, so a negative number is left alone.
 */
final class Csv
{
    /**
     * The characters that make a spreadsheet read a cell as a formula.
     */
    private const FORMULA_STARTS = ['=', '+', '-', '@', "\t", "\r"];

    /**
     * Write one line, with its line ending.
     *
     * @param  list<string|int|bool|null>  $values
     */
    public static function line(array $values): string
    {
        return implode(',', array_map(self::cell(...), $values))."\r\n";
    }

    /**
     * Write one value as a cell.
     */
    public static function cell(string|int|bool|null $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value) => (string) $value,
            default => self::quoted(self::neutralised($value)),
        };
    }

    /**
     * Put a quote in front of text that a spreadsheet would run as a formula.
     */
    public static function neutralised(string $text): string
    {
        return $text !== '' && in_array($text[0], self::FORMULA_STARTS, true) ? "'".$text : $text;
    }

    private static function quoted(string $text): string
    {
        return strpbrk($text, ",\"\r\n") === false ? $text : '"'.str_replace('"', '""', $text).'"';
    }
}
