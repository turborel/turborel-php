<?php

declare(strict_types=1);

namespace Turborel\Internal\Transport;

use Turborel\Internal\ConnectionFailure;
use Turborel\Internal\Quietly;
use Turborel\Internal\Tls\Context;
use Turborel\Session\Target;
use Turborel\Session\TlsChannel;
use Turborel\TurborelException;

/**
 * A target's stream opened: TCP, with Nagle's delay off; TLS begun on the
 * TCP port; a Unix socket; or on Windows a named pipe, tried again while
 * busy [CLIENT Connecting]. Each wait to connect and begin TLS is bounded
 * by the connect timeout [CLIENT Timeouts].
 *
 * @internal
 */
final class Opener
{
    /**
     * The stream to `$target`, and of TLS its channel, each wait at most `$within` seconds, none for no limit.
     *
     * @return array{Stream, ?TlsChannel}
     *
     * @throws TurborelException SQLSTATE 08006 if it cannot be reached, or TLS fails
     */
    public static function open(Target $target, ?float $within): array
    {
        if ($target->isLocal()) {
            return [self::local($target->path, $within), null];
        }
        $context = $target->tls === null ? null : new Context($target->tls, $target->host);
        try {
            $resource = self::tcp($target, $within, $context);
            $stream = new Stream($resource);
            $stream->bound($within);
            if ($context === null) {
                return [$stream, null];
            }

            return [$stream, self::secured($resource, $stream, $context)];
        } finally {
            $context?->release();
        }
    }

    /**
     * The stream to `$target`, TLS if its server takes it, else plain TCP, connecting again after a failed handshake; and of
     * TLS its channel; and the target it reached, as turborel-client's `opened_preferring` [CLIENT TLS by mode].
     *
     * @return array{Stream, ?TlsChannel, Target}
     *
     * @throws TurborelException SQLSTATE 08006 if it cannot be reached
     */
    public static function preferring(Target $target, ?float $within): array
    {
        if ($target->tls === null) {
            return [...self::open($target, $within), $target];
        }
        $context = new Context($target->tls, $target->host);
        try {
            $resource = self::tcp($target, $within, $context);
            $stream = new Stream($resource);
            $stream->bound($within);
            try {
                return [$stream, self::secured($resource, $stream, $context), $target];
            } catch (TurborelException) {
                return [...self::open($target->plain(), $within), $target->plain()];
            }
        } finally {
            $context->release();
        }
    }

    /**
     * The TCP connection to `$target`'s host and port.
     *
     * @return resource
     *
     * @throws TurborelException SQLSTATE 08006 if it cannot be reached
     */
    private static function tcp(Target $target, ?float $within, ?Context $context): mixed
    {
        if ($within === 0.0) {
            throw ConnectionFailure::because("cannot connect to {$target}: " . Stream::ZERO);
        }
        $host = str_contains($target->host, ':') ? "[{$target->host}]" : $target->host;
        $options = ['socket' => ['tcp_nodelay' => true], 'ssl' => $context?->options() ?? []];
        [$resource, $warning] = Quietly::call(static fn(): mixed => stream_socket_client(
            "tcp://{$host}:{$target->port}",
            $code,
            $message,
            $within ?? (float) Stream::UNBOUNDED,
            \STREAM_CLIENT_CONNECT,
            stream_context_create($options),
        ));
        if (!\is_resource($resource)) {
            throw ConnectionFailure::because("cannot connect to {$target}: " . ($warning ?? 'it could not be reached'));
        }

        return $resource;
    }

    /**
     * Begins TLS on `$resource`, as `$context` says, and gives its channel.
     *
     * @param resource $resource
     *
     * @throws TurborelException SQLSTATE 08006 if the handshake fails
     */
    private static function secured(mixed $resource, Stream $stream, Context $context): TlsChannel
    {
        [$secured, $warning] = Quietly::call(static fn(): bool|int => stream_socket_enable_crypto($resource, true, $context->methods()));
        if ($secured !== true) {
            $stream->close();

            $why = $warning ?? 'the server did not answer in time';

            throw ConnectionFailure::because('the TLS handshake failed: ' . $why . self::advice($why));
        }

        return new TlsChannel(Context::peerCertificate($resource));
    }

    /**
     * What a client whose handshake failed for `$why`, PHP's warning, may do, as turborel-client's `tls.rs` advises: a
     * certificate refused is trusted by naming its authority, or a weaker mode chosen knowingly; a server that answers with
     * no TLS, or ends the handshake unanswered, is reached over plain TCP only by a mode chosen knowingly; another failure has
     * no advice.
     */
    public static function advice(string $why): string
    {
        if (preg_match('/certificate verify failed|did not match expected/i', $why) === 1) {
            return "; the server's certificate does not verify: trust the authority that signed it by tls_roots (the turborel "
                . "command's --tls FILE), or choose a weaker tls_mode knowingly (--tls-mode), as require, which encrypts without "
                . 'verifying';
        }
        if (preg_match('/wrong version number|packet length too long|unexpected eof|reset by peer|did not answer in time|record layer failure/i', $why) === 1) {
            return "; the server offers no TLS here: offer it by the server's SERVER.TLS, or connect over plain TCP knowingly, by "
                . "tls_mode disable or prefer (the turborel command's --tls-mode)";
        }

        return '';
    }

    /**
     * The Unix socket, or on Windows the named pipe, at `$path`.
     *
     * @throws TurborelException SQLSTATE 08006 if it cannot be reached
     */
    private static function local(string $path, ?float $within): Stream
    {
        if ($within === 0.0) {
            throw ConnectionFailure::because("cannot connect to {$path}: " . Stream::ZERO);
        }
        if (\PHP_OS_FAMILY === 'Windows') {
            return Pipe::open($path, $within);
        }
        [$resource, $warning] = Quietly::call(static fn(): mixed => stream_socket_client(
            "unix://{$path}",
            $code,
            $message,
            $within ?? (float) Stream::UNBOUNDED,
        ));
        if (!\is_resource($resource)) {
            throw ConnectionFailure::because("cannot connect to {$path}: " . ($warning ?? 'it could not be reached'));
        }
        $stream = new Stream($resource);
        $stream->bound($within);

        return $stream;
    }
}
