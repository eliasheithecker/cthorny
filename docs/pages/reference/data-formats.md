# Data formats

This page describes all files that the sensors write to the S3 bucket. How and when they are created is described under [Deploy scripts](../developer/architecture/thorny/scripts/index.md).

## S3 layout {#s3-layout}

```text
<bucket>/provider=<p>/region=<az>/ip=<a-b-c-d>/
├── <unix-start>/                          ← one folder per lifecycle
│   ├── descriptor.txt                     ← at boot
│   ├── ssh/id_ed25519, id_rsa, id_ecdsa   ← host keys of thorny, right after startup
│   ├── tls/cert.pem, key.pem              ← TLS certificate of thorny, right after startup
│   └── termination.txt                    ← last file, at teardown
└── year=YYYY/month=MM/day=DD/hour=HH/     ← UTC
    ├── packets-<unix>.pcap.gz             ← gotrace, one data window
    ├── thorny-<unix>.jsonl.gz             ← thorny, the same window
    └── descriptor-link.txt                ← <unix-start> of the associated lifecycle
```

| Path segment | Example | Meaning |
|---|---|---|
| `provider=` | `aws` | cloud provider, 6th argument of `startup.sh` |
| `region=` | `eu-central-1a` | region, the AZ on AWS, 7th argument of `startup.sh` |
| `ip=` | `192-0-2-10` | public IPv4 of the sensor, dots replaced by hyphens |
| `<unix-start>` | `1794996800` | start of the lifecycle (Unix seconds) |
| `year=` … `hour=` | `year=2026/month=11/day=18/hour=10` | hour of the data window in UTC, computed from the file's `<unix>` |

The paths follow the Hive scheme `key=value`. Spark and similar tools can read them directly as partitions and filter on them.

**Why lifecycle folders?** Cloud providers reassign IPs. The same IP can therefore belong to different sensors at different times. That is why the descriptor, keys and `termination.txt` are attached to a lifecycle and not just to the IP.

**Joining data and descriptor:** `provider`, `region` and `ip` from the path of the data file, plus the contents of `descriptor-link.txt`, give `provider=…/region=…/ip=…/<start>/descriptor.txt`.

### Example

A lifecycle that starts on 2026-11-18 at 10:13:20 UTC:

```text
provider=aws/region=eu-central-1a/ip=192-0-2-10/1794996800/descriptor.txt
provider=aws/region=eu-central-1a/ip=192-0-2-10/1794996800/ssh/id_ed25519
provider=aws/region=eu-central-1a/ip=192-0-2-10/1794996800/tls/cert.pem
provider=aws/region=eu-central-1a/ip=192-0-2-10/year=2026/month=11/day=18/hour=10/packets-1794996600.pcap.gz
provider=aws/region=eu-central-1a/ip=192-0-2-10/year=2026/month=11/day=18/hour=10/thorny-1794996600.jsonl.gz
provider=aws/region=eu-central-1a/ip=192-0-2-10/year=2026/month=11/day=18/hour=10/descriptor-link.txt   → 1794996800
```

The first window starts at 10:10 (`1794996600`), i.e. before the lifecycle start at 10:13:20. The `<unix>` of a data file is always the start of the window, not the time of the first packet.

## Lifecycle files

### descriptor.txt

JSON on one line, written at boot. The start time is encoded in the folder name, not in the contents.

```json
{"hostname":"ip-172-31-0-12","provider":"aws","ipv4":"192.0.2.10","ipv6":"2001:db8::1","os":"Ubuntu22.04.5LTS","region":"eu-central-1a","version":"v0.2.0"}
```

| Field | Contents |
|---|---|
| `hostname` | hostname of the VM |
| `provider`, `region` | as in the path |
| `ipv4` | public IPv4 |
| `ipv6` | public IPv6, empty if there is none (e.g. in the AWS default VPC) |
| `os` | `PRETTY_NAME` from `/etc/os-release` without spaces |
| `version` | Git tag the sensor was started with, `dev` in the local test. Data from before the shared release carries `thorny-vX.Y.Z` |

### descriptor-link.txt

Present in every hourly partition that contains data. Normally it contains exactly one line: the start time of the lifecycle the data belongs to. If two lifecycles of the same IP share an hour, e.g. after a reboot, both start times are listed, one per line, sorted in ascending order.

### termination.txt

Uploaded as the last file of a lifecycle during the teardown:

```text
listen_end=1795003320
termination_end=1795003341
```

| Field | Meaning |
|---|---|
| `listen_end` | thorny and gotrace have stopped; nothing is recorded from this point on |
| `termination_end` | the final upload has finished |

If the file is missing, the lifecycle ended without a clean teardown, e.g. due to a crash, a termination without warning or a reboot.

## Data files

### packets-&lt;unix&gt;.pcap.gz

A gzip-compressed pcap from gotrace with all IP packets of the window, inbound and outbound. On AWS, GCP and Azure, the instance's private IP has been replaced with the public one before upload, both as source and as destination address.

### thorny-&lt;unix&gt;.jsonl.gz {#thorny-logs}

Gzip-compressed JSON Lines: **one line per session**, written when the session ends. A session therefore appears in the file of the window in which it ends. `ts`, however, is its start.

