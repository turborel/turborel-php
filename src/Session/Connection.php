<?php

declare(strict_types=1);

namespace Turborel\Session;

use Turborel\Copy\Copying;
use Turborel\Copy\ExportFormat;
use Turborel\Debug\Debugger;
use Turborel\Internal\Codec\Reply\Ready;
use Turborel\Internal\ConnectionFailure;
use Turborel\Internal\Copy\Exporter;
use Turborel\Internal\Lobs\Lobs;
use Turborel\Internal\Session\Connecting;
use Turborel\Internal\Session\Control;
use Turborel\Internal\Session\Ending;
use Turborel\Internal\Session\Login;
use Turborel\Internal\Session\Wire;
use Turborel\Internal\Statements\Preparing;
use Turborel\Internal\Statements\Querying;
use Turborel\Internal\Transport\Opener;
use Turborel\Internal\Transport\Stream;
use Turborel\Lobs\LobWriter;
use Turborel\Pipeline\Pipeline;
use Turborel\Statements\Batch;
use Turborel\Statements\Completed;
use Turborel\Statements\Orientation;
use Turborel\Statements\Outcome;
use Turborel\Statements\Ran;
use Turborel\Statements\Sink;
use Turborel\Statements\Statement;
use Turborel\Statements\Streamed;
use Turborel\TurborelException;
use Turborel\Type\Column;
use Turborel\Value\Lob;
use Turborel\Value\LobKind;
use Turborel\Value\LobLocator;

/**
 * A connection to a server, and its session, as turborel-client's
 * `Connection` [CLIENT Connecting]: made to a target over TCP, a Unix
 * socket or a named pipe, or TLS, its user proved by a mechanism, the
 * capabilities its offer asks for granted as the server has them; then
 * one request at a time, each wait bounded as its timeouts say
 * [CLIENT Timeouts]. A connection lost takes no more requests.
 */
final class Connection
{
    /** The connection's frames. */
    private Wire $wire;

    /** The session's authorization identifier, as Ready told it. */
    private string $authorization = '';

    /** The server's product, as Ready told it. */
    private string $server = '';

    /** The key that cancels the session's statements, as Ready gave it. */
    private string $key = '';

    /** Whether each statement is its own transaction. */
    private bool $autocommit = false;

    /**
     * The connection of `$wire` to `$target`, if it was made to one, waiting as `$timeouts` say, if it bounds its stream,
     * logged in as `$ready` tells, compressing frames from `$compressFrom` bytes where granted.
     *
     * @internal
     */
    public function __construct(Wire $wire, private readonly ?Target $target, private ?Timeouts $timeouts, Ready $ready, int $compressFrom)
    {
        $this->wire = $wire;
        $this->ready($ready, $compressFrom);
    }

    /**
     * Connects to `$target` as `$user`, proved by `$mechanism`, asking what
     * `$offer` asks for, waiting as `$timeouts` say. A mechanism that sends
     * a secret is refused over plain TCP before anything is sent
     * (SQLSTATE 28000) [CLIENT Connecting].
     *
     * @throws TurborelException SQLSTATE 28000 of a secret over plain TCP or credentials refused, 08006 if the server cannot be reached or the login fails
     */
    public static function connect(Target $target, string $user, Mechanism $mechanism, ?Timeouts $timeouts = null, ?Offer $offer = null): self
    {
        Connecting::inTheClear($target, $mechanism);
        $timeouts ??= new Timeouts();
        [$stream, $channel] = Opener::open($target, $timeouts->connect);

        return Connecting::over([$stream, $channel, $target], $user, $mechanism, $timeouts, $offer ?? new Offer());
    }

    /**
     * Logs in over `$stream`, a stream the program opened, connected to a
     * server, as `$user`, proved by `$mechanism`, asking what `$offer` asks
     * [CLIENT Connecting]. Its maker answers for its privacy; of a TLS
     * stream, bind SCRAM first by `$mechanism->bind(TlsChannel::of($stream))`.
     * Its waits, Terminate's too, are as its maker set them, unless `$timeouts` are given: then the driver bounds the login's
     * by `connect` and each after by `read` [CLIENT Timeouts]. It cannot be reached again, so has no canceller.
     *
     * @param resource $stream
     *
     * @throws TurborelException credentials refused, or SQLSTATE 08006 if the login fails or the stream cannot be bounded
     */
    public static function open(mixed $stream, string $user, Mechanism $mechanism, ?Offer $offer = null, ?Timeouts $timeouts = null): self
    {
        return Connecting::given(new Wire(new Stream($stream)), $user, $mechanism, $offer ?? new Offer(), $timeouts);
    }

