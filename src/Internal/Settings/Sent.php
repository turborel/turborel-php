<?php

declare(strict_types=1);

namespace Turborel\Internal\Settings;

use Turborel\Settings\Host;
use Turborel\TurborelException;

/**
 * A connection sent on to another node of a cluster, as turborel-client's
 * `failover/sent.rs` follows one [CLIENT Several servers]: a node that
 * does not write the range the settings name refuses with SQLSTATE 08T03,
 * its detail the host and port of the node that does, which is connected
 * to next, at most HOPS times in a row (Turborel's RULES.md D3610).
 *
 * @internal
 */
final class Sent
{
    /** The SQLSTATE of a range another node writes. */
    public const string ELSEWHERE = '08T03';

    /** The SQLSTATE of a Hello that does not ask for `range`, refused by a node whose range keeps bounds. */
    public const string UNBOUNDED = '08T04';

    /** The most times one host's connection is sent on to another node. */
    public const int HOPS = 3;

    /** The address `$failure` sends the connection on to: of 08T03 alone, its detail, if it has one. */
    public static function on(TurborelException $failure): ?string
    {
        if ($failure->getSqlState() !== self::ELSEWHERE) {
            return null;
        }
        $detail = $failure->getDiagnostics()['detail'] ?? '';

        return $detail === '' ? null : $detail;
    }

    /** The host `$address`, `host:port` or `[address]:port`, names; none if it has no port, or no host. */
    public static function hostOf(string $address): ?Host
    {
        $colon = strrpos($address, ':');
        if ($colon === false) {
            return null;
        }
        [$name, $port] = [substr($address, 0, $colon), substr($address, $colon + 1)];
        if (preg_match('/^\d{1,5}$/D', $port) !== 1 || (int) $port > 65_535) {
            return null;
        }
        if (str_starts_with($name, '[') && str_ends_with($name, ']')) {
            $name = substr($name, 1, -1);
        }

        return $name === '' ? null : Host::tcp($name, (int) $port);
    }
}
