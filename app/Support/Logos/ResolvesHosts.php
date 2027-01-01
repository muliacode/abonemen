<?php

namespace App\Support\Logos;

/**
 * Looks up the addresses of a host name. A seam, so that tests never touch the network and the fetch can be shown to refuse
 * a name that points at this machine.
 */
interface ResolvesHosts
{
    /**
     * Get every IPv4 and IPv6 address the name has, or none when it does not resolve.
     *
     * @return list<string>
     */
    public function addresses(string $host): array;
}
