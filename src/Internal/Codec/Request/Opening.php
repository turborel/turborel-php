<?php

declare(strict_types=1);

namespace Turborel\Internal\Codec\Request;

/**
 * What Hello's tail carries [PROTOCOL Hello 'H']: tag 1 the connection's
 * attributes, tag 21 the database to open, tag 22 the role to take.
 *
 * @internal
 */
final readonly class Opening
{
    /**
     * Makes it of its parts.
     *
     * @param list<array{string, string}> $attributes
     */
    public function __construct(
        /** @var list<array{string, string}> $attributes the connection's attributes, each a name and a value */
        public array $attributes = [],
        /** The database to open; none for the server's default. */
        public ?string $database = null,
        /** The role to take, as SET ROLE would set it; none for the user's default. */
        public ?string $role = null,
    ) {}
}