    /** The session's authorization identifier, as Ready told it: the user it logged in as. */
    public function authorization(): string
    {
        return $this->authorization;
    }

    /** The server's product, as Ready told it: `turborel 0.1.0`. */
    public function server(): string
    {
        return $this->server;
    }

    /** Where it was made to; none of a stream the program opened. */
    public function target(): ?Target
    {
        return $this->target;
    }

    /**
     * What the server granted of what the connection asked for, in the spec's order [CLIENT What a connection asks for].
     *
     * @return list<string>
     */
    public function granted(): array
    {
        return $this->wire->told->granted;
    }

    /** Whether the server granted the capability `$capability`. */
    public function has(string $capability): bool
    {
        return $this->wire->told->has($capability);
    }

    /** The value of the session's setting `$name` as the server last told it, with no round trip; none if it told none of the name [CLIENT What the server tells]. */
    public function setting(string $name): ?string
    {
        return $this->wire->told->settings[$name] ?? null;
    }

    /**
     * Every setting the server has told, by name.
     *
     * @return array<string, string>
     */
    public function settings(): array
    {
        return $this->wire->told->settings;
    }

    /** Whether the session's transaction is active, as the server said after the last statement. */
    public function inTransaction(): bool
    {
        return $this->wire->active;
    }

    /** Whether each statement is its own transaction, committed as it succeeds within its request. */
    public function autocommit(): bool
    {
        return $this->autocommit;
    }

    /** Makes each statement its own transaction, if `$on`, or not [CLIENT Running statements]. */
    public function setAutocommit(bool $on): void
    {
        $this->autocommit = $on;
    }

    /** The read timeout, in seconds; none for no limit, or of a stream the program opened and bounds. */
    public function readTimeout(): ?float
    {
        return $this->timeouts?->read;
    }

    /**
     * Bounds each read and write from now on to `$within` seconds, none for no limit [CLIENT Timeouts].
     *
     * @throws TurborelException SQLSTATE 08006 if the connection cannot be bounded, or the limit is zero; TB910 if it is negative
     */
    public function setReadTimeout(?float $within): void
    {
        if ($this->timeouts === null) {
            throw ConnectionFailure::because('a stream given to open is bounded by its maker');
        }
        $timeouts = new Timeouts($this->timeouts->connect, $within);
        $this->wire->stream->bound($within);
        $this->timeouts = $timeouts;
    }

    /** Takes replies of at most `$bytes` bytes of body from now on; a longer one loses the connection [CLIENT Timeouts]. */
    public function setMaxBody(int $bytes): void
    {
        $this->wire->maxBody = $bytes;
    }

    /** Whether the connection is lost: it takes no more requests. */
    public function isLost(): bool
    {
        return $this->wire->lost !== null;
    }

    /** What cancels the statement this connection runs, from elsewhere, over a connection of its own; none of a stream the program opened [CLIENT Running statements]. */
    public function canceller(): ?Canceller
    {
        $wire = $this->wire;

        return $this->target === null ? null : new Canceller($this->target, $this->key, static fn(TurborelException $why) => $wire->lostBy(Canceller::unconfirmed($why)));
    }

    /**
     * Runs the statement `$sql`, giving a query's columns and rows, or another statement's completion [CLIENT Running statements].
     *
     * @throws TurborelException the statement's failure, or SQLSTATE 08006 if the connection is lost
     */
    public function query(string $sql): Outcome
    {
        return (new Querying($this->wire, $this->autocommit))->query($sql);
    }

    /**
     * Runs `$sql` as `query` does, a query's columns and rows given to `$sink` as they come, so no more than a batch is held.
     *
     * @throws TurborelException the statement's failure, after some rows went to `$sink` too, or SQLSTATE 08006
     */
    public function queryInto(string $sql, Sink $sink): Streamed
    {
        return (new Querying($this->wire, $this->autocommit))->into($sql, $sink);
    }

    /**
     * Runs `$sql`, several statements, as one request: each in order, each its own transaction under autocommit, until one fails [CLIENT Controlling the session].
     *
     * @throws TurborelException SQLSTATE 08006 if `multi-statement` was not granted, or the connection is lost
     */
    public function queryMany(string $sql): Ran
    {
        return (new Querying($this->wire, $this->autocommit))->many($sql);
    }

