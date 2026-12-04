<?php

declare(strict_types=1);

namespace Turborel\Tests\Live\Session;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\Test;
use Turborel\Session\Connection;
use Turborel\Session\Offer;
use Turborel\Session\Scram;
use Turborel\Session\Trust;
use Turborel\Tests\Server\LiveServer;
use Turborel\Tests\Support\LiveTestCase;
use Turborel\TurborelException;

/**
 * The database and the role a connection opens with, a default role
 * passed over, and what a read-only database tells.
 */
#[CoversNamespace('Turborel\Session')]
#[CoversNamespace('Turborel\Internal')]
#[CoversNamespace('Turborel\Statements')]
#[CoversNamespace('Turborel\Value')]
#[CoversNamespace('Turborel\Type')]
#[CoversClass(TurborelException::class)]
final class RolesTest extends LiveTestCase
{
    /** Whether this run's server has the roles. */
    private static bool $made = false;

    /**
     * Verifies: [PROTOCOL Hello 'H'] [PROTOCOL Capabilities] [PROTOCOL Opening a connection] [PROTOCOL Errors and notices] [PROTOCOL Reset 'W']:
     * with `role`, Hello's role is the session's as it begins, set over the
     * user's default role, which, granted no more, is passed over and told
     * by a Notice of 01T03 before Ready; a Reset sets the role named again,
     * the default passed over told again, and a role named granted no more
     * refuses the Reset (0P000), the connection closed; a role not granted
     * refuses the login (0P000).
     *
     * @throws TurborelException never from the statements
     */
    #[Test]
    public function helloNamesTheRoleTheSessionBeginsWith(): void
    {
        self::roles();
        $bob = self::bob((new Offer())->role('PHP_CLERK'));
        self::assertSame([['01T03', 'WARNING']], array_map(static fn($n): array => [$n->sqlState, $n->severity()], $bob->takeNotices()));
        self::assertSame('PHP_CLERK', self::role($bob));
        $bob->query('COMMIT');
        $bob->query('SET ROLE NONE');
        self::assertNull(self::role($bob));
        $bob->reset();
        self::assertSame('PHP_CLERK', self::role($bob));
        self::assertContains('01T03', array_map(static fn($n): string => $n->sqlState, $bob->takeNotices()), 'the default role passed over again');
        $bob->terminate();
        $temporary = self::bob((new Offer())->role('PHP_TEMP'));
        $owner = self::owner();
        $owner->setAutocommit(true);
        $owner->query('REVOKE PHP_TEMP FROM BOB RESTRICT');
        $owner->terminate();
        self::assertFailure('0P000', -104, static fn() => $temporary->reset());
        self::assertConnectionFails(static fn() => $temporary->ping());
        self::assertFailure('0P000', -104, static fn(): Connection => self::bob((new Offer())->role('PHP_NOPE')));
    }

    /**
     * Verifies: [PROTOCOL ChangeUser 'U'] [PROTOCOL The tail] [CLIENT Controlling the session]:
     * the new session begins with the new user's default role, not the role
     * Hello named; with the role ChangeUser names, which a Reset
     * after sets again; a role not granted refuses it (0P000), which fails
     * the connection.
     *
     * @throws TurborelException never from the accepted change
     */
    #[Test]
    public function changeUserNamesTheNewSessionsRole(): void
    {
        self::roles();
        $connection = Connection::connect(self::socket(), 'ann', new Trust());
        $hellos = self::bob((new Offer())->role('PHP_CLERK'));
        $hellos->changeUser('bob', new Scram(LiveServer::BOB_PASSWORD));
        self::assertNull(self::role($hellos), "the new user's default role, not Hello's");
        $hellos->terminate();
        $connection->changeUser('bob', new Scram(LiveServer::BOB_PASSWORD), 'PHP_CLERK');
        self::assertSame(['BOB', 'PHP_CLERK'], [$connection->authorization(), self::role($connection)]);
        $connection->reset();
        self::assertSame('PHP_CLERK', self::role($connection));
        self::assertFailure('0P000', -104, static fn() => $connection->changeUser('bob', new Scram(LiveServer::BOB_PASSWORD), 'PHP_NOPE'));
        self::assertTrue($connection->isLost());
    }

    /**
     * Verifies: [PROTOCOL Hello 'H'] [PROTOCOL Capabilities] [PROTOCOL Status 'T']:
     * with `database`, a database the server does not serve refuses the
     * login (08004); the default served by its name, or by none, opens;
     * under DATABASE.READ_ONLY a session is told SERVER_READ_ONLY YES.
     *
     * @throws TurborelException never from the statements
     */
    #[Test]
    public function helloNamesTheDatabaseItOpens(): void
    {
        self::assertFailure('08004', -919, static fn(): Connection => Connection::connect(self::tcp(), 'ann', new Trust(), null, (new Offer())->database('PHP_NO_SUCH')));
        $owner = self::owner();
        $owner->setAutocommit(true);
        $owner->query("SET DATABASE DATABASE.READ_ONLY = 'ON'");
        try {
            $reader = self::owner();
            self::assertSame('YES', $reader->setting('SERVER_READ_ONLY'));
            $reader->terminate();
        } finally {
            $owner->query("SET DATABASE DATABASE.READ_ONLY = 'OFF'");
        }
        $owner->terminate();
    }

    /**
     * The roles PHP_CLERK, PHP_GONE and PHP_TEMP, each granted to BOB, PHP_GONE his default role, then revoked: made once a run.
     *
     * @throws TurborelException never from the statements
     */
    private static function roles(): void
    {
        if (self::$made) {
            return;
        }
        self::$made = true;
        $owner = self::owner();
        $owner->setAutocommit(true);
        foreach (['CREATE ROLE PHP_CLERK', 'CREATE ROLE PHP_GONE', 'CREATE ROLE PHP_TEMP', 'GRANT PHP_CLERK TO BOB', 'GRANT PHP_GONE TO BOB', 'GRANT PHP_TEMP TO BOB', 'ALTER USER BOB DEFAULT ROLE PHP_GONE', 'REVOKE PHP_GONE FROM BOB RESTRICT'] as $statement) {
            $owner->query($statement);
        }
        $owner->terminate();
    }

    /**
     * BOB's connection, asking for what `$offer` asks.
     *
     * @throws TurborelException the refusal
     */
    private static function bob(Offer $offer): Connection
    {
        return Connection::connect(self::socket(), 'bob', new Scram(LiveServer::BOB_PASSWORD), null, $offer);
    }

    /**
     * The session's CURRENT_ROLE, none of no role.
     *
     * @throws TurborelException never
     */
    private static function role(Connection $connection): ?string
    {
        $role = $connection->query('VALUES CURRENT_ROLE')->rows[0][0] ?? null;

        return \is_string($role) ? $role : null;
    }
}
