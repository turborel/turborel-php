<?php

declare(strict_types=1);

namespace Turborel\Tests\Unit\Pdo;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\Test;
use Turborel\Pdo\Connection;
use Turborel\Tests\Support\CodecTestCase;
use Turborel\Tests\Support\PlayedServer;
use Turborel\TurborelException;

/**
 * The standard API's transaction a server rolls back, played by a child
 * process.
 */
#[CoversNamespace('Turborel\Pdo')]
#[CoversNamespace('Turborel\Session')]
#[CoversNamespace('Turborel\Internal')]
#[CoversNamespace('Turborel\Settings')]
#[CoversClass(TurborelException::class)]
final class RolledBackTest extends CodecTestCase
{
    /**
     * Verifies: [PROTOCOL Errors and notices] [DESIGN] D2: a statement of a
     * transaction begun that fails of class 40, 40001 here, is given whole as
     * TurborelException, PDO having no class of its own for it; the
     * transaction is ended, none active, so commit is refused (TB910), and
     * nothing is run again. Skipped where PHP has no pcntl.
     *
     * @throws TurborelException never from the connection made
     */
    #[Test]
    public function aTransactionRolledBackIsEnded(): void
    {
        if (!PlayedServer::possible()) {
            self::markTestSkipped('PHP has no pcntl here');
        }
        [$listener, $port] = PlayedServer::listener();
        PlayedServer::serve($listener, [PlayedServer::ready() . PlayedServer::error('40001', -913, 'a serialization failure', true)]);
        $db = new Connection("turborel://ann@127.0.0.1:{$port}/?tls_mode=disable&passfile=/no/such/passfile");
        $db->beginTransaction();
        try {
            $db->exec('UPDATE T SET N = 1');
            self::fail('rolled back');
        } catch (TurborelException $failure) {
            self::assertSame(['40001', -913, 'a serialization failure'], [$failure->getSqlState(), $failure->getSqlCode(), $failure->getMessage()]);
        }
        self::assertSame(['40001', false], [$db->errorCode(), $db->inTransaction()]);
        self::assertFailure('TB910', -910, static fn(): bool => $db->commit());
        $db->client()->wire()->stream->close();
        fclose($listener);
        PlayedServer::reap();
    }
}
