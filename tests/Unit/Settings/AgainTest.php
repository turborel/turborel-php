<?php

declare(strict_types=1);

namespace Turborel\Tests\Unit\Settings;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\Test;
use Turborel\Internal\Settings\Again;
use Turborel\Settings\Options;
use Turborel\Settings\Settings;
use Turborel\Tests\Support\CodecTestCase;
use Turborel\Tests\Support\PlayedServer;
use Turborel\TurborelException;

/**
 * Connecting again to a server whose database is opened again in place,
 * against a server played by a child process that refuses with 08T02 for
 * some rounds, closing as turborel's server does: its reply written, its
 * side shut down, what the client sends read until it closes.
 */
#[CoversNamespace('Turborel\Settings')]
#[CoversNamespace('Turborel\Session')]
#[CoversNamespace('Turborel\Internal')]
#[CoversClass(TurborelException::class)]
final class AgainTest extends CodecTestCase
{
    /**
     * Verifies: [CLIENT Several servers] [PROTOCOL Errors and notices]: a
     * round is made again only if a host refused for a reopen, by its
     * SQLSTATE alone, and the wait ends within the connect timeout; never
     * with no timeout, and never for another refusal. Each wait doubles, or
     * is the round's time if that is longer, and is at least 1 ms, so a
     * round measured as taking no time does not spin.
     */
    #[Test]
    public function aRoundRefusedForAReopenIsMadeAgainWithinTheTimeout(): void
    {
        $reopened = [['a', new TurborelException('busy', '08004', -919)], ['b', new TurborelException('opening', '08T02', -919)]];
        self::assertTrue(Again::again($reopened, 1.0, 1.0, 3.0));
        self::assertFalse(Again::again($reopened, 2.0, 1.0, 3.0), 'the wait would end at the timeout');
        self::assertFalse(Again::again($reopened, 0.0, 0.0, null), 'no bound to keep');
        foreach (['08004', '08T01', '08006'] as $other) {
            self::assertFalse(Again::again([['a', new TurborelException('no', $other, -919)]], 0.0, 0.0, 1.0), $other);
        }
        self::assertSame([0.003, 0.006, 0.02], [Again::pause(0.0, 0.003), Again::pause(0.003, 0.001), Again::pause(0.006, 0.02)]);
        self::assertSame([0.001, 0.002], [Again::pause(0.0, 0.0), Again::pause(Again::pause(0.0, 0.0), 0.0)], 'a round measured as 0 waits at least 1 ms, then doubles');
    }

    /**
     * Verifies: [CLIENT Several servers] [PROTOCOL Errors and notices]: a
     * server refusing with 08T02 for two rounds, then taking the login, is
     * connected to within the connect timeout; with `connect_timeout=0` its
     * first refusal is given; past the timeout, the last refusal is given,
     * no later than the timeout. Skipped where PHP has no pcntl to play the
     * server.
     *
     * @throws TurborelException never from the connection kept
     */
    #[Test]
    public function aServerReopeningIsConnectedToOnceOpen(): void
    {
        if (!PlayedServer::possible()) {
            self::markTestSkipped('PHP has no pcntl here');
        }
        $connection = self::settings(self::serving([self::refused(), self::refused(), PlayedServer::ready()]), '5')->connect();
        self::assertSame('ANN', $connection->authorization());
        $connection->wire()->stream->close();
        self::assertFailure('08T02', -919, static fn() => self::settings(self::serving([self::refused()]), '0')->connect());
        $began = hrtime(true);
        self::assertFailure('08T02', -919, static fn() => self::settings(self::serving(array_fill(0, 20, self::refused())), '1')->connect());
        self::assertLessThan(1.5, (hrtime(true) - $began) / 1e9, 'within the timeout');
        PlayedServer::reap();
    }

    /**
     * The settings of ANN at 127.0.0.1:`$port`, in the clear, of the connect timeout `$timeout`.
     *
     * @throws TurborelException never, the settings being read
     */
    private static function settings(int $port, string $timeout): Settings
    {
        $options = (new Options())->set(Options::HOST, "127.0.0.1:{$port}")->set(Options::USER, 'ann')->set(Options::TLS_MODE, 'disable')
            ->set(Options::PASSFILE, '/no/such/passfile')->set(Options::CONNECT_TIMEOUT, $timeout);

        return Settings::resolveIn($options, static fn(string $name): ?string => null);
    }

    /**
     * Verifies: [CLIENT Several servers] [PROTOCOL Errors and notices]: a
     * login refused with 53100, as the database waits for room under its
     * STORAGE.MAX_BYTES, is no moment's wait: the next host is tried, and
     * no round is made again for it, a refusal for room keeping its host
     * no different from one past a limit.
     * Skipped where PHP has no pcntl.
     *
     * @throws TurborelException never from the connection kept
     */
    #[Test]
    public function aLoginRefusedForRoomPassesToTheNextHostAndIsNotTriedAgain(): void
    {
        if (!PlayedServer::possible()) {
            self::markTestSkipped('PHP has no pcntl here');
        }
        $full = PlayedServer::error('53100', -918, 'the database waits for room under its STORAGE.MAX_BYTES');
        $first = self::serving([$full]);
        $connection = self::twoHosts($first, self::serving([PlayedServer::ready()]))->connect();
        self::assertSame('ANN', $connection->authorization(), 'the next host');
        $connection->wire()->stream->close();
        $began = hrtime(true);
        self::assertFailure('53100', -918, static fn() => self::settings(self::serving([$full, $full]), '5')->connect());
        self::assertLessThan(0.5, (hrtime(true) - $began) / 1e9, 'no round made again for it');
        PlayedServer::reap();
    }

    /**
     * The settings of ANN at 127.0.0.1:`$first` then :`$second`, in the clear, of the connect timeout `$timeout`.
     *
     * @throws TurborelException never, the settings being read
     */
    private static function twoHosts(int $first, int $second, string $timeout = '5'): Settings
    {
        $options = (new Options())->set(Options::HOST, "127.0.0.1:{$first},127.0.0.1:{$second}")->set(Options::USER, 'ann')->set(Options::TLS_MODE, 'disable')
            ->set(Options::PASSFILE, '/no/such/passfile')->set(Options::CONNECT_TIMEOUT, $timeout);

        return Settings::resolveIn($options, static fn(string $name): ?string => null);
    }

    /**
     * The port of a server a child process plays, answering each login in turn with its frames of `$answers`.
     *
     * @param list<string> $answers
     */
    private static function serving(array $answers): int
    {
        [$listener, $port] = PlayedServer::listener();
        PlayedServer::serve($listener, $answers);
        fclose($listener);

        return $port;
    }

    /**
     * A refusal of 08T02, the database opening.
     *
     * @throws TurborelException never, the fields being in range
     */
    private static function refused(): string
    {
        return PlayedServer::error('08T02', -919, 'the database is opening');
    }
}