    /** A pipeline of requests on this connection, empty, continuing past a failure [CLIENT Pipelines]. */
    public function pipeline(): Pipeline
    {
        return new Pipeline($this->wire, $this->autocommit);
    }

    /**
     * Prepares `$sql` once, its dynamic parameters written `?` [CLIENT Prepared statements].
     *
     * @throws TurborelException the server's, as SQLSTATE 42000 of a statement not preparable, or SQLSTATE 08006
     */
    public function prepare(string $sql): Statement
    {
        return (new Preparing($this->wire, $this->autocommit))->prepare($sql);
    }

    /**
     * Executes `$statement` with `$values`, one for each `?`: a query's rows, all of them, or another statement's completion.
     *
     * @param list<mixed> $values
     *
     * @throws TurborelException the statement's failure, as SQLSTATE 07001 of values not one for each `?`, or SQLSTATE 08006
     */
    public function execute(Statement $statement, array $values = []): Outcome
    {
        return (new Preparing($this->wire, $this->autocommit))->execute($statement, $values);
    }

    /**
     * Opens the cursor `$cursor` of `$statement`, a query, with `$values`, and gives its first `$rows` rows, all if 0. Under
     * autocommit, granted `fetch-ends`, the transaction ends as the cursor does; a cursor other than 0 needs `cursors`, and
     * `$scroll`, a scrollable one open past its last row until closed, `scroll`.
     * @param list<mixed> $values
     * @throws TurborelException the server's, as SQLSTATE 24000 if the cursor is open, or SQLSTATE 08006
     */
    public function openCursor(Statement $statement, array $values = [], int $rows = 0, int $cursor = 0, bool $scroll = false): Batch
    {
        return (new Preparing($this->wire, $this->autocommit))->open($statement, $values, $rows, $cursor, $scroll);
    }

    /**
     * The next `$rows` rows of the cursor `$cursor` of `$statement`, all if 0; of a scrollable one, moved first as `$to` says.
     * @throws TurborelException the server's, as SQLSTATE 24000 if the cursor is not open, 42000 of `$to` and a cursor not
     *                           scrollable, or SQLSTATE 08006
     */
    public function fetch(Statement $statement, int $rows = 0, int $cursor = 0, ?Orientation $to = null): Batch
    {
        return (new Preparing($this->wire, $this->autocommit))->fetch($statement, $rows, $cursor, $to);
    }

    /**
     * Closes the cursor `$cursor` of `$statement`.
     *
     * @throws TurborelException the server's, as SQLSTATE 24000 if it is not open, or SQLSTATE 08006
     */
    public function close(Statement $statement, int $cursor = 0): void
    {
        (new Preparing($this->wire, $this->autocommit))->close($statement, $cursor);
    }

    /**
     * `$statement` described again by the server, as it is now, with `describe` [CLIENT Controlling the session].
     *
     * @throws TurborelException the server's, as SQLSTATE 26000 if it is no more, or SQLSTATE 08006
     */
    public function describe(Statement $statement): Statement
    {
        return (new Preparing($this->wire, $this->autocommit))->describe($statement);
    }

    /**
     * The columns of the open cursor `$cursor` of `$statement`, with `describe`.
     *
     * @return list<Column>
     *
     * @throws TurborelException the server's, as SQLSTATE 24000 if it is not open, or SQLSTATE 08006
     */
    public function describeCursor(Statement $statement, int $cursor = 0): array
    {
        return (new Preparing($this->wire, $this->autocommit))->describeCursor($statement, $cursor);
    }

    /**
     * Destroys `$statement`, of no use after.
     *
     * @throws TurborelException the server's, as SQLSTATE 24000 if its cursor is open, or SQLSTATE 08006
     */
    public function deallocate(Statement $statement): void
    {
        (new Preparing($this->wire, $this->autocommit))->deallocate($statement);
    }

    /**
     * At most a chunk of 256 KiB of `$lob` from octet `$from`, at most `$count`; of a character large object, its whole
     * characters if `$characters`. Fewer than asked only at its end, or a chunk's [CLIENT Large objects].
     *
     * @throws TurborelException SQLSTATE 0F001 if its locator is no longer valid, or SQLSTATE 08006
     */
    public function readLob(Lob|LobLocator $lob, int|string $from, int|string $count, bool $characters = false): string
    {
        return (new Lobs($this->wire))->read($lob, $from, $count, $characters);
    }