Every line has these common fields:

| Field | Type | Contents |
|---|---|---|
| `sensor_ip` | string | public IP of the sensor (`network.primaryIp`) |
| `sensor_port` | int | port on which the connection arrived |
| `protocol` | string | `ssh`, `telnet`, `smtp` or `ldap` |
| `ts` | int | start of the session, Unix seconds |
| `client_ip` | string | IP of the client |
| `client_port` | int | source port of the client |
| `disconnect_reason` | string | why the session ended, see the tables below |

The remaining fields depend on the protocol.

=== "SSH"

    ```json
    {"sensor_ip":"192.0.2.10","sensor_port":22,"protocol":"ssh","ts":1794996845,"client_ip":"198.51.100.7","client_port":51234,"messages_count":1,"client_banner":"SSH-2.0-Go","disconnect_reason":"shell_session_ended","username":"root","password":"123456","login_attempted":true,"command_attempted":true,"command_type":"shell","command_data":"","channels_opened":1,"messages":["uname -a"],"duration":4210000000}
    ```

    | Field | Type | Contents |
    |---|---|---|
    | `client_banner` | string | identification line of the client, e.g. `SSH-2.0-OpenSSH_9.6` |
    | `login_attempted` | bool | the client sent a password |
    | `username`, `password` | string | last credentials |
    | `channels_opened` | int | session channels opened |
    | `command_attempted` | bool | shell input, `exec` or `subsystem` |
    | `command_type` | string | `shell`, `exec` or `subsystem` |
    | `command_data` | string | command for `exec`, name for `subsystem` |
    | `messages` | list | inputs in the shell |
    | `messages_count` | int | number of shell inputs |
    | `duration` | int | duration in **nanoseconds** |

    `disconnect_reason`: `client_disconnect`, `exit_command`, `message_limit_reached`, `exec_requested`, `subsystem_requested`, `shell_session_ended`, `shell_no_command`, `handshake_timeout`, `client_disconnect_during_handshake`, `client_disconnect_during_handshake_malformatted`, `handshake_error`, `channel_accept_error`, `context_cancelled`

=== "Telnet"

    | Field | Type | Contents |
    |---|---|---|
    | `username`, `password` | string | first and second input line |
    | `messages` | list | all input lines, **including** username and password |
    | `messages_count` | int | number of input lines |
    | `duration` | int | duration in **nanoseconds** |

    `disconnect_reason`: `client_disconnect`, `exit_command`, `message_limit_reached`, `idle_timeout`, `read_error`, `context_cancelled`

=== "SMTP"

    | Field | Type | Contents |
    |---|---|---|
    | `client_hostname` | string | argument of `EHLO`/`HELO` |
    | `commands` | list | all command lines, as sent |
    | `tls_tested` | bool | the client sent `STARTTLS` |
    | `tls_used` | bool | the TLS handshake succeeded |
    | `tls_version`, `tls_cipher` | string | negotiated TLS version and cipher suite |
    | `auth_mechanism` | string | `LOGIN` or empty |
    | `auth_user`, `auth_pass` | string | credentials from `AUTH LOGIN`, decoded |
    | `sender` | string | argument of `MAIL FROM` |
    | `recipients` | list | arguments of `RCPT TO` |
    | `subject`, `date` | string | `Subject` and `Date` headers of the mail |
    | `headers` | object | all headers of the mail |
    | `body`, `body_len` | string, int | text of the mail and its length |
    | `data_size` | int | size of the entire `DATA` block |
    | `duration` | int | duration in **nanoseconds** |

    `disconnect_reason`: `client_disconnect`, `quit_command`, `read_error`, `data_read_error`, `tls_handshake_error`, `tls_unsupported_client_versions`, `auth_username_timeout`, `auth_password_timeout`, `auth_read_error`, `context_cancelled`

=== "LDAP"

    | Field | Type | Contents |
    |---|---|---|
    | `num_messages` | int | number of LDAP messages |
    | `bind_attempts` | int | number of bind requests |
    | `auth_attempted` | bool | at least one simple bind |
    | `login_dn`, `password` | string | DN and password of the last simple bind |
    | `search_attempted` | bool | at least one search request |
    | `tls` | bool | the client requested StartTLS |
    | `tls_version`, `tls_cipher`, `tls_sni` | string | result of the TLS handshake, empty without TLS |
    | `duration_ms` | int | duration in **milliseconds** |

    `disconnect_reason`: `client_disconnect`, `unbind_requested`, `idle_timeout`, `dispatch_error`, `context_cancelled`

!!! warning "Duration units"
    SSH, Telnet and SMTP write `duration` in nanoseconds (the `slog` default for `time.Duration`); LDAP writes `duration_ms` in milliseconds.

!!! note "Sensitive contents"
    The logs contain passwords, usernames and complete mails exactly as the clients sent them. They belong only in the bucket, not in results or reports.

## Analyser results

!!! note "Coming soon"
    The formats of the daily file (`DailyResult`) and the window file (`AggregatedResult`) will follow together with the pages on the [analyser](../developer/architecture/analyser/index.md).
