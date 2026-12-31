<?php

namespace App\Export;

use Illuminate\Support\Facades\DB;

/**
 * Which Tags each exported Subscription carries: one row per Subscription and Tag.
 *
 * It starts from the Subscriptions the requester may read, so a Subscription's Tags are exported only with it.
 */
final class SubscriptionTagsPart implements ExportPart
{
    public function name(): string
    {
        return 'subscription_tags';
    }

    public function columns(): array
    {
        return ['subscription_id', 'tag_id'];
    }

    public function rows(ExportContext $context): iterable
    {
        $links = DB::table('subscription_tag')
            ->join('tags', 'tags.id', '=', 'subscription_tag.tag_id')
            ->where('tags.household_id', $context->household->getKey())
            ->whereIn('subscription_tag.subscription_id', $context->subscriptions()->reorder()->select('id'))
            ->orderBy('subscription_tag.subscription_id')
            ->orderBy('subscription_tag.tag_id')
            ->select('subscription_tag.subscription_id', 'subscription_tag.tag_id')
            ->lazy(200);

        foreach ($links as $link) {
            yield ['subscription_id' => $link->subscription_id, 'tag_id' => $link->tag_id];
        }
    }
}
