<?php

namespace App\Actions\Households;

use App\Models\Tag;

class SaveTag extends SaveListItem
{
    protected function model(): string
    {
        return Tag::class;
    }
}
