# Go application

thorny is a honeypot written in Go. For each configured port it opens a TCP listener and hands every connection to a **handler** that imitates the protocol: SSH, Telnet, SMTP or LDAP. At the end of each session, the handler writes one JSON line with everything the client did. The fields are listed under [Data formats](../../../reference/data-formats.md#thorny-logs).

## Structure

```text
thorny/
├── cmd/
│   ├── main.go            ← entry point
│   ├── config.yaml        ← config for a server with fixed paths under /root/config
│   ├── dev-config.yaml    ← config for local development (./data/…)
│   └── aws-config.yaml    ← config of the cloud sensors, published with every release
└── internal/
    ├── config/            ← read YAML, determine interface and sensor IP
    ├── handler/           ← plugin registry and the protocol handlers
    ├── lib/               ← rotating log file, TLS certificate
    └── filter/            ← packet filter (not in use)
```

| Package | Key types | Purpose |
|---|---|---|
| `config` | `Config`, `NewConfig` | reads the YAML file, selects the default interface and its IPs, sets default values |
| `handler` | `HandlerPlugin`, `HandlerInstance`, `HandlerRegistry` | plugin system, plus `ssh.go`, `telnet.go`, `smtp.go`, `ldap.go` |
| `lib` | `RotatingWriter`, `TlsUserConfig` | logs per time window, self-signed certificate for SMTP and LDAP |
| `filter` | `FilterPlugin`, `FilterRegistry` | IP filter at packet level (`ipfilter`) |

## Startup and shutdown

On startup, `main.go` runs these steps:

```mermaid
flowchart TB
    A["Read config<br/>--config=…yaml"] --> B["RotatingWriter<br/>logDir/thorny-UNIX.jsonl"]
    B --> C["slog logger with sensor_ip"]
    C --> D["Generate TLS certificate<br/>certPath, keyPath"]
    D --> E["Activate filters"]
    E --> F["per port: net.Listen<br/>+ handler instance with sensor_port"]
    F --> G["ServeAll: each instance<br/>in its own goroutine"]
    G --> H{"SIGINT /<br/>SIGTERM"}
    H --> I["Cancel context,<br/>wait for all handlers"]
```

1. **Config:** `NewConfig` reads the YAML file. It determines the first active interface with IPv4, collects its IPs (IPv4 first, IPv6 only with global scope) and selects a **primary IP**. If `network.primaryIp` is set, that value is used. On the cloud sensors this is the public IP, which the interface does not know about.
2. **Logging:** An `slog.JSONHandler` writes to a `RotatingWriter`. thorny removes the default fields `time`, `level` and `msg`. Instead, every line contains `sensor_ip`, and each handler adds `sensor_port` and `protocol`.
3. **TLS:** `GenerateSelfSignedCert` creates a new RSA certificate on every start. It is valid for all IPs from step 1 and the `dnsNames` from the config.
4. **Handlers:** For each entry under `handlers`, thorny opens `:<port>` and creates a handler instance with its own logger via the registry.
5. **Serve:** Each instance runs in its own goroutine. Each connection in turn gets its own goroutine.
6. **Shutdown:** On `SIGINT` or `SIGTERM`, thorny cancels the shared `context`. The handlers close their listeners; running sessions end with `disconnect_reason=context_cancelled` and are still logged. `main` waits for all handlers. systemd allows 15 seconds for this (`TimeoutStopSec`).

## Plugin system

Every handler implements two small interfaces. The registry knows the plugins by name, and the config refers to them by that name.

```go
type HandlerPlugin interface {
    Name() string                                     // e.g. "ssh_handler"
    New(config HandlerConfig, listener net.Listener,
        logger *slog.Logger) (HandlerInstance, error)
}

type HandlerInstance interface {
    Name() string
    Serve(context.Context, *sync.WaitGroup)
}
```

```yaml title="Excerpt from aws-config.yaml"
handlers:
  22:                        # port
    name: ssh_handler        # plugin from the registry
    config:
      values:                # passed through to the plugin
        version: 'OpenSSH_8.9p1'
        message_limit: 10
```

A new protocol therefore only needs three things: a plugin that implements the interfaces, an entry in `HandlerRegistry.Init()` and a port in the config.

## Handlers

All handlers accept **every** login so that the client reveals what it would do after logging in. A session ends after at most 2 minutes without input.

=== "SSH (22)"

    - **Banner:** `SSH-2.0-<version>` from the config, e.g. `OpenSSH_8.9p1`. Before the handshake starts, thorny reads the client's identification line (`client_banner`).
    - **Host keys:** ed25519, RSA and ECDSA. If they are missing, thorny generates them at startup and stores them under the configured paths.
    - **Algorithms:** deliberately broad, including old ones such as `aes128-cbc`, `3des-cbc` and `diffie-hellman-group14-sha1`, so that old scanner clients get through too.
    - **Login:** Every password is accepted and stored together with the username.
    - **Shell:** Prompt `<user>@srv01:~$` (`#` for root). thorny answers every input with `bash: command not found`. After `message_limit` commands (default 10) it closes the connection.
    - **exec, subsystem** (e.g. sftp): The command is stored, then thorny disconnects immediately.
    - For handshake errors, `disconnect_reason` distinguishes between timeout, abort by the client and malformed disconnect messages.

=== "Telnet (23)"

    - **Banner:** `Debian GNU/Linux 11`, then `srv01 login:` and `Password:`.
    - **Login:** Every combination is accepted, after which the prompt `srv01:~$` appears.
    - **Commands:** are answered with `bash: command not found`. `exit` and `logout` end the session.
    - **Limit:** `message_limit` inputs (default 10). Username and password count towards it.

=== "SMTP (25)"

    - **Banner:** `220 <hostname> ESMTP Postfix` with a fixed hostname, imitating a Postfix mail server.
    - **EHLO:** advertises `PIPELINING`, `SIZE`, `STARTTLS` (as long as TLS is not yet active), `AUTH LOGIN PLAIN`, `ENHANCEDSTATUSCODES`, `8BITMIME` and `DSN`. The name from `EHLO`/`HELO` ends up in `client_hostname`.
    - **Mail:** `MAIL FROM`, `RCPT TO` and `DATA` follow the usual state sequence. The mail is "accepted" (`250 … queued as …`). Sender, recipients, headers, subject and body are stored but never delivered.
    - **VRFY** responds with `252`, **EXPN** responds with `502`.
    - **STARTTLS:** upgrade with the certificate from the TLS config, TLS 1.0 to 1.1. `tls_tested` means the client tried it. `tls_used` means the handshake succeeded.
    - **AUTH:** Only `AUTH LOGIN` is played through (username and password base64), and every login succeeds. Other mechanisms get `504`, even though EHLO also advertises `PLAIN`.
    - All command lines end up in `commands`.

=== "LDAP (389)"

    - **Bind:** Every bind succeeds. For a simple bind, DN and password are stored. A bind with an empty DN and empty password is an anonymous bind.
    - **Search:** thorny answers a RootDSE query (empty base, scope base) like OpenLDAP 2.5.13, with `namingContexts: dc=example,dc=com` and the StartTLS extension. Every other search gets a fixed entry `uid=admin,dc=example,dc=com`.
    - **StartTLS** (extended request `1.3.6.1.4.1.1466.20037`): upgrade with the certificate from the TLS config, TLS 1.0 to 1.1. Other extended requests get a protocol error.
    - **Unbind** ends the session. Unknown operations get `operationsError`.

## Logs per time window

`lib.RotatingWriter` writes to `<logDir>/thorny-<unix>.jsonl`. `<unix>` is the start of the current window, aligned to full intervals in UTC (`rotateMinutes`, default 10, i.e. :00, :10, :20 …).

- The file switches on the first write in a new window. Once a window is over, nobody writes to its file anymore.
- `slog` writes each entry with a single `Write`. A line is therefore never split across two files.
- A session ends up in the window in which it **ends**. Its `ts` field, however, is the **start** of the session.

`upload.sh` relies on exactly this behaviour: files whose window is over are complete and get uploaded.

## Building and testing

```bash
cd thorny
make run-dev      # with dev-config.yaml, data under cmd/data/
make build        # binary cmd/thorny for your own system
make test         # go test ./...
make release      # static Linux binaries into dist/ (amd64, arm64) + aws-config.yaml
```

`make release` builds with `CGO_ENABLED=0`, so the binaries need no libraries on the sensor. Ports below 1024 require root privileges depending on the system.

## Not in use

Some parts come from the original work and are not active in operation:

- **Filter:** `ipfilter` is read from the config and activated, but no code applies it to packets.
- **HTTP handler** (`http.go`, `nginx.go`, `http_templates/`): can serve an nginx welcome page but is not registered in the registry.
- **Snort integration** and the config fields `c2`, `snort`, `snaplen`, `packetsperlogfile`: are not used.
