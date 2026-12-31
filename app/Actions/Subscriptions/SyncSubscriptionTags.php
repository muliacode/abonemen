<?php

namespace App\Actions\Subscriptions;

use App\Models\Household;
use App\Models\Member;
use App\Models\Subscription;
use App\Models\Tag;
use Illuminate\Support\Facades\DB;

/**
 * Makes a Subscription carry exactly the Tags it was given by name, making any the Household does not have yet.
 *
 * A name is matched to an existing Tag ignoring case and surrounding spaces, so "family " is the Tag "Family" and never
 * a second one. Names are protected, so the matching happens in memory, under the Household's lists lock (ADR 0010).
 * Whether the person may make a new Tag is for the caller to decide, with unknownNames() and the manageTags ability.
 */
class SyncSubscriptionTags
{
    /**
     * The most Tags one Subscription carries: far more than anyone uses, only a limit on what one request can make.
     */
    public const MAX = 50;

    /**
     * Give the Subscription exactly these Tags. Tags it no longer carries are only detached.
     *
     * @param  list<string>  $names
     */
    public function handle(Subscription $subscription, array $names): void
    {
        DB::transaction(function () use ($subscription, $names) {
            $household = $subscription->household;

            // Two changes at once must not make the same Tag twice.
            $household->lockLists();

            $tags = $household->tags()->get();
            $ids = [];

            foreach ($names as $name) {
                $name = trim($name);

                if ($name === '') {
                    continue;
                }

                $tag = $this->find(array_values($tags->all()), $name) ?? $tags->push(Tag::create(['household_id' => $household->getKey(), 'name' => $name]))->last();

                $ids[$tag->getKey()] = $tag->getKey();
            }

            $subscription->tags()->sync(array_values($ids));
        });
    }

    /**
     * Get the names that no Tag of the Household goes by yet, each once.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    public function unknownNames(Household $household, array $names): array
    {
        $known = array_values($household->tags()->get()->map(fn (Tag $tag) => $tag->name)->all());
        $unknown = [];

        foreach ($names as $name) {
            $name = trim($name);

            if ($name !== '' && ! $this->isIn($known, $name)) {
                $known[] = $unknown[] = $name;
            }
        }

        return $unknown;
    }

    /**
     * @param  list<string>  $names
     */
    private function isIn(array $names, string $name): bool
    {
        foreach ($names as $other) {
            if (Member::sameLabel($other, $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<Tag>  $tags
     */
    private function find(array $tags, string $name): ?Tag
    {
        foreach ($tags as $tag) {
            if (Member::sameLabel($tag->name, $name)) {
                return $tag;
            }
        }

        return null;
    }
}
