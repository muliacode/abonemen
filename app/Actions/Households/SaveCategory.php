<?php

namespace App\Actions\Households;

use App\Models\Category;

class SaveCategory extends SaveListItem
{
    protected function model(): string
    {
        return Category::class;
    }
}
