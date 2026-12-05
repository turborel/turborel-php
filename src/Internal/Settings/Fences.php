<?php

declare(strict_types=1);

namespace Turborel\Internal\Settings;

use Turborel\TurborelException;

/**
 * The servers a connection of the settings found gone: SQLSTATE TBS01, a
 * database on a store whose directory a newer opener took, or TBR04, a
 * member removed from its replica group, either serving nothing, reads
 * included, until it is stopped [CLIENT Several servers]. None of the
 * settings' connections is made to such a server again on its own.
 *
 * @internal
 */
final class Fences
{
    /** The SQLSTATE of a database fenced [PROTOCOL Errors and notices]. */
    public const string FENCED = 'TBS01';

    /** The SQLSTATE of a member removed from its replica group [PROTOCOL Errors and notices]. */
    public const string REMOVED = 'TBR04';

    /** The SQLCODE of either. */
    public const int SQLCODE = -917;

    /** @var array<string, string> the SQLSTATE each server gone said, by its address as `Addresses::targets` names it */
    private array $fenced = [];

    /** Whether `$failure` says its server serves nothing more: TBS01 or TBR04. */
    public static function says(TurborelException $failure): bool
    {
        return $failure->getSqlState() === self::FENCED || $failure->getSqlState() === self::REMOVED;
    }

    /** Notes the server at `$at` gone, as `$sqlstate` said. */
    public function fence(string $at, string $sqlstate): void
    {
        $this->fenced[$at] = $sqlstate;
    }

    /** The SQLSTATE the server at `$at` said it serves nothing more by; none if it did not. */
    public function of(string $at): ?string
    {
        return $this->fenced[$at] ?? null;
    }
}
