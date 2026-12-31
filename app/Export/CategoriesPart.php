<?php

namespace App\Export;

/**
 * The Household's Categories. Everyone in the Household sees them, so every export holds all of them.
 */
final class CategoriesPart implements ExportPart
{
    public function name(): string
    {
        return 'categories';
    }

    public function columns(): array
    {
        return ['id', 'name', 'is_fallback'];
    }

    public function rows(ExportContext $context): iterable
    {
        foreach ($context->household->categories()->orderBy('id')->lazyById(200) as $category) {
            yield ['id' => $category->id, 'name' => $category->name, 'is_fallback' => $category->is_fallback];
        }
    }
}
