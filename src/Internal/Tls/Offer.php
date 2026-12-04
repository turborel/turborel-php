<?php

declare(strict_types=1);

namespace Turborel\Internal\Tls;

use Turborel\Internal\Settings\Invalid;
use Turborel\TurborelException;

/**
 * The TLS versions and key exchange groups a connection offers, as
 * turborel-protocol's `tls.rs` names them [CLIENT Versions and key exchange]:
 * TLS 1.3 alone unless 1.2 is asked too. PHP's openssl extension cannot
 * choose a client's groups, so the groups offered are OpenSSL's own, from
 * OpenSSL 3.5 the hybrid X25519MLKEM768 first, and a setting naming other
 * groups is refused rather than not kept (RULES.md D8).
 *
 * @internal
 */
final class Offer
{
    /** TLS 1.2 and 1.3. */
    public const string TLS_1_2 = '1.2';

    /** TLS 1.3 alone, the default. */
    public const string TLS_1_3 = '1.3';

    /** Every group, by its name, in turborel-protocol's order. */
    public const array GROUPS = ['X25519MLKEM768', 'SECP256R1MLKEM768', 'MLKEM768', 'MLKEM1024', 'X25519', 'SECP256R1', 'SECP384R1'];

    /** The groups offered unless told otherwise, in order. */
    public const array DEFAULT_GROUPS = ['X25519MLKEM768', 'X25519', 'SECP256R1', 'SECP384R1'];

    /**
     * The least version `$text`, the value of `$key`, names, its ends trimmed.
     *
     * @throws TurborelException SQLSTATE 08001 if it is neither 1.2 nor 1.3
     */
    public static function leastVersion(string $key, string $text): string
    {
        $version = trim($text);
        if ($version !== self::TLS_1_2 && $version !== self::TLS_1_3) {
            throw Invalid::because("{$key} is {$text}, not one of 1.2, 1.3");
        }

        return $version;
    }

    /**
     * The groups `$text`, the value of `$key`, names by commas, in any case, in order.
     *
     * @return list<string>
     *
     * @throws TurborelException SQLSTATE 08001 of a name no group has, a group named twice, or groups other than the default
     *                           ones in their order, which PHP's openssl cannot offer in their place
     */
    public static function keyExchange(string $key, string $text): array
    {
        $found = [];
        foreach (explode(',', $text) as $name) {
            $group = strtoupper(trim($name));
            if (!\in_array($group, self::GROUPS, true)) {
                throw Invalid::because("{$key}: \"" . trim($name) . '" is no key exchange group: one of ' . implode(', ', self::GROUPS));
            }
            if (\in_array($group, $found, true)) {
                throw Invalid::because("{$key}: {$group} is named twice");
            }
            $found[] = $group;
        }
        if ($found !== self::DEFAULT_GROUPS) {
            throw Invalid::because("{$key}: PHP's openssl offers OpenSSL's own groups, and cannot offer " . implode(',', $found) . ' in their place');
        }

        return $found;
    }

    /** The crypto methods PHP's streams begin TLS by, of the least version `$version`. */
    public static function methods(string $version): int
    {
        return $version === self::TLS_1_2 ? \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT : \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
    }
}
