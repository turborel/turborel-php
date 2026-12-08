# Settings

[Contents](README.md)

A program that connects as settings from outside it say, a URI, a
service file, the environment, a password file, uses
`Turborel\Settings\Settings` rather than naming each part of a
connection itself. [Settings](../client/26-settings.md) lists the
classes, and [Appendix C](../appendix/c-settings.md) every setting.

## Connecting by settings

`Settings::fromUri` reads a connection URI, and `connect` connects as it
says, giving a connection like `Connection::connect`'s:

```php
use Turborel\Settings\Settings;

$settings = Settings::fromUri('turborel://ann@localhost:7422/?tls_mode=verify-full&tls_roots=/etc/turborel/ca.pem');
$connection = $settings->connect();
echo $connection->server(), ', as ', $connection->authorization(), PHP_EOL;
$connection->terminate();
```

```text
turborel 0.1.0, as ANN
```

A password the settings give is proved by SCRAM-SHA-256; with no
password, the user is proved by the client's certificate if one is
named, else trusted as a local client. A password is never sent over
plain TCP (SQLSTATE 28000).

## Where settings come from

Settings come in layers, each setting taken from the first layer that
has it: the program's own, an `Options` it fills or a URI; the section
of the service file the program or the environment names; the
environment's TURBOREL_ variables; the defaults. A variable set but
empty gives nothing. A setting that cannot be read, a service file that
cannot be read or has no section of the name, and settings that name no
user are refused with SQLSTATE 08001.

```php
use Turborel\Settings\Options;
use Turborel\Settings\Settings;

$options = (new Options())->set(Options::USER, 'ann')->set(Options::HOST, 'db1.example,db2.example:7500');
$settings = Settings::resolveIn($options, static fn(string $name): ?string => $name === 'TURBOREL_PORT' ? '7600' : null);
foreach ($settings->hosts as $host) {
    echo $host->name, ':', $host->port, PHP_EOL;
}
echo $settings->tlsMode->value, ', ', $settings->connectTimeout, ' seconds', PHP_EOL;
```

```text
db1.example:7600
db2.example:7500
verify-full, 30 seconds
```

`Settings::resolve` reads the process's environment; `resolveIn`, as
here, reads it through a function the program gives.

## The connection URI

```text
turborel://[<user>[:<password>]@][<host>[:<port>][,<host>[:<port>]]...][/][?<setting>=<value>[&<setting>=<value>]...]
```

Its parts are percent-encoded, so `p%40ss` is the password `p@ss` and
`%2Frun%2Fturborel.sock` a Unix socket; an IPv6 address is written in
brackets. Its path names the database, as the setting `database` does,
so `turborel://ann@db.example/sales` opens SALES; a path empty or `/`
alone names none, the server's default, and one the server does not
serve is refused at login (SQLSTATE 08004). A URI of another scheme, of
a path of more than one segment, of a setting not in Appendix C or of a
pair without `=` is refused (SQLSTATE 08001).

`range` names the range of a cluster the connection is for, a whole
number from 1, sent as Hello's attribute `range` *(extension)*. A node
of the cluster that does not write it refuses with SQLSTATE 08T03, its
detail the node that does, `host:port`, which is connected to next at
once, with the same settings, up to three times in a row; a server that
is no node of a cluster refuses it with 08004. Every connection asks
for the capability `range`, named or not (Turborel's RULES.md D3610 and
D3619). On a compute node or a follower, a connection naming no range
and no database enters the node's default range, CLUSTER.DEFAULT_RANGE,
and each range is a database named `RANGE_n`, so
`turborel://app@follower1:7422/RANGE_1` names range 1 by its database.
A node serving several ranges with no default range refuses a
connection naming neither with SQLSTATE 08T05, its message naming the
ranges it serves, and settings try the next host as for any refusal.

`role` names the role the session sets as it signs in, as SET ROLE would,
and a Reset sets it again. A role not granted to the user or to PUBLIC
refuses the login (SQLSTATE 0P000). A default role the user is granted
no more is passed over, told by the notice 01T03.

## The service file

A service file names sets of settings: sections, each `[name]` on a line
of its own, then lines `setting = value`; a line beginning with `#` is a
comment, and blank lines are skipped. A section cannot set `service` or
`service_file`. A malformed line is refused, its file and line named.
`~/.turborel_service.conf` is read unless `service_file` names another.

```text
[production]
host = db1.example,db2.example
user = ann
tls_mode = verify-full
tls_roots = /etc/turborel/ca.pem
target = read-write
```

## The password file

