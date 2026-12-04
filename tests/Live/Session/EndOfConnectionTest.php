<?php

declare(strict_types=1);

namespace Turborel\Tests\Live\Session;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\Test;
use Turborel\Internal\Codec\FrameHeader;
use Turborel\Internal\Codec\Replies;
use Turborel\Internal\Codec\Reply\Error;
use Turborel\Internal\Codec\Request\Answer;
use Turborel\Internal\Codec\Request\Hello;
use Turborel\Internal\Codec\Request\Ping;
use Turborel\Internal\Codec\Request\Terminate;
use Turborel\Internal\Transport\Opener;
use Turborel\Session\Connection;
use Turborel\Session\Target;
use Turborel\Session\Trust;
use Turborel\Tests\Support\LiveTestCase;
use Turborel\TurborelException;

/**
 * How the server ends a connection with requests in flight behind its
 * last reply: the client reads that reply, then the end of the stream.
 */
#[CoversNamespace('Turborel\Session')]
#[CoversNamespace('Turborel\Internal')]
#[CoversClass(TurborelException::class)]
final class EndOfConnectionTest extends LiveTestCase
{
    /** How many Pings are sent behind the last request: some kilobytes, under the 64 KiB the server reads. */
    private const int BEHIND = 500;

    /**
     * Verifies: [PROTOCOL The end of a connection] [PROTOCOL Terminate 'X']:
     * a Terminate with requests pipelined behind it ends the session; no
     * request after it is answered, and the stream ends with no reset.
     *
     * @throws TurborelException never, the stream ending
     */
    #[Test]
    public function aTerminateWithRequestsBehindItEndsQuietly(): void
    {
        $connection = self::owner();
        $connection->wire()->sendBytes((new Terminate())->encode() . str_repeat((new Ping())->encode(), self::BEHIND));
        $connection->wire()->stream->bound(5.0);
        self::assertSame('', $connection->wire()->stream->rest(1 << 20), 'nothing answered after the Terminate');
        $connection->wire()->stream->close();
    }

    /**
     * Verifies: [PROTOCOL The end of a connection] [PROTOCOL Errors and notices]:
     * an Answer out of turn, with Pings pipelined behind it, fails the
     * connection with the server's Error (08006), read whole before the
     * end of the stream; each request after it fails as lost by that Error.
     *
     * @throws TurborelException never from the Error read
     */
    #[Test]
    public function aFatalErrorWithRequestsBehindItIsGivenAsSent(): void
    {
        $connection = self::owner();
        $wire = $connection->wire();
        $wire->sendBytes((new Answer(''))->encode() . str_repeat((new Ping())->encode(), self::BEHIND));
        $reply = $wire->receive();
        self::assertInstanceOf(Error::class, $reply);
        $failure = $wire->failed(TurborelException::fromServer($reply->failure));
        self::assertSame(['08006', -919], [$failure->getSqlState(), $failure->getSqlCode()]);
        self::assertStringNotContainsString('cannot receive', $failure->getMessage(), "the server's own message");
        self::assertTrue($wire->isLost());
        try {
            $wire->send(new Ping());
            self::fail('lost');
        } catch (TurborelException $lost) {
            self::assertSame($failure, $lost);
        }
    }

    /**
     * Verifies: [PROTOCOL The end of a connection] [PROTOCOL A refusal before Hello]:
     * a server that takes TCP over TLS alone refuses a client in the clear
     * before Hello with one Error, 08004 and its own message, which the
     * client reads, then the end of the stream, with Pings behind its Hello.
     *
     * @throws TurborelException never from the raw exchange
     */
    #[Test]
    public function aServerOfTlsAloneRefusesAClientInTheClear(): void
    {
        $target = Target::tcp('127.0.0.1', self::server()->tlsAlonePort());
        try {
            Connection::connect($target, 'ann', new Trust());
            self::fail('refused in the clear');
        } catch (TurborelException $refused) {
            self::assertSame(['08004', -919, 'this server takes TCP connections over TLS only'], [$refused->getSqlState(), $refused->getSqlCode(), $refused->getMessage()]);
        }
        [$stream] = Opener::open($target, 5.0);
        $stream->bound(5.0);
        $stream->write((new Hello('ann', 'trust', '', []))->encode() . str_repeat((new Ping())->encode(), self::BEHIND));
        $header = FrameHeader::decode($stream->read(FrameHeader::SIZE));
        $reply = Replies::decode($header->kind, $stream->read($header->length));
        self::assertSame('08004', $reply instanceof Error ? $reply->failure->sqlstate : null);
        self::assertSame('', $stream->rest(1 << 20), 'the end of the stream, not a reset');
        $stream->close();
    }
}
