<?php

declare(strict_types=1);

namespace Turborel\Internal\Pdo;

use Turborel\Internal\Misuse;
use Turborel\Pdo\Pdo;
use Turborel\Session\Capability;
use Turborel\Session\Connection as Client;
use Turborel\Statements\Orientation;
use Turborel\Statements\Statement;
use Turborel\TurborelException;

/**
 * A PDO statement's scrollable cursor (RULES.md D2) [CLIENT Prepared statements]:
 * granted `scroll`, the server's, opened by Execute's tag 23 with its first
 * row and moved by each fetch's orientation, one row a Fetch; else the rows
 * of the result, read whole, moved through in place. Either way it stands
 * before the first row as it opens, a move off either end gives no row,
 * and FETCH_ORI_ABS counts from 1, or from the last if negative.
 *
 * @internal
 */
final class Scrolling
{
    /** The SQLSTATE of a cursor not open. */
    private const string NOT_OPEN = '24000';

    /** @var list<mixed>|null the server's first row, sent as the cursor opened and not yet fetched: the cursor stands on it, the program before it */
    private ?array $pending = null;

    /** Of rows read whole, the row the cursor stands on, from 1; 0 before the first, past the last after it. */
    private int $at = 0;

    /** Whether the server's cursor may still be open: not closed, nor ended with its transaction. */
    private bool $open = true;

    /**
     * The cursor of `$statement` on `$client`; of the server's if `$rows` is none.
     *
     * @param list<list<mixed>>|null $rows the result's rows, read whole, if `scroll` was not granted
     */
    private function __construct(
        private readonly Client $client,
        private readonly Statement $statement,
        private readonly ?array $rows,
    ) {}

    /**
     * Opens `$statement`'s scrollable cursor with `$values`: the server's, granted `scroll`, else its result read whole.
     *
     * @param list<mixed> $values
     *
     * @throws TurborelException the statement's failure
     */
    public static function open(Client $client, Statement $statement, array $values): self
    {
        if (!$client->has(Capability::SCROLL)) {
            return new self($client, $statement, $client->execute($statement, $values)->rows);
        }
        $cursor = new self($client, $statement, null);
        $cursor->pending = $client->openCursor($statement, $values, 1, 0, true)->rows[0] ?? null;

        return $cursor;
    }

    /**
     * The row `$orientation` and `$offset` move to, as PDO's fetch names them; none off either end.
     *
     * @return list<mixed>|null
     *
     * @throws TurborelException SQLSTATE TB910 of an orientation not taken; the Fetch's failure
     */
    public function move(int $orientation, int $offset): ?array
    {
        if ($this->rows !== null) {
            $this->at = self::place($orientation, $offset, $this->at, \count($this->rows));

            return $this->rows[$this->at - 1] ?? null;
        }
        $pending = $this->pending;
        $this->pending = null;
        if ($orientation === Pdo::FETCH_ORI_NEXT && $pending !== null) {
            return $pending;
        }
        // The program stands before the row the server sent first, which the server's cursor stands on.
        $to = match ($orientation) {
            Pdo::FETCH_ORI_NEXT => null,
            Pdo::FETCH_ORI_PRIOR => Orientation::prior(),
            Pdo::FETCH_ORI_FIRST => Orientation::first(),
            Pdo::FETCH_ORI_LAST => Orientation::last(),
            Pdo::FETCH_ORI_ABS => Orientation::absolute($offset),
            Pdo::FETCH_ORI_REL => Orientation::relative($pending !== null ? $offset - 1 : $offset),
            default => throw Misuse::of("{$orientation} is no cursor orientation"),
        };

        return $this->client->fetch($this->statement, 1, 0, $to)->rows[0] ?? null;
    }

    /**
     * Closes the server's cursor, if it is one, once: a cursor its transaction's end closed fails the Close with SQLSTATE
     * 24000 [PROTOCOL Execute 'E'], given as the server sends it.
     *
     * @throws TurborelException the Close's failure
     */
    public function close(): void
    {
        if ($this->rows !== null || !$this->open) {
            return;
        }
        $this->open = false;
        $this->client->close($this->statement);
    }

    /**
     * Lets the cursor go as its statement is executed again: closed, if it is still open, as under autocommit it is until
     * closed; one its transaction's end closed already (24000) passed over, as an Execute opens it anew.
     *
     * @throws TurborelException the Close's failure but 24000
     */
    public function replaced(): void
    {
        try {
            $this->close();
        } catch (TurborelException $failure) {
            if ($failure->getSqlState() !== self::NOT_OPEN) {
                throw $failure;
            }
        }
    }

    /**
     * The place, from 1, of `$count` rows, a cursor at `$at` moves to as `$orientation` and `$offset` say: 0 before the
     * first, `$count` + 1 after the last.
     *
     * @throws TurborelException SQLSTATE TB910 of an orientation not taken
     */
    public static function place(int $orientation, int $offset, int $at, int $count): int
    {
        $to = match ($orientation) {
            Pdo::FETCH_ORI_NEXT => $at + 1,
            Pdo::FETCH_ORI_PRIOR => $at - 1,
            Pdo::FETCH_ORI_FIRST => 1,
            Pdo::FETCH_ORI_LAST => $count,
            Pdo::FETCH_ORI_ABS => $offset < 0 ? $count + 1 + $offset : $offset,
            Pdo::FETCH_ORI_REL => $at + $offset,
            default => throw Misuse::of("{$orientation} is no cursor orientation"),
        };

        return max(0, min($count + 1, $to));
    }
}