    /**
     * `$lob`'s octets as a stream PHP's file functions read, as `stream_get_contents`, a chunk read at a time.
     *
     * @return resource
     *
     * @throws TurborelException SQLSTATE 08006 if PHP cannot open the stream; a failing read throws from the function that read
     */
    public function lobReader(Lob|LobLocator $lob): mixed
    {
        return (new Lobs($this->wire))->reader($lob);
    }

    /**
     * A new large object of `$kind`, written a piece at a time, whose `finish` gives it to pass as a parameter.
     *
     * @throws TurborelException the server's, or SQLSTATE 08006
     */
    public function createLob(LobKind $kind): LobWriter
    {
        return (new Lobs($this->wire))->create($kind);
    }

    /**
     * Ends `$lob`'s locator before its transaction does.
     *
     * @throws TurborelException SQLSTATE 0F001 if it is not valid, or SQLSTATE 08006
     */
    public function freeLob(LobLocator $lob): Completed
    {
        return (new Lobs($this->wire))->free($lob);
    }

    /**
     * Keeps `$lob`'s locator past its transaction's commit, until it is freed or a rollback ends it.
     *
     * @throws TurborelException SQLSTATE 0F001 if it is not valid, or SQLSTATE 08006
     */
    public function holdLob(LobLocator $lob): Completed
    {
        return (new Lobs($this->wire))->hold($lob);
    }

    /**
     * Begins a copy into `$table`, as SQL names it, of `$columns`, all of the table's if none; under autocommit its own transaction
     * [CLIENT Copying and exporting].
     *
     * @param list<string> $columns
     *
     * @throws TurborelException SQLSTATE 08006 if `copy` was not granted; the table not found comes as `finish`'s failure
     */
    public function copyIn(string $table, array $columns = []): Copying
    {
        return Copying::begin($this->wire, $table, $columns, $this->autocommit);
    }

    /**
     * Copies the rows `$rows` gives into `$table`'s `$columns`: the rows inserted.
     *
     * @param list<string>             $columns
     * @param iterable<list<mixed>>    $rows
     *
     * @throws TurborelException as `copyIn`'s and `Copying::finish`'s
     */
    public function copyRows(string $table, array $columns, iterable $rows): int|string
    {
        $copying = $this->copyIn($table, $columns);
        foreach ($rows as $row) {
            $copying->send($row);
        }

        return $copying->finish();
    }

    /**
     * Runs the query `$sql` and writes its rows to `$out` as they come, as `$format` says: how many.
     *
     * @param resource $out
     *
     * @throws TurborelException the query's; SQLSTATE 08006 of a statement no query, or a write that failed, the export's then
     */
    public function export(string $sql, mixed $out, ExportFormat $format = ExportFormat::Csv): int
    {
        $exporter = new Exporter($out, $format);
        $streamed = $this->queryInto($sql, $exporter);
        if ($streamed->completed !== null) {
            throw ConnectionFailure::because('an export runs a query');
        }
        $exporter->end();

        return $streamed->rows;
    }

    /**
     * Hands each notice the server sends from now on to `$handler`, as it comes; none, they are kept [CLIENT What the server tells].
     *
     * @param (\Closure(Notice): void)|null $handler
     */
    public function setNoticeHandler(?\Closure $handler): void
    {
        $this->wire->told->handler = $handler;
    }

    /**
     * The notices kept, the last 64 that came with no handler set, taken.
     *
     * @return list<Notice>
     */
    public function takeNotices(): array
    {
        [$notices, $this->wire->told->notices] = [$this->wire->told->notices, []];

        return $notices;
    }

    /** The last statement's completion: its rows, generated values, server time and conditions, each as granted. */
    public function completed(): ?Completed
    {
        return $this->wire->told->completed === null ? null : Completed::of($this->wire->told->completed);
    }

    /**
     * The conditions the last statement raised, with `conditions`, taken, so each is told once.
     *
     * @return list<TurborelException>
     */
    public function takeConditions(): array
    {
        $conditions = $this->completed()?->conditions() ?? [];
        $this->wire->told->completed = $this->wire->told->completed?->withoutConditions();

        return $conditions;
    }

    /** The log position of the last commit the server told of, with `commit-position`; an int, or a string past PHP_INT_MAX. */
    public function commitPosition(): int|string|null
    {
        return $this->wire->told->position;
    }

    /** The SQLSTATE of the warning the last statement completed with, of class 01, if it did. */
    public function warning(): ?string
    {
        return $this->wire->warning;
    }

