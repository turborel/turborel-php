<?php

declare(strict_types=1);

namespace Turborel\Statements;

/**
 * Where a Fetch moves a scrollable cursor before it sends rows, the row
 * moved to the first sent [PROTOCOL Fetch 'F'] *(extension)*: the row
 * before, the first, the last, the Jth from the first, or from the last if
 * J is negative, or J rows on, or back if J is negative. A move before the
 * first row or after the last finds none.
 */
final readonly class Orientation
{
    /** The row before. */
    public const int PRIOR = 1;

    /** The first row. */
    public const int FIRST = 2;

    /** The last row. */
    public const int LAST = 3;

    /** The Jth row, from the last if J is negative. */
    public const int ABSOLUTE = 4;

    /** J rows on, or back if J is negative. */
    public const int RELATIVE = 5;

    /** Makes it of its parts. */
    private function __construct(
        /** Its kind, PRIOR to RELATIVE. */
        public int $kind,
        /** J, of ABSOLUTE and RELATIVE; 0 of the others. */
        public int $offset = 0,
    ) {}

    /** To the row before. */
    public static function prior(): self
    {
        return new self(self::PRIOR);
    }

    /** To the first row. */
    public static function first(): self
    {
        return new self(self::FIRST);
    }

    /** To the last row. */
    public static function last(): self
    {
        return new self(self::LAST);
    }

    /** To the `$row`th row, from 1, or from the last if negative, -1 the last. */
    public static function absolute(int $row): self
    {
        return new self(self::ABSOLUTE, $row);
    }

    /** `$rows` rows on, or back if negative; 0 the row it is on. */
    public static function relative(int $rows): self
    {
        return new self(self::RELATIVE, $rows);
    }
}
