<?php

namespace App\Export;

/**
 * One list of an export: the Household's Subscriptions, its Categories and so on.
 *
 * Every part is a flat table, so that the same rows become a CSV file and a JSON array. A part reads only through the
 * ExportContext, which holds the requester and what they may read, and it never asks the database for another
 * Household's rows. Add a part by writing a class and adding it to ExportRegistry::PARTS.
 */
interface ExportPart
{
    /**
     * Get the name of the list: the key in the JSON and the name of the CSV file. Lowercase letters and underscores.
     */
    public function name(): string;

    /**
     * Get the columns, in order. Every row has exactly these keys.
     *
     * @return list<string>
     */
    public function columns(): array;

    /**
     * Get the rows the requester may export, one at a time so that a large Household is never held in memory.
     *
     * Values are strings, integers, booleans or null, already decrypted. Dates are ISO 8601 strings.
     *
     * @return iterable<array<string, string|int|bool|null>>
     */
    public function rows(ExportContext $context): iterable;
}
