# Appendix C: Settings

[Contents](README.md)

Each connection setting has one name, the same in `Options`, a URI's
query and a service file. Fourteen of them may come from the environment.

| Setting | Variable | What it says | Default |
|---|---|---|---|
| `host` | TURBOREL_HOST | The servers, comma-separated; each may carry its port as `name:port`, an IPv6 address as `[address]:port`, and a path names a Unix socket (on Windows, a named pipe) | `localhost` |
| `port` | TURBOREL_PORT | The port of each host that carries none: one for all, or one each, comma-separated | 7422 |
| `user` | TURBOREL_USER | The user to connect as | none: it must be given |
| `password` | TURBOREL_PASSWORD | The user's password | the password file's |
| `tls_mode` | TURBOREL_TLS_MODE | `disable`, `prefer`, `require`, `verify-ca` or `verify-full` | `verify-full` |
| `channel_binding` | | `disable`, `prefer` or `require` | `require` for SCRAM over TLS that `verify-ca` or `verify-full` verifies, else `prefer` |
| `application_name` | TURBOREL_APPLICATION_NAME | The program's name, sent as the connection attribute `application`, at most 1024 bytes | none |
| `connect_timeout` | TURBOREL_CONNECT_TIMEOUT | Whole seconds each step of connecting waits; 0 for no limit | 30 |
| `service` | TURBOREL_SERVICE | The section of the service file to read | none |
| `service_file` | TURBOREL_SERVICE_FILE | The service file | `~/.turborel_service.conf` |
| `passfile` | TURBOREL_PASSFILE | The password file | `~/.turborel_pass` |
| `target` | | `any`, `read-write` or `read-only` | `any` |
| `load_balance` | | `disable`, the hosts tried in order, or `random` | `disable` |
| `tls_roots` | TURBOREL_TLS_ROOTS | A PEM file of the certificate authorities trusted | none |
| `tls_system_roots` | | `true` to trust the platform's authorities too | `false` |
| `tls_certificate`, `tls_key` | | PEM files of the client's certificate chain and key, to present | none |
| `server_name` | | The name the server's certificate is checked against | the host's |
| `tls_least_version` | | `1.2` or `1.3`, the least TLS version taken | `1.3` |
| `tls_key_exchange` | | The key exchange groups, comma-separated, in order; PHP's openssl offers its own, so only the default is taken | `X25519MLKEM768,X25519,SECP256R1,SECP384R1` |
| `database` | TURBOREL_DATABASE | The database to open, of those the server serves *(extension)*; a URI's path names it too | the server's default |
| `range` | TURBOREL_RANGE | The range of a cluster the connection is for, a whole number from 1, sent as Hello's attribute `range` *(extension)* | none |
| `role` | TURBOREL_ROLE | The role the session sets as it signs in, as SET ROLE would *(extension)* | the user's default role |

`~` is the home directory: HOME, else on Windows USERPROFILE.

## A pool's settings

`PoolConfig` takes these parts by name, each time in seconds:

| Part | What it says | Default |
|---|---|---|
| `max` | The most connections made at once | 10 |
| `maxIdle` | The most kept idle | 10 |
| `idleTimeout` | How long one may stay idle; none, as long as it lives | 600 |
| `maxLifetime` | How long one lives from when it was made; none, without limit | 3600 |
| `wait` | How long `get` waits for one to come back | 30 |
| `check` | Whether an idle connection is checked to answer before it is handed out | true |
| `reset` | Statements run as each comes back, after the pool's own | none |
