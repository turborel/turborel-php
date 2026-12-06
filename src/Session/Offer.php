<?php

declare(strict_types=1);

namespace Turborel\Session;

use Turborel\Internal\Codec\Frames;

/**
 * What a connection asks for as it opens [CLIENT What a connection asks for]:
 * the capabilities, by default every one but compression, as
 * turborel-client asks; the connection's attributes, which every server
 * reads, shown in INFORMATION_SCHEMA.CONNECTION_ATTRIBUTES; and the
 * threshold past which a frame is sent compressed, once compression is
 * granted.
 */
final readonly class Offer
{
    /**
     * The offer of its parts; by default, every capability but compression.
     *
     * @param list<string>                $capabilities
     * @param list<array{string, string}> $attributes
     */
    public function __construct(
        /** @var list<string> $capabilities the capabilities asked for, by name */
        public array $capabilities = Defaults::CAPABILITIES,
        /** @var list<array{string, string}> $attributes the connection's attributes, each a name and a value */
        public array $attributes = [],
        /** The bytes of a frame, its header counted, from which it is sent compressed. */
        public int $compressFrom = Frames::DEFAULT_THRESHOLD,
        /** The database to open, Hello's tag 21; none, the server's default [PROTOCOL Hello 'H']. */
        public ?string $database = null,
        /** The role the session takes as it begins, as SET ROLE would, Hello's tag 22; none, the user's default role. */
        public ?string $role = null,
    ) {}

    /** An offer of no capability: the protocol's first form, byte for byte [PROTOCOL The Native Protocol]. */
    public static function none(): self
    {
        return new self([]);
    }

    /** It, asking for compression too. */
    public function compressed(): self
    {
        $capabilities = \in_array(Capability::COMPRESSION, $this->capabilities, true)
            ? $this->capabilities : [...$this->capabilities, Capability::COMPRESSION];

        return new self($capabilities, $this->attributes, $this->compressFrom, $this->database, $this->role);
    }

    /** It, with the connection attribute `$name` of `$value`. */
    public function attribute(string $name, string $value): self
    {
        return new self($this->capabilities, [...$this->attributes, [$name, $value]], $this->compressFrom, $this->database, $this->role);
    }

    /** It, with no connection attribute named `$name`. */
    public function withoutAttribute(string $name): self
    {
        $kept = array_values(array_filter($this->attributes, static fn(array $attribute): bool => $attribute[0] !== $name));

        return new self($this->capabilities, $kept, $this->compressFrom, $this->database, $this->role);
    }

    /** It, opening the database `$database`, an identifier as SQL writes it; none, the server's default. */
    public function database(?string $database): self
    {
        return new self($this->capabilities, $this->attributes, $this->compressFrom, $database, $this->role);
    }

    /** It, the session taking the role `$role` as it begins, as SET ROLE of it would; none, the user's default role. */
    public function role(?string $role): self
    {
        return new self($this->capabilities, $this->attributes, $this->compressFrom, $this->database, $role);
    }
}
