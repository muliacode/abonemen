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
