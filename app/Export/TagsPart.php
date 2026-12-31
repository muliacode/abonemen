<?php

namespace App\Export;

/**
 * The Household's Tags: only the names people typed. Everyone in the Household sees them, so every export holds all of them.
 */
final class TagsPart implements ExportPart
{
    public function name(): string
    {
        return 'tags';
    }

    public function columns(): array
    {
        return ['id', 'name'];
    }

    public function rows(ExportContext $context): iterable
    {
        foreach ($context->household->tags()->orderBy('id')->lazyById(200) as $tag) {
            yield ['id' => $tag->id, 'name' => $tag->name];
        }
    }
}
