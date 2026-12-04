<?php

declare(strict_types=1);

namespace Turborel\Tests\Unit\Session;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\Test;
use Turborel\Internal\Codec\Frames;
use Turborel\Internal\Codec\Kind;
use Turborel\Internal\Codec\Reply\Error;
use Turborel\Internal\Codec\Request\Ping;
use Turborel\Internal\Codec\Writer;
use Turborel\Tests\Support\CodecTestCase;
use Turborel\TurborelException;

/**
 * The end of a connection against a server played by the test, which
 * closes as turborel's server does: its last reply written, its side shut
 * down, what the client still sends read until the client closes, then
 * closed.
 */
#[CoversNamespace('Turborel\Session')]
#[CoversNamespace('Turborel\Internal')]
#[CoversClass(TurborelException::class)]
final class EndTest extends CodecTestCase
{
    /**
     * Verifies: [PROTOCOL The end of a connection] [PROTOCOL Errors and notices]:
     * an Error that fails the connection, with requests pipelined behind the
     * one it answers, is given as the server sent it, not as 08006; the
     * client reads the end of the stream and closes, and each request after
     * fails as lost by that Error.
     *
     * @throws TurborelException never from writing the server's end
     */
    #[Test]
    public function aFatalErrorWithRequestsBehindItIsGivenAsSent(): void
    {
        [$wire, $server] = self::pair();
        $fatal = (new Writer())->u32(-919 & 0xFFFF_FFFF)->string('08006')->string('an Answer out of turn')->flag(false)->flag(false)->flag(false)->bytesWritten();
        fwrite($server, Frames::frame(Kind::ERROR, $fatal));
        stream_socket_shutdown($server, \STREAM_SHUT_WR);
        $wire->send(new Ping());
        $wire->send(new Ping());
        $reply = $wire->receive();
        self::assertInstanceOf(Error::class, $reply);
        $failure = $wire->failed(TurborelException::fromServer($reply->failure));
        self::assertSame(['08006', -919, 'an Answer out of turn'], [$failure->getSqlState(), $failure->getSqlCode(), $failure->getMessage()]);
        self::assertFalse($wire->stream->waiting(0.0), 'the end read, and the stream closed');
        try {
            $wire->receive();
            self::fail('the connection is lost');
        } catch (TurborelException $lost) {
            self::assertSame($failure, $lost, 'lost by that Error');
        }
        self::assertSame(str_repeat((new Ping())->encode(), 2), (string) stream_get_contents($server), 'the server read what was sent behind');
        fclose($server);
    }
}
