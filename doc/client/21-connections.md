# Connections

[Contents](README.md)

## NAME

`Turborel\Session\Connection`: a connection to a server, and its
session.

## SYNOPSIS

```php
final class Connection
{
    public static function connect(Target $target, string $user, Mechanism $mechanism, ?Timeouts $timeouts = null, ?Offer $offer = null): self;
    public static function open(mixed $stream, string $user, Mechanism $mechanism, ?Offer $offer = null, ?Timeouts $timeouts = null): self;
    public function authorization(): string;
    public function server(): string;
    public function target(): ?Target;
    public function granted(): array;
    public function has(string $capability): bool;
    public function setting(string $name): ?string;
    public function settings(): array;
    public function inTransaction(): bool;
    public function autocommit(): bool;
    public function setAutocommit(bool $on): void;
    public function readTimeout(): ?float;
    public function setReadTimeout(?float $within): void;
    public function setMaxBody(int $bytes): void;
    public function isLost(): bool;
    public function canceller(): ?Canceller;
    public function query(string $sql): Outcome;
    public function ping(): void;
    public function reset(): void;
    public function changeUser(string $user, Mechanism $mechanism, ?string $role = null): void;
    public function terminate(): void;
    public function disconnect(): void;
}
```

## DESCRIPTION

`connect` connects to a `Target`, TCP, a Unix socket or named pipe, or
TLS, as the user, proved by a `Mechanism`: `Trust`, `Password`,
`Certificate` or `Scram`. Over plain TCP a mechanism that sends a secret
is refused before anything is sent. It waits as its `Timeouts` say, 30
seconds to connect and log in and no limit after by default, and asks
for what its `Offer` asks, every capability but compression by default.

`open` logs in over a stream the program opened. Its maker answers for
its privacy and bounds its waits, Terminate's too, unless `$timeouts`
are given: then the driver bounds the login's by `connect` and each
after by `read`, and `setReadTimeout` changes it. Of a TLS stream opened
with the `ssl` option `capture_peer_cert`,
`$scram->bind(TlsChannel::of($stream))` binds SCRAM-SHA-256-PLUS first.
Such a connection has no target, so no canceller. A `Canceller`'s `cancel` returns once the server has
closed the cancel's connection, so the statement after it is never
cancelled; one not confirmed so fails (08006) and loses the connection
it was for, as its Cancel may still arrive.

`authorization` and `server` give what Ready told: the session's
authorization identifier and the server's product. `granted` lists the
capabilities granted, in the spec's order; `setting` and `settings`
give the session's settings as the server last told them. `ping` asks
whether the server and the connection are alive, `reset` puts the
session back as it was at login, and `changeUser` authenticates the
connection again as another user, of the role `$role` if named, each
only where granted; refused, it fails the connection.

`query` runs one statement; [Statements and Cursors](22-statements.md)
describes it with the rest of a session's statements. `setReadTimeout` bounds each
read and write from then on, `setMaxBody` the longest reply taken, 16
MiB by default. A connection lost, `isLost`, takes no more requests.

`terminate` ends the session, its transaction committed or rolled back
as SESSION.COMMIT_AT_END says, ON by default; a commit that fails then
gives its failure. `disconnect` closes the connection: a transaction
open is rolled back first, whatever SESSION.COMMIT_AT_END says, as
every database API expects, then the session ends as `terminate` ends
it. A connection let go of, as at the end of the script, is closed as
`disconnect` closes it, any failure passed over. (`close` closes a
cursor.)

`Scram` takes `inTheClear()`, `channelBinding(ChannelBinding)` and
`withCache(KeyCache)`: a `KeyCache` keeps the keys a password derives,
64 at most, so a later login of the same salt and iterations skips
their slow derivation; `lookups()` counts its hits and misses.

## ERRORS

| SQLSTATE | SQLCODE | When |
|---|---|---|
| 08001 | -919 | Connection attributes past their bounds, more than 32, a name empty or past 64 bytes or a value past 1024, before Hello is sent |
| 28000 | -919 | A secret over plain TCP; the server refusing the user, the password or the certificate; SCRAM's exchange refused |
| 08004 | -919 | The server refusing the connection: of a protocol version it does not speak, past SERVER.MAX_CONNECTIONS or in the clear to a server that takes TLS alone, before Hello is read, or naming a database it does not serve |
| 08T01 | -919 | The database held REFUSED, at login or at the next request: not to be retried, and no other host is tried |
| TBS01 | -917 | The database fenced, its store's directory taken by a newer opener: it serves nothing more, so the connection is lost, and settings pass that server from then on |
| TBR04 | -917 | A member removed from its replica group: as TBS01 |
| 08T03 | -919 | A node of a cluster that does not write the range named: settings follow its detail, `host:port`, up to three times in a row (Turborel's RULES.md D3610) |
| 08T05 | -919 | A node of a cluster serving several ranges with no default range, the connection naming no range and no database: its message names the ranges, and settings try the next host (Turborel's RULES.md D3619) |
| 25007 | -918 | A transaction over ranges whose branch on another range would change both definitions and rows: of class 25, the connection kept |
| 53100 | -918 | A login refused as the database waits for room under its STORAGE.MAX_BYTES: settings try the next host, and make no round again for it |
| 28T02 | -104 | A statement on a compute node whose certificate binds it to other ranges: of class 28 with another SQLCODE than -919, so the connection is kept (Turborel's RULES.md D3720) |
| 08T02 | -919 | A login refused while the database is opened again in place, as a replica's node starts, is deposed or takes over, or while a replica's database made anew, or whose log was lost, awaits its group's state; settings make their round of the hosts again within the connect timeout |
| 0P000 | -104 | A role named at login or by `changeUser` not granted to the user or to PUBLIC; the connection closed |
| 08006 | -919 | The server not reached, TLS failing, a wait run out, a reply that cannot be read, a capability not granted, or the connection lost |
| 40002 | -913 | Terminate's commit failing |
| | | The ROLLBACK of `disconnect` failing, the connection kept, its transaction open |
| TB920 | -920 | The statement cancelled |

## EXAMPLES

```php
use Turborel\Session\Connection;
use Turborel\Session\Target;
use Turborel\Session\Trust;

$connection = Connection::connect(Target::tcp('127.0.0.1'), 'ann', new Trust());
echo implode(' ', array_slice($connection->granted(), 0, 3)), PHP_EOL;
$connection->ping();
$connection->terminate();
```

```text
notices status diagnostics
```

## STANDARD

[PROTOCOL Opening a connection], [PROTOCOL Mechanisms],
[PROTOCOL Capabilities], [PROTOCOL Status 'T'], [PROTOCOL Cancel 'Z'],
[PROTOCOL Terminate 'X'], [CLIENT Connecting], [CLIENT Timeouts],
[CLIENT What a connection asks for], [CLIENT What the server tells],
[CLIENT Controlling the session], [CLIENT The SCRAM key cache].

## SEE ALSO

[Errors](30-errors.md), [Values](23-values.md).
