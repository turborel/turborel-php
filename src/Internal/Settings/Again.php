<?php

declare(strict_types=1);

namespace Turborel\Internal\Settings;

use Turborel\TurborelException;

/**
 * Connecting again to a server whose database is opened again in place,
 * as turborel-client's `failover/again.rs` does [CLIENT Several servers].
 * Such a server refuses a login with SQLSTATE 08T02 until the database is
 * open, as its node starts, is deposed or takes over, or, of a replica's
 * database made anew or whose log was lost, until its group's state is
 * installed, and then takes it.
 * So a round of the hosts that kept none, one of them refusing so, is made
 * again within the connect timeout. Each wait is the longer of twice the
 * one before and the time the round took, so the rounds cost the server no
 * more than half the time, and the last wait ends by the timeout. With no
 * connect timeout there is no bound to keep, and no round is made again.
 *
 * @internal
 */
final class Again
{
    /** The SQLSTATE of a login refused while the database is opened again [PROTOCOL Errors and notices]. */
    public const string REOPENING = '08T02';

    /** Whether `$failure` refuses a login while the database is opened again, to be made again once it is open. */
    public static function reopening(TurborelException $failure): bool
    {
        return $failure->getSqlState() === self::REOPENING;
    }

    /** The least wait, in seconds, so a round measured as taking no time does not make every wait none and spin. */
    public const float LEAST = 0.001;

    /**
     * The wait before the next round, in seconds, after one that took `$round` and the wait `$before`: the longer of twice
     * that wait and the round's time, and at least LEAST.
     */
    public static function pause(float $before, float $round): float
    {
        return max($before * 2, $round, self::LEAST);
    }

    /**
     * Whether the round that `$tried` is made again after waiting `$pause`, as one host refused for a reopen and the wait ends
     * within `$limit` of the first round's start, `$spent` seconds ago.
     *
     * @param list<array{string, TurborelException}> $tried
     */
    public static function again(array $tried, float $spent, float $pause, ?float $limit): bool
    {
        if ($limit === null || $spent + $pause >= $limit) {
            return false;
        }
        foreach ($tried as [, $failure]) {
            if (self::reopening($failure)) {
                return true;
            }
        }

        return false;
    }
}
