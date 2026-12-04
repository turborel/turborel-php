<?php

declare(strict_types=1);

namespace Turborel\Debug;

/**
 * A target's pause [PROTOCOL Event 'W']: its number, from 1, which a
 * resume names; the breakpoint it paused at, none at the end of a step;
 * the error its breakpoint's condition failed with, if it could not be
 * judged; and its call stack, the outermost frame first.
 */
final readonly class Paused
{
    /**
     * Makes it of its parts.
     *
     * @param list<Frame> $frames
     */
    public function __construct(
        /** Its number, from 1, a u64: what a resume of it names. */
        public int|string $number,
        /** The number of the breakpoint it paused at; none at the end of a step. */
        public ?int $breakpoint,
        /** The text of the error its breakpoint's condition could not be judged for, its SQLCODE and SQLSTATE first; none if it was judged. */
        public ?string $failed,
        /** @var list<Frame> $frames its call stack, the outermost frame first */
        public array $frames,
    ) {}

    /** Whether it paused at the end of a step. */
    public function stepped(): bool
    {
        return $this->breakpoint === null;
    }
}
