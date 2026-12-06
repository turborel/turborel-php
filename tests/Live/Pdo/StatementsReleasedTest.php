<?php

declare(strict_types=1);

namespace Turborel\Tests\Live\Pdo;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\Test;
use Turborel\Pdo\Connection;
use Turborel\Pdo\Pdo;
use Turborel\Tests\Server\LiveServer;
use Turborel\Tests\Support\LiveTestCase;
use Turborel\TurborelException;

/**
 * Prepared statements released on the server as the program lets go of
 * them, so a connection that prepares as it goes never holds more than
 * SERVER.MAX_STATEMENTS, 1024.
 */
#[CoversNamespace('Turborel\Pdo')]
#[CoversNamespace('Turborel\Session')]
#[CoversNamespace('Turborel\Internal')]
#[CoversNamespace('Turborel\Statements')]
#[CoversNamespace('Turborel\Settings')]
#[CoversNamespace('Turborel\Value')]
#[CoversNamespace('Turborel\Type')]
#[CoversClass(TurborelException::class)]
final class StatementsReleasedTest extends LiveTestCase
{
    /** More statements than a connection holds at once. */
    private const int MANY = 3000;

    /**
     * Verifies: [CLIENT Prepared statements] [PROTOCOL Deallocate 'D'] [DESIGN] D2:
     * a statement the program lets go of is deallocated on the server: 3000
     * prepared on one connection, each executed and then set to null, or
     * its variable given the next, never meet TB918; so does a scrollable
     * one whose cursor is open.
     *
     * @throws TurborelException never, each statement being released
     */
    #[Test]
    public function aStatementLetGoOfIsReleased(): void
    {
        self::server();
        $db = new Connection('turborel://ann@127.0.0.1:' . LiveServer::PORT . '/?tls_mode=disable');
        $db->exec('CREATE TABLE PR_T (ID INTEGER)');
        for ($i = 1; $i <= self::MANY; ++$i) {
            $st = $db->prepare('INSERT INTO PR_T (ID) VALUES (?)');
            $st->execute([$i]);
            $st = null;
        }
        for ($i = 1; $i <= self::MANY; ++$i) {
            $st = $db->prepare('SELECT COUNT(*) FROM PR_T WHERE ID = ?');
            $st->execute([$i]);
        }
        for ($i = 1; $i <= 1100; ++$i) {
            $scrolled = $db->prepare('SELECT ID FROM PR_T ORDER BY ID', [Pdo::ATTR_CURSOR => Pdo::CURSOR_SCROLL]);
            $scrolled->execute();
            $scrolled->fetch(Pdo::FETCH_NUM, Pdo::FETCH_ORI_LAST);
        }
        $count = $db->query('SELECT COUNT(*) FROM PR_T')->fetchColumn();
        self::assertSame((string) self::MANY, \is_scalar($count) || $count instanceof \Stringable ? (string) $count : '');
        $db->close();
    }
}
