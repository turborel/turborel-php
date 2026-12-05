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
use Turborel\Session\Offer;
use Turborel\Session\Trust;
use Turborel\Settings\Options;
use Turborel\Settings\Settings;
use Turborel\Tests\Support\CodecTestCase;
use Turborel\Tests\Support\PlayedServer;
use Turborel\TurborelException;

/**
 * Opening a connection against a server played by the test: a refusal
 * before Hello, a Notice before Ready, Hello's database and role, and a
 * refusal not to be retried, which ends the connecting.
 */
#[CoversNamespace('Turborel\Session')]
#[CoversNamespace('Turborel\Settings')]
#[CoversNamespace('Turborel\Internal')]
#[CoversClass(TurborelException::class)]
final class OpeningTest extends CodecTestCase
{
    /**
     * Verifies: [PROTOCOL A refusal before Hello] [PROTOCOL Opening a connection] [PROTOCOL The end of a connection]:
     * a server that refuses before it reads Hello, past its connections or
     * as it takes TCP over TLS alone and the client is in the clear, writes
     * one Error, then
     * reads until the client closes; the client gives the Error (08004) and
     * closes. A Hello that cannot be written, the server gone, reads one
     * frame first, and with none to read gives the write's failure, 08006.
     *
     * @throws TurborelException never from writing the server's end
     */
    #[Test]
    public function aRefusalBeforeHelloIsGivenAsTheServerSentIt(): void
    {
        [$client, $server] = self::sockets();
        fwrite($server, self::error('08004', -919, 'too many connections'));

        try {
            Connection::open($client, 'ann', new Trust());
            self::fail('refused before Hello');
        } catch (TurborelException $refused) {
            self::assertSame(['08004', -919, 'too many connections'], [$refused->getSqlState(), $refused->getSqlCode(), $refused->getMessage()]);
        }
        // As the server does, the refusing end reads until the client closes, so no reset drops its Error.
        self::assertStringStartsWith('H', (string) stream_get_contents($server));
        fclose($server);
        [$client, $server] = self::sockets();
        fclose($server);
        self::assertConnectionFails(static fn(): Connection => Connection::open($client, 'ann', new Trust()));
    }

    /**
     * Verifies: [PROTOCOL Opening a connection] [PROTOCOL Errors and notices] [PROTOCOL Hello 'H'] [PROTOCOL The tail]:
     * a Notice of 01T03, the user's default role passed over, before Ready
     * is kept for the program; Hello names its database, tag 21, and its
     * role, tag 22, after its attributes.
     *
     * @throws TurborelException never from writing the server's end
     */
    #[Test]
    public function aNoticeBeforeReadyIsKeptAndHelloNamesItsDatabaseAndRole(): void
    {
        [$client, $server] = self::sockets();
        $notice = Frames::frame(Kind::NOTICE, self::writer()->string('01T03')->string('the default role CLERK is granted no more')->u8(7)->string('WARNING')->bytesWritten());
        $ready = Frames::frame(Kind::READY, self::writer()->string('ANN')->raw(str_repeat('k', 16))->strings(['database', 'role'])->string('turborel 0.1.0')->bytesWritten());
        fwrite($server, $notice . $ready);
        $connection = Connection::open($client, 'ann', new Trust(), (new Offer(['database', 'role']))->database('SALES')->role('CLERK'));
        $taken = array_map(static fn($notice): array => [$notice->sqlState, $notice->severity()], $connection->takeNotices());
        self::assertSame([['01T03', 'WARNING']], $taken);
        $hello = (string) fread($server, 4096);
        self::assertStringEndsWith("\x15\x05\x00\x00\x00SALES\x16\x05\x00\x00\x00CLERK", $hello);
    }

    /**
     * Verifies: [PROTOCOL A refusal not to be retried] [PROTOCOL Errors and notices] [CLIENT Several servers]:
     * 08T01 in place of Ready ends the connecting at once, given whole as the
     * server told it, the next host never tried. Skipped where PHP has no
     * pcntl to play the server.
     *
     * @throws TurborelException never from the listeners
     */
    #[Test]
    public function aRefusalNotToBeRetriedEndsTheConnecting(): void
    {
        if (!PlayedServer::possible()) {
            self::markTestSkipped('PHP has no pcntl here');
        }
        [$first, $firstPort] = PlayedServer::listener();
        [$second, $secondPort] = PlayedServer::listener();
        PlayedServer::serve($first, [PlayedServer::error('08T01', -919, 'The account is suspended. Call support to restore it.')]);
        $options = (new Options())->set(Options::HOST, "127.0.0.1:{$firstPort},127.0.0.1:{$secondPort}")->set(Options::USER, 'ann')
            ->set(Options::TLS_MODE, 'disable')->set(Options::PASSFILE, '/no/such/passfile')->set(Options::CONNECT_TIMEOUT, '5');
        try {
            Settings::resolveIn($options, static fn(string $name): ?string => null)->connect();
            self::fail('refused, not to be retried');
        } catch (TurborelException $refused) {
            self::assertSame(['08T01', -919, 'The account is suspended. Call support to restore it.'], [$refused->getSqlState(), $refused->getSqlCode(), $refused->getMessage()]);
        }
        $read = [$second];
        [$write, $except] = [[], []];
        self::assertSame(0, stream_select($read, $write, $except, 0), 'the second host was never tried');
        fclose($first);
        fclose($second);
        PlayedServer::reap();
    }

    /**
     * Verifies: [PROTOCOL The tail] [CLIENT What a connection asks for]:
     * connection attributes past the protocol's bounds, more than 32, a name
     * empty or past 64 bytes, or a value past 1024, refuse the connection
     * before Hello is sent (SQLSTATE 08001), nothing written.
     *
     * @throws TurborelException never from the sockets
     */
    #[Test]
    public function attributesPastTheirBoundsAreRefusedBeforeHello(): void
    {
        $offers = [new Offer([], array_fill(0, 33, ['a', 'b'])), (new Offer())->attribute('', 'v'), (new Offer())->attribute(str_repeat('n', 65), 'v'),
            (new Offer())->attribute('application', str_repeat('v', 1025))];
        foreach ($offers as $offer) {
            [$client, $server] = self::sockets();
            self::assertFailure('08001', -919, static fn(): Connection => Connection::open($client, 'ann', new Trust(), $offer));
            self::assertSame('', (string) stream_get_contents($server), 'nothing sent');
            fclose($server);
        }
    }

    /**
     * An Error frame of `$sqlstate`, `$sqlcode` and `$message`.
     *
     * @throws TurborelException never, the fields being in range
     */
    private static function error(string $sqlstate, int $sqlcode, string $message): string
    {
        return Frames::frame(Kind::ERROR, (new Writer())->u32($sqlcode & 0xFFFF_FFFF)->string($sqlstate)->string($message)->flag(false)->flag(false)->flag(false)->bytesWritten());
    }
}
