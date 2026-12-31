<?php

namespace App\Actions\Households;

use App\Models\Tag;
use Illuminate\Support\Facades\DB;

class DeleteTag
{
    /**
     * Delete a Tag. It is only detached: the Subscriptions that carried it stay exactly as they were.
     *
     * The link table cascades on the Tag, so nothing needs moving.
     */
    public function handle(Tag $tag): void
    {
        DB::transaction(function () use ($tag) {
            $tag->household->lockLists();

            Tag::whereKey($tag->getKey())->delete();
        });
    }
}
