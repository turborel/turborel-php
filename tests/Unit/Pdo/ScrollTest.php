<?php

declare(strict_types=1);

namespace Turborel\Tests\Unit\Pdo;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\Test;
use Turborel\Internal\Codec\Frames;
use Turborel\Internal\Codec\Kind;
use Turborel\Internal\Codec\Request\Extras;
use Turborel\Internal\Codec\Request\Fetch;
use Turborel\Internal\Pdo\Scrolling;
use Turborel\Pdo\Pdo;
use Turborel\Session\Connection;
use Turborel\Session\Trust;
use Turborel\Statements\Orientation;
use Turborel\Statements\Statement;
use Turborel\Tests\Support\CodecTestCase;
use Turborel\TurborelException;

/**
 * Scrollable cursors without a server: each orientation's bytes, a
 * scrollable cursor asked of a server that granted no `scroll`, and the
 * standard API's scrolling through rows read whole.
 */
#[CoversNamespace('Turborel\Statements')]
#[CoversNamespace('Turborel\Session')]
#[CoversNamespace('Turborel\Internal')]
#[CoversNamespace('Turborel\Pdo')]
#[CoversClass(TurborelException::class)]
final class ScrollTest extends CodecTestCase
{
    /**
     * Verifies: [PROTOCOL Fetch 'F'] [PROTOCOL The tail] [PROTOCOL Execute 'E']:
     * Fetch's tag 24 is a byte, 1 PRIOR, 2 FIRST, 3 LAST, 4 ABSOLUTE and
     * 5 RELATIVE, and of ABSOLUTE and RELATIVE an `i64 as u64` after it,
     * after the cursor's number, tag 3, if any; Execute's tag 23 carries
     * nothing, after tag 3.
     *
     * @throws TurborelException never, the fields being in range
     */
    #[Test]
    public function eachOrientationIsWrittenAsTheTailSays(): void
    {
        $tail = static fn(Fetch $fetch): string => bin2hex(substr($fetch->encode(), 5 + 8));
        self::assertSame(['1801', '1802', '1803', '1804ffffffffffffffff', '18050300000000000000', '0302000000', '03020000001803'], [
            $tail(new Fetch(1, 1, 0, Orientation::prior())), $tail(new Fetch(1, 1, 0, Orientation::first())),
            $tail(new Fetch(1, 1, 0, Orientation::last())), $tail(new Fetch(1, 1, 0, Orientation::absolute(-1))),
            $tail(new Fetch(1, 1, 0, Orientation::relative(3))), $tail(new Fetch(1, 1, 2)), $tail(new Fetch(1, 1, 2, Orientation::last())),
        ]);
        $writer = self::writer();
        (new Extras([], 2, true))->writeCursor($writer);
        self::assertSame('030200000017', bin2hex($writer->bytesWritten()));
    }

    /**
     * Verifies: [PROTOCOL Capabilities] [CLIENT Prepared statements]: a
     * scrollable cursor, or a Fetch's orientation, asked of a connection not
     * granted `scroll` fails before anything is sent (SQLSTATE 08006).
     *
     * @throws TurborelException never from writing the server's end
     */
    #[Test]
    public function scrollIsAskedOnlyWhereGranted(): void
    {
        [$client, $server] = self::sockets();
        fwrite($server, Frames::frame(Kind::READY, self::writer()->string('ANN')->raw(str_repeat('k', 16))->strings([])->string('turborel 0.1.0')->bytesWritten()));
        $connection = Connection::open($client, 'ann', new Trust());
        $statement = new Statement(1, [], []);
        self::assertConnectionFails(static fn() => $connection->openCursor($statement, [], 1, 0, true));
        self::assertFalse($connection->has('scroll'));
        fclose($server);
    }

    /**
     * Verifies: [CLIENT Prepared statements] [DESIGN] D2: the standard API's
     * scrollable cursor over rows read whole, where `scroll` is not granted,
     * moves as the server's does: NEXT and PRIOR one row, FIRST and LAST,
     * ABSOLUTE from 1 or from the last if negative, 0 before the first,
     * RELATIVE on or back; a move off either end stands just past it.
     *
     * @throws TurborelException never, each orientation being taken
     */
    #[Test]
    public function rowsReadWholeAreScrolledAsTheServersCursor(): void
    {
        $moves = [
            [Pdo::FETCH_ORI_NEXT, 0, 0, 1], [Pdo::FETCH_ORI_PRIOR, 0, 1, 0], [Pdo::FETCH_ORI_PRIOR, 0, 0, 0], [Pdo::FETCH_ORI_FIRST, 0, 3, 1],
            [Pdo::FETCH_ORI_LAST, 0, 0, 3], [Pdo::FETCH_ORI_ABS, 2, 0, 2], [Pdo::FETCH_ORI_ABS, -1, 0, 3], [Pdo::FETCH_ORI_ABS, -3, 0, 1],
            [Pdo::FETCH_ORI_ABS, 0, 2, 0], [Pdo::FETCH_ORI_ABS, 9, 0, 4], [Pdo::FETCH_ORI_REL, 2, 1, 3], [Pdo::FETCH_ORI_REL, -5, 3, 0],
            [Pdo::FETCH_ORI_NEXT, 0, 4, 4],
        ];
        foreach ($moves as [$orientation, $offset, $at, $to]) {
            self::assertSame($to, Scrolling::place($orientation, $offset, $at, 3), "{$orientation} {$offset} from {$at}");
        }
        self::assertFailure('TB910', -910, static fn(): int => Scrolling::place(9, 0, 0, 3));
    }
}
