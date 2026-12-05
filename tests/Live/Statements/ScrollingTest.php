<?php

declare(strict_types=1);

namespace Turborel\Tests\Live\Statements;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\Test;
use Turborel\Pdo\Connection as PdoConnection;
use Turborel\Pdo\Pdo;
use Turborel\Session\Capability;
use Turborel\Session\Connection;
use Turborel\Statements\Orientation;
use Turborel\Statements\Statement;
use Turborel\Tests\Server\LiveServer;
use Turborel\Tests\Support\LiveTestCase;
use Turborel\TurborelException;
use Turborel\Value\Exact;

/**
 * Scrollable cursors on a live server, granted `scroll`: each orientation,
 * a move off either end, a cursor not scrollable, the transaction a
 * scrollable cursor ends under autocommit, and the standard API's.
 */
#[CoversNamespace('Turborel\Statements')]
#[CoversNamespace('Turborel\Session')]
#[CoversNamespace('Turborel\Internal')]
#[CoversNamespace('Turborel\Pdo')]
#[CoversNamespace('Turborel\Settings')]
#[CoversNamespace('Turborel\Value')]
#[CoversNamespace('Turborel\Type')]
#[CoversClass(TurborelException::class)]
final class ScrollingTest extends LiveTestCase
{
    /** Whether this run's server has the table SC_STAFF. */
    private static bool $made = false;

    /**
     * Verifies: [PROTOCOL Execute 'E'] [PROTOCOL Fetch 'F'] [PROTOCOL Capabilities] [CLIENT Prepared statements]:
     * granted `scroll`, a query's cursor opened scrollable sends its first
     * row as any cursor; each orientation moves it first, the row moved to
     * the first sent, more after it in turn; a move off either end sends
     * none, answered 02000, the cursor left there and open; a Fetch without
     * one moves NEXT; a scrollable cursor stays open past its last row.
     *
     * @throws TurborelException never from the statements
     */
    #[Test]
    public function aScrollableCursorMovesByEachOrientation(): void
    {
        $connection = self::staff();
        self::assertTrue($connection->has(Capability::SCROLL));
        $all = $connection->prepare('SELECT N FROM SC_STAFF ORDER BY N');
        self::assertSame([[1]], self::numbers($connection->openCursor($all, [], 1, 0, true)->rows));
        $moved = static fn(?Orientation $to, int $rows = 1): array => self::numbers($connection->fetch($all, $rows, 0, $to)->rows);
        self::assertSame([[], [[1], [2]], [[5]], [[3]], [[4]], [[3]], [[4]]], [$moved(Orientation::prior()), $moved(Orientation::first(), 2),
            $moved(Orientation::last()), $moved(Orientation::absolute(3)), $moved(Orientation::absolute(-2)), $moved(Orientation::relative(-1)), $moved(null)]);
        self::assertSame([], $moved(Orientation::relative(10)), 'past the last');
        self::assertSame('02000', $connection->completed()?->sqlstate());
        self::assertSame([[5]], $moved(Orientation::prior()), 'back from past the last');
        self::assertSame([], $moved(null), 'the next of the last is none, and the cursor stays open');
        self::assertSame([[2]], $moved(Orientation::absolute(2)));
        $connection->close($all);
        $connection->terminate();
    }

    /**
     * Verifies: [PROTOCOL Fetch 'F'] [PROTOCOL Execute 'E']: an orientation
     * on a cursor not scrollable fails (SQLSTATE 42000), the cursor left
     * open where it was; under autocommit, granted `fetch-ends`, a
     * scrollable cursor's transaction ends at its Close alone, not as its
     * last row is read.
     *
     * @throws TurborelException never from the statements that succeed
     */
    #[Test]
    public function aForwardCursorRefusesAnOrientationAndAScrollableOneEndsAtClose(): void
    {
        $connection = self::staff();
        $all = $connection->prepare('SELECT N FROM SC_STAFF ORDER BY N');
        $connection->openCursor($all, [], 1);
        self::assertFailure('42000', -103, static fn() => $connection->fetch($all, 1, 0, Orientation::first()));
        self::assertSame([[2]], self::numbers($connection->fetch($all, 1)->rows), 'left where it was');
        $connection->close($all);
        $connection->query('COMMIT');
        $connection->setAutocommit(true);
        $connection->openCursor($all, [], 0, 0, true);
        self::assertSame([[5]], self::numbers($connection->fetch($all, 1, 0, Orientation::last())->rows));
        self::assertTrue($connection->inTransaction(), 'open past its last row');
        $connection->close($all);
        self::assertFalse($connection->inTransaction(), 'ended at its Close');
        $connection->terminate();
    }

