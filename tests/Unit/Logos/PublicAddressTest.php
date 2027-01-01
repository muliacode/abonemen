<?php

namespace Tests\Unit\Logos;

use App\Support\Logos\PublicAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A fetch made for a person may only reach the public internet: never this machine, the network behind it or a cloud
 * provider's metadata service.
 */
class PublicAddressTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function refused(): array
    {
        return array_map(fn (string $address) => [$address], [
            'this host' => '0.0.0.0',
            'this network' => '0.1.2.3',
            'loopback' => '127.0.0.1',
            'loopback, another end' => '127.255.255.254',
            'private 10' => '10.0.0.1',
            'private 172.16' => '172.16.0.1',
            'private 172.31' => '172.31.255.255',
            'private 192.168' => '192.168.1.1',
            'link-local' => '169.254.1.1',
            'cloud metadata' => '169.254.169.254',
            'carrier-grade NAT' => '100.64.0.1',
            'carrier-grade NAT, top' => '100.127.255.255',
            'protocol assignments' => '192.0.0.8',
            'documentation' => '192.0.2.10',
            'benchmarking' => '198.18.0.1',
            'multicast' => '224.0.0.1',
            'reserved' => '240.0.0.1',
            'broadcast' => '255.255.255.255',
            'ipv6 unspecified' => '::',
            'ipv6 loopback' => '::1',
            'ipv6 unique local' => 'fd00::1',
            'ipv6 unique local fc' => 'fc00::1',
            'ipv6 link-local' => 'fe80::1',
            'ipv6 multicast' => 'ff02::1',
            'ipv4-mapped loopback' => '::ffff:127.0.0.1',
            'ipv4-mapped private' => '::ffff:10.0.0.1',
            'ipv4-mapped metadata' => '::ffff:169.254.169.254',
            'ipv4-mapped public, still refused' => '::ffff:8.8.8.8',
            'nat64' => '64:ff9b::7f00:1',
            'ipv6 documentation' => '2001:db8::1',
            'teredo' => '2001:0:4136:e378:8000:63bf:3fff:fdd2',
            '6to4 around loopback' => '2002:7f00:0001::1',
            '6to4 around private' => '2002:c0a8:0101::1',
            '6to4 around metadata' => '2002:a9fe:a9fe::1',
            'not an address' => 'example.com',
            'decimal form' => '2130706433',
            'empty' => '',
        ]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function allowed(): array
    {
        return array_map(fn (string $address) => [$address], [
            'public ipv4' => '8.8.8.8',
            'public ipv4, cloudflare' => '1.1.1.1',
            'just outside 172.16/12' => '172.32.0.1',
            'just outside 100.64/10' => '100.128.0.1',
            'just outside 169.254/16' => '169.253.0.1',
            'public ipv6' => '2606:4700:4700::1111',
            'public ipv6, google' => '2001:4860:4860::8888',
            '6to4 around a public address' => '2002:0808:0808::1',
        ]);
    }

    #[DataProvider('refused')]
    public function test_an_address_that_is_not_on_the_public_internet_is_refused(string $address): void
    {
        $this->assertFalse(PublicAddress::isPublic($address));
    }

    #[DataProvider('allowed')]
    public function test_a_public_address_is_allowed(string $address): void
    {
        $this->assertTrue(PublicAddress::isPublic($address));
    }
}
