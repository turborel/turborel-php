<?php

declare(strict_types=1);

namespace Turborel\Tests\Unit\Session;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\Test;
use Turborel\Session\Canceller;
use Turborel\Session\Connection;
use Turborel\Session\Target;
use Turborel\Session\Trust;
use Turborel\Tests\Support\CodecTestCase;
use Turborel\Tests\Support\PlayedServer;
use Turborel\TurborelException;

/**
 * A cancel that may arrive late, against a server played by a child
 * process: a Cancel names the session, not a statement, so one that
 * reaches the server after its statement ended would cancel the next.
 */
#[CoversNamespace('Turborel\Session')]
#[CoversNamespace('Turborel\Internal')]
#[CoversClass(TurborelException::class)]
final class LateCancelTest extends CodecTestCase
{
    /**
     * Verifies: [PROTOCOL Cancel 'Z'] [CLIENT Running statements]: a cancel
     * returns once the server has closed its connection, having acted on
     * it, and the connection it cancelled goes on; a cancel the server does
     * not confirm in time may still arrive late, so it fails (08006) and the
     * connection it was for is lost, never running another statement.
     * Skipped where PHP has no pcntl.
     *
     * @throws TurborelException never from the connections made
     */
    #[Test]
    public function aCancelNotConfirmedLosesItsConnection(): void
    {
        if (!PlayedServer::possible()) {
            self::markTestSkipped('PHP has no pcntl here');
        }
        foreach ([['', false], [PlayedServer::HOLD, true]] as [$cancelAnswer, $lost]) {
            [$listener, $port] = PlayedServer::listener();
            // Two servers on one port: the session's, held open, and the cancel's.
            PlayedServer::serve($listener, [PlayedServer::ready()]);
            $connection = Connection::connect(Target::tcp('127.0.0.1', $port), 'ann', new Trust());
            PlayedServer::serve($listener, [$cancelAnswer]);
            fclose($listener);
            $canceller = $connection->canceller() ?? throw new \LogicException('a connection by TCP has a canceller');
            $began = hrtime(true);
            if ($lost) {
                self::assertConnectionFails(static fn() => $canceller->cancel(0.3));
                self::assertLessThan(1.5, (hrtime(true) - $began) / 1e9);
                self::assertTrue($connection->isLost(), 'not confirmed, the connection is never reused');
                self::assertConnectionFails(static fn() => $connection->query('VALUES 1'));
            } else {
                $canceller->cancel(Canceller::CANCEL_WITHIN);
                self::assertFalse($connection->isLost(), 'confirmed, the connection goes on');
            }
            $connection->wire()->stream->close();
        }
        PlayedServer::reap();
    }
}
