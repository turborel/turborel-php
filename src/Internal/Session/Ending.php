<?php

declare(strict_types=1);

namespace Turborel\Internal\Session;

use Turborel\Internal\Codec\FrameHeader;
use Turborel\Internal\Codec\Replies;
use Turborel\Internal\Codec\Reply\Error;
use Turborel\Internal\Codec\Reply\Notice;
use Turborel\Internal\Codec\Reply\Pong;
use Turborel\Internal\Codec\Reply\Status;
use Turborel\Internal\Codec\Request\Terminate;
use Turborel\Internal\ConnectionFailure;
use Turborel\Internal\Statements\Querying;
use Turborel\TurborelException;

/**
 * Terminate, as turborel-client sends it [PROTOCOL Terminate 'X']: the
 * session ends, its transaction as SESSION.COMMIT_AT_END says, and the
 * server closes; a commit that fails sends its Error before it closes,
 * which is the failure Terminate gives [CLIENT Connecting].
 *
 * @internal
 */
final class Ending
{
    /**
     * Closes the connection over `$wire`, as PDO and every database API expect: a transaction open rolled back first,
     * whatever SESSION.COMMIT_AT_END says, then the session ended as `terminate` ends it. A ROLLBACK that fails losing
     * the connection is no matter, as nothing then commits.
     *
     * @throws TurborelException the ROLLBACK's failure, the connection kept, its transaction open; Terminate's
     */
    public static function close(Wire $wire, ?float $within): void
    {
        if ($wire->active && !$wire->copying && $wire->lost === null) {
            try {
                (new Querying($wire, false))->query('ROLLBACK');
            } catch (TurborelException $failure) {
                if (!$wire->isLost()) {
                    throw $failure;
                }

                return;
            }
        }
        if (!$wire->isLost()) {
            self::terminate($wire, $within);
        }
    }

    /**
     * Closes the connection over `$wire` as `close` does, as a connection let go of is: any failure passed over, the stream
     * closed whatever came, so no transaction is ever committed by Terminate.
     */
    public static function dropped(Wire $wire, ?float $within): void
    {
        try {
            self::close($wire, $within);
        } catch (TurborelException) {
            // The ROLLBACK, or Terminate, failed: the stream is closed with no Terminate.
        } finally {
            $wire->stream->close();
        }
    }

    /**
     * Ends the session over `$wire`, waiting at most `$within` seconds for the server to close, or as its stream's maker set
     * it if none.
     *
     * @throws TurborelException the failing commit's failure, or SQLSTATE 08006 if the server answers otherwise
     */
    public static function terminate(Wire $wire, ?float $within): void
    {
        $wire->send(new Terminate());
        try {
            if ($within !== null) {
                $wire->stream->bound($within);
            }
            $rest = $wire->stream->rest($wire->maxBody + FrameHeader::SIZE);
        } finally {
            $wire->lostBy(ConnectionFailure::because('the session was terminated'));
        }
        while (\strlen($rest) >= FrameHeader::SIZE) {
            $header = FrameHeader::decode(substr($rest, 0, FrameHeader::SIZE), $wire->maxBody);
            $reply = Replies::decode($header->kind, substr($rest, FrameHeader::SIZE, $header->length));
            if ($reply instanceof Error) {
                throw TurborelException::fromServer($reply->failure);
            }
            if (!$reply instanceof Notice && !$reply instanceof Status && !$reply instanceof Pong) {
                throw ConnectionFailure::because('the server answered Terminate');
            }
            $rest = substr($rest, FrameHeader::SIZE + $header->length);
        }
    }
}