    /**
     * Verifies: [CLIENT Prepared statements] [DESIGN] D2: the standard API's
     * statement prepared with ATTR_CURSOR CURSOR_SCROLL is read by the
     * server's scrollable cursor: each fetch's orientation, NEXT, PRIOR,
     * FIRST, LAST, ABS from 1 or from the last, and REL, gives the row it
     * moves to, false off either end; closeCursor closes it.
     *
     * @throws TurborelException never from the statements
     */
    #[Test]
    public function theStandardApisScrollableCursorMovesAsItsFetchSays(): void
    {
        self::staff()->terminate();
        $db = new PdoConnection('turborel://ann@127.0.0.1:' . LiveServer::PORT . '/?tls_mode=disable');
        $scrolled = $db->prepare('SELECT N FROM SC_STAFF ORDER BY N', [Pdo::ATTR_CURSOR => Pdo::CURSOR_SCROLL]);
        $scrolled->execute();
        $at = static function (int $orientation, int $offset = 0) use ($scrolled): int|false {
            $row = $scrolled->fetch(Pdo::FETCH_NUM, $orientation, $offset);

            return \is_array($row) ? self::number($row[0] ?? null) : false;
        };
        self::assertSame([2, 3, 1, 5, 2, 4, 3, false, 5, false, 1], [$at(Pdo::FETCH_ORI_REL, 2), $at(Pdo::FETCH_ORI_NEXT), $at(Pdo::FETCH_ORI_FIRST),
            $at(Pdo::FETCH_ORI_LAST), $at(Pdo::FETCH_ORI_ABS, 2), $at(Pdo::FETCH_ORI_ABS, -2), $at(Pdo::FETCH_ORI_PRIOR), $at(Pdo::FETCH_ORI_REL, 9),
            $at(Pdo::FETCH_ORI_PRIOR), $at(Pdo::FETCH_ORI_NEXT), $at(Pdo::FETCH_ORI_FIRST)]);
        $scrolled->execute();
        self::assertSame(1, $at(Pdo::FETCH_ORI_NEXT), 'executed again, from the first');
        self::assertTrue($scrolled->closeCursor());
        $forward = $db->prepare('SELECT N FROM SC_STAFF ORDER BY N');
        $forward->execute();
        self::assertFailure('TB910', -910, static fn(): mixed => $forward->fetch(Pdo::FETCH_NUM, Pdo::FETCH_ORI_LAST));
        $db->close();
    }

    /**
     * Verifies: [PROTOCOL Execute 'E'] [PROTOCOL Fetch 'F'] [PROTOCOL Close 'C']:
     * a transaction's end, COMMIT or ROLLBACK, closes every cursor opened in
     * it, forward or scrollable: a Fetch of it after fails with 24000, and so
     * does its Close; an Execute of its statement opens it anew, with no
     * Close before it.
     *
     * @throws TurborelException never from the statements that succeed
     */
    #[Test]
    public function aTransactionsEndClosesItsCursors(): void
    {
        $connection = self::staff();
        $all = $connection->prepare('SELECT N FROM SC_STAFF ORDER BY N');
        foreach ([[false, 'COMMIT'], [true, 'COMMIT'], [false, 'ROLLBACK'], [true, 'ROLLBACK']] as [$scroll, $end]) {
            self::assertSame([[1]], self::numbers($connection->openCursor($all, [], 1, 0, $scroll)->rows));
            $connection->query($end);
            self::assertFailure('24000', -501, static fn() => $connection->fetch($all, 1));
            self::assertFailure('24000', -501, static fn() => $connection->close($all));
            self::assertSame([[1]], self::numbers($connection->openCursor($all, [], 1, 0, $scroll)->rows), "opened anew after {$end}");
            $connection->close($all);
        }
        $connection->terminate();
    }

    /**
     * Verifies: [CLIENT Prepared statements] [PROTOCOL Execute 'E'] [DESIGN] D2:
     * the standard API's scrollable statement executed again after its
     * transaction's end, by commit or rollBack, runs from its first row; a
     * fetch of the cursor the end closed fails with 24000.
     *
     * @throws TurborelException never from the statements that succeed
     */
    #[Test]
    public function aScrollableStatementRunsAgainAfterItsTransactionEnds(): void
    {
        self::staff()->terminate();
        $db = new PdoConnection('turborel://ann@127.0.0.1:' . LiveServer::PORT . '/?tls_mode=disable');
        $scrolled = $db->prepare('SELECT N FROM SC_STAFF ORDER BY N', [Pdo::ATTR_CURSOR => Pdo::CURSOR_SCROLL]);
        $first = static function (int $orientation, int $offset = 0) use ($scrolled): int {
            $row = $scrolled->fetch(Pdo::FETCH_NUM, $orientation, $offset);

            return \is_array($row) ? self::number($row[0] ?? null) : -1;
        };
        $db->beginTransaction();
        $scrolled->execute();
        self::assertSame(5, $first(Pdo::FETCH_ORI_LAST));
        $db->commit();
        self::assertFailure('24000', -501, static fn(): int => $first(Pdo::FETCH_ORI_FIRST));
        $scrolled->execute();
        self::assertSame(1, $first(Pdo::FETCH_ORI_NEXT), 'executed again after COMMIT');
        $db->beginTransaction();
        $db->rollBack();
        $scrolled->execute();
        self::assertSame(3, $first(Pdo::FETCH_ORI_ABS, 3), 'and after ROLLBACK');
        $db->close();
    }

    /**
     * A connection as ANN whose table SC_STAFF holds N 1 to 5, made once a run.
     *
     * @throws TurborelException never from the statements
     */
    private static function staff(): Connection
    {
        $connection = self::owner();
        if (!self::$made) {
            self::$made = true;
            $connection->query('CREATE TABLE SC_STAFF (N INTEGER)');
            $connection->query('INSERT INTO SC_STAFF VALUES (1), (2), (3), (4), (5)');
        }
        $connection->query('COMMIT');

        return $connection;
    }

    /**
     * Each row's one value as an integer.
     *
     * @param list<list<mixed>> $rows
     *
     * @return list<list<int>>
     */
    private static function numbers(array $rows): array
    {
        return array_map(static fn(array $row): array => [self::number($row[0] ?? null)], $rows);
    }

    /** `$value`, an integer, its digits or an Exact of them, as an integer; -1 of anything else. */
    private static function number(mixed $value): int
    {
        if ($value instanceof Exact) {
            $value = $value->units;
        }

        return \is_int($value) || (\is_string($value) && ctype_digit($value)) ? (int) $value : -1;
    }
}
