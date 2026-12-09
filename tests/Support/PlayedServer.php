<?php

declare(strict_types=1);

namespace Turborel\Tests\Support;

use Turborel\Internal\Codec\Frames;
use Turborel\Internal\Codec\Kind;
use Turborel\Internal\Codec\Writer;
use Turborel\TurborelException;

/**
 * A server played by a child process for a test, on a TCP port of the
 * loopback's own (RULES.md R-TEST-1): each connection in turn is read
 * once, answered by its frames, and closed as turborel's server closes,
 * its side shut down and what the client sends read until it closes.
 * Where PHP has no pcntl, the test that plays one is skipped.
 */
final class PlayedServer
{
    /** An answer of nothing, the connection held two seconds before it is closed. */
    public const string HOLD = "\0hold";

    /**
     * Whether a server can be played here.
     */
    public static function possible(): bool
    {
        return \function_exists('pcntl_fork') && \function_exists('posix_kill');
    }

    /**
     * A listener on a port of the loopback's own, and its port.
     *
     * @return array{resource, int}
     */
    public static function listener(): array
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        if (!\is_resource($listener)) {
            throw new \RuntimeException('no port of the loopback is free');
        }

        return [$listener, (int) substr((string) strrchr((string) stream_socket_get_name($listener, false), ':'), 1)];
    }

    /**
     * Plays a server on `$listener` in a child process, answering each connection in turn with its frames of `$answers`, until
     * they end or five seconds pass with no connection; what each client sent is added to the file `$record`, if named.
     *
     * @param resource     $listener
     * @param list<string> $answers
     */
    public static function serve(mixed $listener, array $answers, ?string $record = null): void
    {
        if (pcntl_fork() !== 0) {
            return;
        }
        foreach ($answers as $answer) {
            $client = stream_socket_accept($listener, 5.0);
            if ($client === false) {
                break;
            }
            $sent = (string) fread($client, 4096);
            if ($answer === self::HOLD) {
                sleep(2);
            } else {
                fwrite($client, $answer);
            }
            stream_socket_shutdown($client, \STREAM_SHUT_WR);
            $sent .= (string) stream_get_contents($client);
            if ($record !== null) {
                file_put_contents($record, $sent, \FILE_APPEND);
            }
            fclose($client);
        }
        posix_kill(posix_getpid(), \SIGKILL);
    }

    /** Reaps each child that played a server and has ended. */
    public static function reap(): void
    {
        while (pcntl_waitpid(-1, $status, \WNOHANG) > 0) {
            // Each child that played a server is reaped.
        }
    }

    /**
     * A Ready of `$authorization`, granted `$capabilities`.
     *
     * @param list<string> $capabilities
     *
     * @throws TurborelException never, the fields being in range
     */
    public static function ready(array $capabilities = [], string $authorization = 'ANN'): string
    {
        return Frames::frame(Kind::READY, (new Writer())->string($authorization)->raw(str_repeat('k', 16))->strings($capabilities)->string('turborel 0.1.0')->bytesWritten());
    }

    /**
     * An Error of `$sqlstate` and `$sqlcode`, saying `$message`, its active flag `$active`, its detail, tag 8, `$detail` if any.
     *
     * @throws TurborelException never, the fields being in range
     */
    public static function error(string $sqlstate, int $sqlcode, string $message, bool $active = false, ?string $detail = null): string
    {
        $writer = (new Writer())->u32($sqlcode & 0xFFFF_FFFF)->string($sqlstate)->string($message)->flag(false)->flag(false)->flag($active);
        if ($detail !== null) {
            $writer->u8(8)->string($detail);
        }

        return Frames::frame(Kind::ERROR, $writer->bytesWritten());
    }
}