    /**
     * Sets attributes every later Query and Execute carries, by name, read in SQL by QUERY_ATTRIBUTE(name), until set again.
     *
     * @param array<array-key, string> $attributes each value by its name, a name of digits alone being an int key in PHP
     *
     * @throws TurborelException SQLSTATE 08006 if `query-attributes` was not granted, for attributes not none
     */
    public function setQueryAttributes(array $attributes): void
    {
        (new Control($this->wire))->needs(Capability::QUERY_ATTRIBUTES, $attributes === []);
        $pairs = [];
        foreach ($attributes as $name => $value) {
            $pairs[] = [(string) $name, $value];
        }
        $this->wire->told->attributes = $pairs;
    }

    /**
     * Asks whether the server and the connection are alive, with no statement run, the server answering at once [CLIENT Controlling the session].
     *
     * @throws TurborelException SQLSTATE 08006 if `ping` was not granted, or the connection is lost
     */
    public function ping(): void
    {
        (new Control($this->wire))->ping();
    }

    /**
     * Puts the session back as it was at login: its transaction rolled
     * back, its prepared statements, cursors, temporary tables and settings
     * gone, its user and cancel key kept [CLIENT Controlling the session].
     *
     * @throws TurborelException SQLSTATE 08006 if `reset` was not granted, or the connection is lost
     */
    public function reset(): void
    {
        (new Control($this->wire))->reset();
    }

    /**
     * Authenticates the connection again as `$user`, proved by
     * `$mechanism`, whose new session it then is, under a new cancel key,
     * of the role `$role` if named, else the user's default role
     * [CLIENT Controlling the session]. Refused, the connection fails.
     *
     * @throws TurborelException the refusal (0P000 of a role not granted), or SQLSTATE 08006 if `change-user` was not granted
     */
    public function changeUser(string $user, Mechanism $mechanism, ?string $role = null): void
    {
        $ready = (new Control($this->wire))->changeUser($user, $mechanism, $role);
        [$this->authorization, $this->server, $this->key] = [$ready->authorization, $ready->server, $ready->key];
    }

    /**
     * Ends the session, its transaction as SESSION.COMMIT_AT_END says, waiting for the close at most the read timeout, else 60 seconds; on a stream given to `open`, as its maker set it.
     * @throws TurborelException a failing commit's failure, or SQLSTATE 08006 if the server answers otherwise
     */
    public function terminate(): void
    {
        Ending::terminate($this->wire, $this->timeouts === null ? null : ($this->timeouts->read ?? Timeouts::TERMINATE_WITHIN));
    }

    /**
     * Closes the connection, an open transaction rolled back first, whatever SESSION.COMMIT_AT_END says, then the session ended as `terminate` ends it, as a connection let go of closes (`close` closes a cursor).
     * @throws TurborelException the ROLLBACK's failure, the connection kept, or Terminate's
     */
    public function disconnect(): void
    {
        Ending::close($this->wire, $this->timeouts === null ? null : ($this->timeouts->read ?? Timeouts::TERMINATE_WITHIN));
    }

    /** Closes the connection as `disconnect` does, if it is open, any failure passed over. */
    public function __destruct()
    {
        Ending::dropped($this->wire, $this->timeouts === null ? null : ($this->timeouts->read ?? Timeouts::TERMINATE_WITHIN));
    }


    /** Its routine debugger, with `debugger` granted *(extension)* [CLIENT Debugging routines]. */
    public function debugger(): Debugger
    {
        return new Debugger($this->wire, $this);
    }

    /** @internal the connection's frames, for the layers over it */
    public function wire(): Wire
    {
        return $this->wire;
    }

    /** Takes what Ready told: the authorization, the server, the key, the capabilities granted, those the spec names in its order; compression begins after it. */
    private function ready(Ready $ready, int $compressFrom): void
    {
        [$this->authorization, $this->server, $this->key] = [$ready->authorization, $ready->server, $ready->key];
        $this->wire->told->granted = array_values(array_intersect(Capability::ALL, $ready->capabilities));
        $this->wire->compressFrom = $this->has(Capability::COMPRESSION) ? $compressFrom : null;
    }

    /** @return array<string, mixed> its state as var_dump() shows it: where it was made to, as whom, whether lost; never its cancel key (RULES.md R-SAFE-4) */
    public function __debugInfo(): array
    {
        return ['target' => (string) $this->target, 'authorization' => $this->authorization, 'lost' => $this->isLost()];
    }
}
