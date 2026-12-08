<?php

declare(strict_types=1);

namespace Turborel\Tests\Unit\Session;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\Test;
use Turborel\Internal\Codec\Frames;
use Turborel\Internal\Codec\Kind;
use Turborel\Internal\Codec\Writer;
use Turborel\Session\Connection;
use Turborel\Session\Trust;
use Turborel\Tests\Support\CodecTestCase;
use Turborel\TurborelException;

/**
 * The server's failures of a statement, played by the test: each given
 * whole, the connection kept, the transaction as the failure leaves it,
 * and the statement never sent again.
 */
#[CoversNamespace('Turborel\Session')]
#[CoversNamespace('Turborel\Internal')]
#[CoversNamespace('Turborel\Statements')]
#[CoversClass(TurborelException::class)]
final class ServerFailuresTest extends CodecTestCase
{
    /**
     * Verifies: [PROTOCOL Errors and notices] [PROTOCOL Error 'E']: class 40
     * (40000, 40001, 40002) ends the transaction, none active whatever the
     * Error's flag says; TB911 keeps it active; TB918, TB910, TB912, TB914,
     * TB915 and TB916 are given whole, never of class 08; class 25 (25000,
     * 25001, 25006, 25007 of a transaction over ranges) leaves the
     * transaction as the Error's active flag says;
     * a statement's class 28 of another SQLCODE than -919, 28T02 of -104 and
     * the 28000 of SET SESSION AUTHORIZATION, keeps the connection
     * (Turborel's RULES.md D3720), and so does 53100 of a statement.
     * Each keeps the connection, and the statement is sent once alone.
     *
     * @throws TurborelException never from writing the server's end
     */
    #[Test]
    public function eachFailureIsGivenWholeAndNeverRetried(): void
    {
        $cases = [['40000', -913, true, false], ['40001', -913, true, false], ['40002', -913, false, false], ['TB911', -911, true, true],
            ['TB918', -918, true, true], ['TB910', -910, false, false], ['TB912', -912, true, true], ['TB914', -914, false, false],
            ['TB915', -915, true, true], ['TB916', -916, false, false], ['25000', -918, true, true], ['25001', -918, true, true], ['25006', -917, false, false], ['28T02', -104, true, true], ['28000', -104, true, true], ['25007', -918, true, true], ['53100', -918, true, true]];
        foreach ($cases as [$sqlstate, $sqlcode, $flag, $active]) {
            [$client, $server] = self::sockets();
            $ready = Frames::frame(Kind::READY, self::writer()->string('ANN')->raw(str_repeat('k', 16))->strings([])->string('turborel 0.1.0')->bytesWritten());
            $error = Frames::frame(Kind::ERROR, (new Writer())->u32($sqlcode & 0xFFFF_FFFF)->string($sqlstate)->string("refused {$sqlstate}")->flag(false)->flag(false)->flag($flag)->bytesWritten());
            fwrite($server, $ready . $error);
            $connection = Connection::open($client, 'ann', new Trust());
            try {
                $connection->query('VALUES 1');
                self::fail($sqlstate);
            } catch (TurborelException $failure) {
                self::assertSame([$sqlstate, $sqlcode, "refused {$sqlstate}", false], [$failure->getSqlState(), $failure->getSqlCode(), $failure->getMessage(), $failure->endsConnection()]);
            }
            self::assertSame([false, $active], [$connection->isLost(), $connection->inTransaction()], $sqlstate);
            $connection->wire()->stream->close();
            self::assertSame(1, substr_count((string) stream_get_contents($server), 'VALUES 1'), "{$sqlstate}: sent once alone");
            fclose($server);
        }
    }

    /**
     * Verifies: [PROTOCOL Errors and notices] [PROTOCOL Error 'E']: a user
     * dropped while its session is open, answered 28000 of SQLCODE -919,
     * loses the connection, every later request failing with that failure:
     * class 28 ends it exactly when its SQLCODE is -919 (Turborel's RULES.md
     * D3720).
     *
     * @throws TurborelException never from writing the server's end
     */
    #[Test]
    public function aDroppedUserLosesTheConnection(): void
    {
        [$client, $server] = self::sockets();
        $ready = Frames::frame(Kind::READY, self::writer()->string('ANN')->raw(str_repeat('k', 16))->strings([])->string('turborel 0.1.0')->bytesWritten());
        $dropped = Frames::frame(Kind::ERROR, (new Writer())->u32(-919 & 0xFFFF_FFFF)->string('28000')->string('the user ANN is dropped')->flag(false)->flag(false)->flag(false)->bytesWritten());
        fwrite($server, $ready . $dropped);
        stream_socket_shutdown($server, \STREAM_SHUT_WR);
        $connection = Connection::open($client, 'ann', new Trust());
        self::assertFailure('28000', -919, static fn() => $connection->query('VALUES 1'));
        self::assertTrue($connection->isLost());
        self::assertFailure('28000', -919, static fn() => $connection->query('VALUES 2'));
        self::assertSame(0, substr_count((string) stream_get_contents($server), 'VALUES 2'), 'nothing sent after it');
        fclose($server);
    }

    /**
     * Verifies: [PROTOCOL ChangeUser 'U']: a ChangeUser refused fails the
     * connection whatever its SQLSTATE: 0P000, a role not granted, as 28000
     * of credentials refused; every later request fails with the refusal,
     * nothing sent after it.
     *
     * @throws TurborelException never from writing the server's end
     */
    #[Test]
    public function aChangeUserRefusedFailsTheConnection(): void
    {
        foreach ([['0P000', -104], ['28000', -919], ['42000', -103]] as [$sqlstate, $sqlcode]) {
            [$client, $server] = self::sockets();
            $ready = Frames::frame(Kind::READY, self::writer()->string('ANN')->raw(str_repeat('k', 16))->strings(['change-user'])->string('turborel 0.1.0')->bytesWritten());
            $refused = Frames::frame(Kind::ERROR, (new Writer())->u32($sqlcode & 0xFFFF_FFFF)->string($sqlstate)->string("refused {$sqlstate}")->flag(false)->flag(false)->flag(false)->bytesWritten());
            fwrite($server, $ready . $refused);
            stream_socket_shutdown($server, \STREAM_SHUT_WR);
            $connection = Connection::open($client, 'ann', new Trust());
            self::assertFailure($sqlstate, $sqlcode, static fn() => $connection->changeUser('bob', new Trust(), 'PHP_NOPE'));
            self::assertTrue($connection->isLost(), $sqlstate);
            self::assertFailure($sqlstate, $sqlcode, static fn() => $connection->query('VALUES 1'));
            self::assertSame(0, substr_count((string) stream_get_contents($server), 'VALUES 1'), "{$sqlstate}: nothing sent after it");
            fclose($server);
        }
    }
}
