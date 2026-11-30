<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The network a serial was checked from, as far as the platform ever knows it.
 *
 * Only the address's prefix -- the first three parts of an IPv4 address,
 * the first 48 bits of an IPv6 one -- and only as a hash keyed with the
 * application key. A phone moving around one carrier's range, or a laptop
 * on the same home connection, reads as the same network; the address
 * itself is never kept. No location or provider is read off it: behind a
 * VPN or on mobile data either would be wrong as often as right.
 */
class UnitNetwork
{
    /**
     * Get the hash the request's network is stored as, or null when the
     * request carries no address worth the name.
     */
    public static function hash(Request $request): ?string
    {
        $prefix = self::prefix((string) $request->ip());

        return $prefix === null ? null : hash_hmac('sha256', 'unit-network|'.$prefix, (string) config('app.key'));
    }

    /**
     * Get the part of an address that names its network.
     */
    public static function prefix(string $ip): ?string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return implode('.', array_slice(explode('.', $ip), 0, 3)).'.0/24';
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $packed = inet_pton($ip);

            if ($packed === false) {
                return null;
            }

            /**
             * An IPv4 address written as IPv6 is still that IPv4 network.
             */
            if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
                return self::prefix((string) inet_ntop(substr($packed, 12)));
            }

            return bin2hex(substr($packed, 0, 6)).'::/48';
        }

        return null;
    }
}
