<?php

namespace App\Support\Logos;

/**
 * Tells whether an IP address belongs to the public internet. A fetch made on a person's behalf must never reach this
 * machine, the home or office network behind it, or a cloud provider's metadata service, so anything else is refused.
 *
 * IPv4 is refused in every range that is private, loopback, link-local (the cloud metadata address 169.254.169.254 is
 * there), shared, reserved, for documentation, or multicast. IPv6 is allowed only in the global unicast block 2000::/3,
 * minus its special ranges, so that "::1", unique local, link-local and IPv4-mapped forms such as "::ffff:127.0.0.1"
 * are all refused. An address that carries an IPv4 address inside it (6to4) is judged by that address.
 */
final class PublicAddress
{
    private const V4_REFUSED = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24',
        '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    ];

    private const V6_REFUSED = [
        '2001::/32', '2001:10::/28', '2001:20::/28', '2001:db8::/32', '3fff::/20',
    ];

    /** The ranges a home or office network is built from: private, carrier-grade NAT (Tailscale, for one) and unique local. */
    private const PRIVATE_NETWORK = ['10.0.0.0/8', '100.64.0.0/10', '172.16.0.0/12', '192.168.0.0/16', 'fc00::/7'];

    /** Cloud metadata services inside the private ranges: a provider on a home network has no business asking them. */
    private const METADATA_SERVICES = ['100.100.100.200/32', 'fd00:ec2::/32'];

    /**
     * Whether an address is on a private network of the kind a home or office has, and not merely somewhere that is not public.
     * Loopback, link-local (the cloud metadata address), multicast and the other special ranges are not, nor are the metadata
     * services that sit inside a private range (Alibaba Cloud's, and AWS's over IPv6).
     */
    public static function isPrivateNetwork(string $address): bool
    {
        $packed = @inet_pton($address);

        return $packed !== false && self::inAny($packed, self::PRIVATE_NETWORK) && ! self::inAny($packed, self::METADATA_SERVICES);
    }

    /**
     * A plain host name made of letters, digits and hyphens with at least one dot and a last part that is not a number, or a
     * dotted IPv4 address, in its ASCII form. That refuses "localhost", "intranet", "127.1", "2130706433" and bracketed IPv6,
     * all of which some software reads as an address nobody meant. Null when it is none of those.
     */
    public static function plainHost(string $host): ?string
    {
        $host = strtolower(rtrim($host, '.'));

        if ($host !== '' && ! preg_match('/^[\x00-\x7F]+$/', $host)) {
            $host = function_exists('idn_to_ascii') ? strtolower((string) idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46)) : '';
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $host;
        }

        $name = '/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]([a-z0-9-]{0,61}[a-z0-9])?$/';

        return preg_match($name, $host) ? $host : null;
    }

    /**
     * The cURL option that makes a connection go to the addresses that were checked, whatever the name resolves to by now (DNS
     * rebinding). A server whose PHP has no cURL refuses to ask rather than ask unpinned.
     *
     * @param  list<string>  $addresses
     * @return array<int, list<string>>
     */
    public static function pinnedTo(string $host, int $port, array $addresses): array
    {
        if (! defined('CURLOPT_RESOLVE')) {
            throw new \RuntimeException('Pinning the address needs the PHP cURL extension.');
        }

        $addresses = array_map(fn (string $ip) => str_contains($ip, ':') ? '['.$ip.']' : $ip, $addresses);

        return [CURLOPT_RESOLVE => ["{$host}:{$port}:".implode(',', $addresses)]];
    }

    public static function isPublic(string $address): bool
    {
        $packed = @inet_pton($address);

        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 4) {
            return ! self::inAny($packed, self::V4_REFUSED);
        }

        if (! self::inRange($packed, '2000::/3')) {
            return false;
        }

        // 6to4 (2002::/16) wraps an IPv4 address in bits 16 to 47: it is as public as that address.
        if (self::inRange($packed, '2002::/16')) {
            return self::isPublic((string) inet_ntop(substr($packed, 2, 4)));
        }

        return ! self::inAny($packed, self::V6_REFUSED);
    }

    /**
     * @param  list<string>  $ranges
     */
    private static function inAny(string $packed, array $ranges): bool
    {
        foreach ($ranges as $range) {
            if (self::inRange($packed, $range)) {
                return true;
            }
        }

        return false;
    }

    private static function inRange(string $packed, string $cidr): bool
    {
        [$network, $bits] = explode('/', $cidr);
        $base = (string) inet_pton($network);

        if (strlen($base) !== strlen($packed)) {
            return false;
        }

        $bits = (int) $bits;
        $whole = intdiv($bits, 8);

        if (substr($packed, 0, $whole) !== substr($base, 0, $whole)) {
            return false;
        }

        $rest = $bits % 8;

        if ($rest === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($packed[$whole]) & $mask) === (ord($base[$whole]) & $mask);
    }
}