A password the settings do not give is looked up in the password file,
`~/.turborel_pass` unless `passfile` names another, by the server and
user of each connection. Each line is `host:port:user:password`; a field
`*` matches anything; `\` takes the character after it as it is, so
`\:` is a colon in a field and `\*` a star; a line beginning with `#` is
a comment. The first line that matches is taken. A Unix socket is
matched by its path and the default port. The file is read only if it
is a regular file, or a link to one; it should be readable by its owner
alone, which its owner answers for.

## Several servers

`host` may name several servers, tried in the order given, or with
`load_balance=random` in an order drawn at random for each connection.
A name is tried at each address it resolves to. A server that cannot be
reached, refuses the user, or is not of the role asked is passed for the
next. A refusal not to be retried, SQLSTATE 08T01, sent while the
database is held REFUSED, ends the connecting at once, as the server
told it, and no other host is tried. A login refused as the database is
opened again in place, SQLSTATE 08T02, as a replica's node starts, is
deposed or takes over, passes once it is open, and so does one refused
while a replica's database made anew, or whose log was lost, awaits its
group's state, once that state is installed: a round of the hosts
that kept none, one refusing so, is made again after a wait, each twice
the one before and at least as long as the round took, all within
`connect_timeout` from the first round. With `connect_timeout=0` no
round is made again. A login refused with 53100, as the database waits
for room under its STORAGE.MAX_BYTES, is no such moment's wait, as it
lasts until an operator raises the limit or frees files: the next host
is tried, and no round is made again for it. A server that answers SQLSTATE TBS01, its database
fenced as a newer opener took its store's directory, or TBR04, a member
removed from its replica group, serves nothing
until it is stopped: the settings take it for gone, pass it for the next
host, and never connect to it again on their own. With none kept, the failure names each address and why (SQLSTATE
08001; 28000 if the last refused the user).

`target=read-write` keeps a server that takes changes, a server alone or
its group's primary; `target=read-only` a replica that follows its
group. The server tells each session whether it takes changes, as
SERVER_READ_ONLY, which is YES on every node while DATABASE.READ_ONLY is
ON, so `target=read-write` then keeps none (SQLSTATE 08001); of one
that does not, the role is read from
INFORMATION_SCHEMA.REPLICAS. `Role::of` gives the role a connection's
session sees.

## TLS by mode

`tls_mode` says how a connection over TCP uses TLS, `verify-full` unless
the settings name another; a Unix socket or a named pipe uses none, so
settings that name local sockets alone need no authority trusted.

| Mode | TLS | The server's certificate |
|---|---|---|
| `disable` | Never | |
| `prefer` | If the server takes it, else plain TCP | Not checked |
| `require` | Always | Not checked |
| `verify-ca` | Always | Signed by an authority trusted |
| `verify-full` | Always | Signed by an authority trusted, and of the server's name |

`verify-ca` and `verify-full` need the authorities trusted:
`tls_roots`, or TURBOREL_TLS_ROOTS, or `tls_system_roots=true`. A
connection the default refuses says why and what to do: with no
authority trusted, or a certificate that does not verify, trust the
authority that signed it by `tls_roots`, or choose a weaker mode
knowingly, as `require`, which encrypts without verifying; with a server
that offers no TLS, offer it by its SERVER.TLS, or connect over plain
TCP knowingly, by `disable` or `prefer`. `turboreld --dir DB tls init`
makes a server a certificate the default verifies. The name checked is
`server_name`, else the host's. Under `prefer`, a server reached whose
TLS handshake fails is connected to again over plain TCP.

A connection takes TLS 1.3 alone, unless `tls_least_version=1.2` takes
1.2 too. Its key exchange groups are OpenSSL's own, as PHP's openssl
extension cannot choose them: from OpenSSL 3.5 the hybrid of X25519 and
ML-KEM-768 comes first, and an older OpenSSL offers the curves alone.
`tls_key_exchange` is checked, and a list other than the default is
refused (SQLSTATE 08001) rather than not kept. A client certificate is
read from its files, `tls_certificate` and `tls_key`, as PHP's openssl
reads one from a file alone; one held in memory is not taken.

`channel_binding` says whether SCRAM binds its exchange to the TLS
connection: `prefer` binds where it can, `disable` never, and `require`
refuses settings whose mechanism binds nothing, a connection not over
TLS, or a password not proved by SCRAM (SQLSTATE 28000). Named by
none, it is `require` where SCRAM runs over TLS that `verify-ca` or
`verify-full` verifies, and `prefer` elsewhere. The binding is
`tls-server-end-point`, of the server's certificate.

The settings keep one SCRAM key cache for every connection they make,
so a later login meeting the same salt and iterations skips the slow
derivation of its keys.
