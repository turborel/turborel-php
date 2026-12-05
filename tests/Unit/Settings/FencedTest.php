<?php

declare(strict_types=1);

namespace Turborel\Tests\Unit\Settings;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\Test;
use Turborel\Settings\Options;
use Turborel\Settings\Settings;
use Turborel\Tests\Support\CodecTestCase;
use Turborel\Tests\Support\PlayedServer;
use Turborel\TurborelException;

/**
 * Servers that serve nothing more, played by child processes: one whose
 * database is fenced, SQLSTATE TBS01, and a member removed from its group,
 * TBR04; each taken for gone, the connection lost, and passed for the next
 * host by the settings that found it so.
 */
#[CoversNamespace('Turborel\Settings')]
#[CoversNamespace('Turborel\Session')]
#[CoversNamespace('Turborel\Internal')]
#[CoversClass(TurborelException::class)]
final class FencedTest extends CodecTestCase
{
    /**
     * Verifies: [PROTOCOL Errors and notices] [CLIENT Several servers]: a
     * login refused with TBS01, SQLCODE -917, passes for the next host, and
     * the settings never connect to that server again on their own; a
     * statement answered TBR04 is given whole and loses the connection,
     * nothing sent after it, and the settings pass that server too, so with
     * both gone none is kept (08001).
     * Skipped where PHP has no pcntl to play the servers.
     *
     * @throws TurborelException never from the connections kept
     */
    #[Test]
    public function aServerServingNothingMoreIsPassedAndNeverTriedAgain(): void
    {
        if (!PlayedServer::possible()) {
            self::markTestSkipped('PHP has no pcntl here');
        }
        [$fenced, $fencedPort] = PlayedServer::listener();
        [$next, $nextPort] = PlayedServer::listener();
        PlayedServer::serve($fenced, [PlayedServer::error('TBS01', -917, 'the database is fenced')]);
        PlayedServer::serve($next, [PlayedServer::ready(), PlayedServer::ready() . PlayedServer::error('TBR04', -917, 'the member was removed from its group')]);
        $settings = Settings::resolveIn((new Options())->set(Options::HOST, "127.0.0.1:{$fencedPort},127.0.0.1:{$nextPort}")->set(Options::USER, 'ann')
            ->set(Options::TLS_MODE, 'disable')->set(Options::PASSFILE, '/no/such/passfile')->set(Options::CONNECT_TIMEOUT, '5'), static fn(string $name): ?string => null);
        $first = $settings->connect();
        self::assertSame('ANN', $first->authorization());
        $first->wire()->stream->close();
        self::assertSame('TBS01', $settings->fences->of("127.0.0.1 (127.0.0.1:{$fencedPort})"));
        $second = $settings->connect();
        try {
            $second->query('VALUES 1');
            self::fail('fenced');
        } catch (TurborelException $refused) {
            self::assertSame(['TBR04', -917, 'the member was removed from its group'], [$refused->getSqlState(), $refused->getSqlCode(), $refused->getMessage()]);
        }
        self::assertTrue($second->isLost());
        self::assertFailure('TBR04', -917, static fn() => $second->query('VALUES 1'));
        self::assertSame('TBR04', $settings->fences->of("127.0.0.1 (127.0.0.1:{$nextPort})"));
        self::assertFailure('08001', -919, static fn() => $settings->connect());
        fclose($fenced);
        fclose($next);
        PlayedServer::reap();
    }

    /**
     * Verifies: [PROTOCOL Errors and notices] [CLIENT Several servers]: a
     * server is taken for gone by SQLSTATE TBS01 or TBR04 alone, never by
     * SQLCODE -917, which class 25 has too: a backup's 25000 refusal of a
     * change, SQLCODE -917, keeps the connection and the host, which the
     * settings connect to again. Skipped where PHP has no pcntl.
     *
     * @throws TurborelException never from the connections kept
     */
    #[Test]
    public function aBackupsRefusalOfAChangeKeepsItsHost(): void
    {
        if (!PlayedServer::possible()) {
            self::markTestSkipped('PHP has no pcntl here');
        }
        [$backup, $port] = PlayedServer::listener();
        PlayedServer::serve($backup, [PlayedServer::ready() . PlayedServer::error('25000', -917, 'a backup takes no change'), PlayedServer::ready()]);
        $settings = Settings::resolveIn((new Options())->set(Options::HOST, "127.0.0.1:{$port}")->set(Options::USER, 'ann')->set(Options::TLS_MODE, 'disable')
            ->set(Options::PASSFILE, '/no/such/passfile')->set(Options::CONNECT_TIMEOUT, '5'), static fn(string $name): ?string => null);
        $first = $settings->connect();
        self::assertFailure('25000', -917, static fn() => $first->query('INSERT INTO T VALUES (1)'));
        self::assertSame([false, null], [$first->isLost(), $settings->fences->of("127.0.0.1 (127.0.0.1:{$port})")]);
        $first->wire()->stream->close();
        $again = $settings->connect();
        self::assertSame('ANN', $again->authorization(), 'the host is connected to again');
        $again->wire()->stream->close();
        fclose($backup);
        PlayedServer::reap();
    }
}
