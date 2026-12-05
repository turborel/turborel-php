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
     * 25001, 25006) leaves the transaction as the Error's active flag says.
     * Each keeps the connection, and the statement is sent once alone.
     *
     * @throws TurborelException never from writing the server's end
     */
    #[Test]
    public function eachFailureIsGivenWholeAndNeverRetried(): void
    {
        $cases = [['40000', -913, true, false], ['40001', -913, true, false], ['40002', -913, false, false], ['TB911', -911, true, true],
            ['TB918', -918, true, true], ['TB910', -910, false, false], ['TB912', -912, true, true], ['TB914', -914, false, false],
            ['TB915', -915, true, true], ['TB916', -916, false, false], ['25000', -918, true, true], ['25001', -918, true, true], ['25006', -917, false, false]];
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
}
