<?php

namespace Tests\Fixtures\Logos;

use App\Support\Logos\ResolvesHosts;

/**
 * Host names that resolve to the addresses a test gives them, and to nothing else, so that no test asks a name server.
 */
final class FakeHostResolver implements ResolvesHosts
{
    /** @var list<string> Every name that was looked up, in order. */
    public array $asked = [];

    /**
     * @param  array<string, list<string>>  $hosts
     */
    public function __construct(public array $hosts = [])
    {
        //
    }

    public function addresses(string $host): array
    {
        $this->asked[] = $host;

        return $this->hosts[$host] ?? [];
    }
}
