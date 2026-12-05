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
 * A commit in doubt against a server played by the test, which answers
 * COMMIT with SQLSTATE 08007 and closes as turborel's server does.
 */
#[CoversNamespace('Turborel\Session')]
#[CoversNamespace('Turborel\Internal')]
#[CoversNamespace('Turborel\Statements')]
#[CoversClass(TurborelException::class)]
final class InDoubtTest extends CodecTestCase
{
    /**
     * Verifies: [PROTOCOL Errors and notices] [PROTOCOL Error 'E']: a COMMIT
     * answered by SQLSTATE 08007, SQLCODE -922, a commit in doubt, is given
     * whole to the program; the driver sends no second COMMIT, nor anything
     * else, as its outcome is unknown.
     *
     * @throws TurborelException never from writing the server's end
     */
    #[Test]
    public function aCommitInDoubtIsGivenWholeAndNeverSentAgain(): void
    {
        [$client, $server] = self::sockets();
        $ready = Frames::frame(Kind::READY, self::writer()->string('ANN')->raw(str_repeat('k', 16))->strings([])->string('turborel 0.1.0')->bytesWritten());
        $message = 'the commit record could not be synced: the transaction is in doubt';
        $doubt = Frames::frame(Kind::ERROR, (new Writer())->u32(-922 & 0xFFFF_FFFF)->string('08007')->string($message)->flag(false)->flag(false)->flag(false)->bytesWritten());
        fwrite($server, $ready . $doubt);
        stream_socket_shutdown($server, \STREAM_SHUT_WR);
        $connection = Connection::open($client, 'ann', new Trust());
        try {
            $connection->query('COMMIT');
            self::fail('in doubt');
        } catch (TurborelException $doubted) {
            self::assertSame(['08007', -922, $message], [$doubted->getSqlState(), $doubted->getSqlCode(), $doubted->getMessage()]);
        }
        self::assertTrue($connection->isLost());
        self::assertFailure('08007', -922, static fn() => $connection->query('COMMIT'));
        $sent = (string) stream_get_contents($server);
        self::assertSame(1, substr_count($sent, 'COMMIT'), 'one COMMIT sent, never again');
        fclose($server);
    }
}
