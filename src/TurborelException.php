<?php

declare(strict_types=1);

namespace Turborel;

use Turborel\Internal\Codec\Cited;
use Turborel\Internal\Codec\Diagnostics;
use Turborel\Internal\Codec\Failure;

/**
 * The driver's one error type: every failure it raises is one of these,
 * whether the server reported it or the driver found it (RULES.md R-ERR-1).
 *
 * Each carries the SQLSTATE and the SQLCODE of the failure, as the server
 * gives them, so a program tells failures apart by their codes rather than
 * by their messages, which are for people. A failure the server reported
 * carries the rest of what it said too: the rule it cites, its position in
 * the statement, whether a transaction is active after it, and its
 * diagnostics, where `diagnostics` was granted (R-ERR-2).
 */
class TurborelException extends \RuntimeException
{
    /** SQLSTATE 08003, connection does not exist: of another connection, which leaves this one. */
    private const string NO_CONNECTION = '08003';

    /** The class of a connection exception. */
    private const string CONNECTION_CLASS = '08';

    /** The class of credentials refused. */
    private const string CREDENTIALS_CLASS = '28';

    /** SQLCODE -919, a connection's failure: of credentials refused, as the connection is made. */
    private const int CONNECTING = -919;

    /** SQLSTATE 28T02, a cluster node's certificate bound to other ranges: a statement's failure, the session kept as the server keeps it (turborel#120). */
    private const string OTHER_RANGES = '28T02';

    /** A database that serves nothing more: TBS01, its store's directory taken by a newer opener; TBR04, a member removed from its group. */
    private const array GONE = ['TBS01', 'TBR04'];

    /** What the server said of the failure beyond its codes and message, if the server reported it. */
    private ?Failure $failure = null;

    /**
     * Makes the failure of `$message`, SQLSTATE `$sqlState` and SQLCODE
     * `$sqlCode`, caused by `$previous` if anything was.
     */
    public function __construct(
        string $message,
        private readonly string $sqlState,
        private readonly int $sqlCode,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * The failure a server reported, `$failure`, as the driver's error.
     *
     * @internal
     */
    public static function fromServer(Failure $failure): self
    {
        $exception = new self($failure->message, $failure->sqlstate, $failure->sqlcode);
        $exception->failure = $failure;

        return $exception;
    }

    /**
     * The same failure, its position in its statement left out: of a statement the driver made, not the program.
     *
     * @internal
     */
    public function withoutPosition(): self
    {
        if ($this->failure === null) {
            return $this;
        }
        $f = $this->failure;

        return self::fromServer(new Failure($f->sqlcode, $f->sqlstate, $f->message, new Cited($f->cited->rule), $f->state));
    }

    /** The failure's SQLSTATE: five characters, its class the first two. */
    public function getSqlState(): string
    {
        return $this->sqlState;
    }

    /** The failure's SQLCODE: negative for an error. */
    public function getSqlCode(): int
    {
        return $this->sqlCode;
    }

    /** The rule of a standard the failure cites, as `X3.135-1986 §5.7 SR3b`, if it cites one. */
    public function getRule(): ?string
    {
        return $this->failure?->cited->rule;
    }

    /** Where in its statement the failure is, in characters, if the server placed it: an int, or a u64's digits. */
    public function getPosition(): int|string|null
    {
        return $this->failure?->cited->position;
    }

    /** Whether the session's transaction is active after the failure, if the server reported it; none if the driver found it. */
    public function isTransactionActive(): ?bool
    {
        return $this->failure?->state->active;
    }

    /**
     * What the failure says beyond its codes and message, with `diagnostics`
     * granted: severity, detail, hint, context, schema, table, column,
     * dataType and constraint, each that is known. A failure the driver
     * found says its severity alone, as turborel-client's do: FATAL if it
     * ends the connection, else ERROR.
     *
     * @return array<string, string>
     */
    public function getDiagnostics(): array
    {
        if ($this->failure === null) {
            return ['severity' => $this->endsConnection() ? Diagnostics::FATAL : Diagnostics::ERROR];
        }

        return $this->failure->state->diagnostics->fields ?? [];
    }

    /**
     * The failure as PDO's `errorInfo` gives one: its SQLSTATE, its SQLCODE as the driver's code, and its message.
     *
     * @return array{string, int, string}
     */
    public function errorInfo(): array
    {
        return [$this->sqlState, $this->sqlCode, $this->getMessage()];
    }

    /**
     * Whether the connection it came on is lost: a connection exception,
     * SQLSTATE class 08 but 08003, which names another connection;
     * credentials refused as the connection is made, class 28 of SQLCODE
     * -919, but 28T02, a statement's on a compute node, decided by its
     * SQLSTATE; or TBS01, a database fenced, or TBR04, a member removed from its
     * replica group, which serves nothing more [PROTOCOL Error 'E'] [PROTOCOL Errors and notices].
     */
    public function endsConnection(): bool
    {
        $class = substr($this->sqlState, 0, 2);
        $connection = $class === self::CONNECTION_CLASS && $this->sqlState !== self::NO_CONNECTION;

        $refused = $class === self::CREDENTIALS_CLASS && $this->sqlCode === self::CONNECTING && $this->sqlState !== self::OTHER_RANGES;

        return $connection || \in_array($this->sqlState, self::GONE, true) || $refused;
    }
}
