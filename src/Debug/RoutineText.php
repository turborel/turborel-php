<?php

declare(strict_types=1);

namespace Turborel\Debug;

/**
 * A routine's or a trigger's definition as the debugger reads it
 * [PROTOCOL Debugged 'V']: its specific name, and the whole text lines and
 * places count in.
 */
final readonly class RoutineText
{
    /** Makes it of its parts. */
    public function __construct(
        /** The schema of its specific name. */
        public string $schema,
        /** Its specific name, or its trigger's name. */
        public string $specificName,
        /** The definition's whole text. */
        public string $text,
    ) {}
}
